<?php
declare(strict_types=1);
require_once __DIR__.'/php/commercial-account-services.php';
authStartSession();authPrivacyHeaders();header('Content-Type: application/json; charset=utf-8');
try{
    if(!commercialAdminCurrent())throw new InvalidArgumentException('Inicia sesión como administrador comercial.',401);
    $db=createDatabaseConnection(true);$method=$_SERVER['REQUEST_METHOD'];
    if($method==='POST'){
        if((int)($_SERVER['CONTENT_LENGTH']??0)>2000||!authCheckCsrf($_POST['csrf']??null))throw new InvalidArgumentException('Recarga la página antes de reintentar.',403);
        if(($_POST['action']??'')!=='retry')throw new InvalidArgumentException('Acción no válida.',422);
        commercialPortalLimit($db,'retry-mail',(string)$_SESSION['commercial_admin_id'],5);
        $db->exec('UPDATE commercial_mail_outbox SET attempts=0,next_attempt_at=NULL WHERE sent_at IS NULL AND (locked_until IS NULL OR locked_until<='.$db->quote(commercialNow()).')');commercialMailTryDrain($db);
    }elseif($method!=='GET')throw new InvalidArgumentException('Método no admitido.',405);
    $totals=$db->query('SELECT COALESCE(SUM(sent_at IS NULL),0) pending,COALESCE(SUM(sent_at IS NULL AND attempts>=5),0) failed FROM commercial_mail_outbox')->fetch();
    $items=$db->query('SELECT id,recipient,subject,created_at,sent_at,attempts,last_error FROM commercial_mail_outbox ORDER BY (sent_at IS NULL) DESC,id DESC LIMIT 12')->fetchAll();
    foreach($items as &$item){$item['status']=$item['sent_at']!==null?'sent':((int)$item['attempts']>=5?'failed':'pending');unset($item['id'],$item['attempts']);}unset($item);
    echo json_encode(['pending'=>(int)$totals['pending'],'failed'=>(int)$totals['failed'],'enabled'=>(bool)commercialPlatformMail($db)['enabled'],'items'=>$items],JSON_THROW_ON_ERROR);
}catch(InvalidArgumentException $ex){http_response_code(in_array($ex->getCode(),[401,403,405,422,429],true)?$ex->getCode():422);echo json_encode(['error'=>$ex->getMessage()]);}
catch(Throwable $ex){error_log('No se pudo consultar la bandeja de correo comercial.');http_response_code(503);echo json_encode(['error'=>'No pudimos consultar la entrega de correos. Inténtalo nuevamente.']);}
