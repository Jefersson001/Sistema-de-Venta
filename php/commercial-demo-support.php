<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-request-progress.php';

function commercialDemoRenewalKey(array $environment): string
{
    return 'renewal:'.$environment['organization_id'].':'.$environment['starts_on'].':'.$environment['ends_on'];
}

function commercialDemoTime(PDO $db,array $environment,?string $today=null): array
{
    $today??=platformToday();$status=platformLicenseStatus($environment,$today);$end=$environment['ends_on'];$days=null;$requested=false;
    if($end){$days=max(0,(int)(new DateTimeImmutable($today))->diff(new DateTimeImmutable($end))->format('%r%a')+1);
        $q=$db->prepare('SELECT 1 FROM commercial_chat_messages WHERE request_id=? AND notice_key=?');$q->execute([$environment['request_id'],commercialDemoRenewalKey($environment)]);$requested=(bool)$q->fetchColumn();}
    $label=match($status){
        'expired'=>'Tu demo venció el '.($end?date('d/m/Y',strtotime($end)):''),
        'suspended'=>'Tu demo está suspendida.',
        'pending'=>$environment['state']==='active'?'Tu demo comienza el '.date('d/m/Y',strtotime($environment['starts_on'])):'Los días de demo comienzan cuando la actives.',
        default=>$end?($days===1?'Hoy es el último día de tu demo.':'Te quedan '.$days.' días de demo.'):'La demo no tiene una fecha de vencimiento definida.'
    };
    $canRequest=$environment['license_type']==='demo'&&$end&&$environment['starts_on']&&in_array($status,['active','expired','suspended'],true);
    return ['visible'=>(bool)$end,'status'=>$status,'ends_on'=>$end,'remaining_days'=>$status==='active'?$days:null,'label'=>$label,'requested'=>$requested,'can_request'=>(bool)$canRequest];
}

function commercialDemoRequestRenewal(PDO $db,int $request,int $client): array
{
    $db->beginTransaction();try{
        authLockState($db);
        $q=$db->prepare("SELECT r.*,p.full_name AS account_name FROM commercial_demo_requests r JOIN commercial_portal_accounts p ON p.id=r.portal_account_id WHERE r.id=? AND r.portal_account_id=? AND r.status='approved' AND p.active=1 FOR UPDATE");$q->execute([$request,$client]);$row=$q->fetch();
        if(!$row)throw new InvalidArgumentException('Solicitud no disponible.',403);
        $env=commercialEnvironment($db,$request);if(!$env)throw new InvalidArgumentException('Primero debe existir un ambiente de demostración.',409);
        $license=platformLicense($db,(int)$env['organization_id'],true);$env=array_replace($env,$license);$time=commercialDemoTime($db,$env);
        if(!$time['can_request'])throw new InvalidArgumentException('Esta demostración todavía no admite una solicitud de renovación.',409);
        $key=commercialDemoRenewalKey($env);$q=$db->prepare('SELECT id FROM commercial_chat_messages WHERE request_id=? AND notice_key=?');$q->execute([$request,$key]);
        if($existing=$q->fetchColumn()){$db->commit();return ['id'=>(int)$existing,'created'=>false];}
        $body='Solicito renovar mi demostración de '.$env['company_name'].'. La vigencia actual finaliza el '.date('d/m/Y',strtotime($env['ends_on'])).'. Por favor, indíquenme las opciones para continuar.';
        $db->prepare("INSERT INTO commercial_chat_messages(request_id,sender_type,sender_id,sender_name,body,recipient_side,notice_kind,notice_key,created_at) VALUES(?,'client',?,?,?,'admin','renewal_requested',?,?)")->execute([$request,$client,$row['account_name'],$body,$key,commercialNow()]);$id=(int)$db->lastInsertId();
        $db->prepare('UPDATE commercial_demo_requests SET updated_at=? WHERE id=?')->execute([commercialNow(),$request]);
        $db->commit();return ['id'=>$id,'created'=>true];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
