<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-admin-auth.php';
require_once __DIR__.'/commercial-repository.php';
require_once __DIR__.'/company-repository.php';

function commercialEnvironment(PDO $db,int $request): ?array
{
    if(!$db->query("SHOW TABLES LIKE 'commercial_demo_environments'")->fetch())return null;
    $q=$db->prepare('SELECT e.*,o.name AS organization_name,c.name AS company_name,u.login,u.name AS user_name,
        u.must_change_password,l.state,l.starts_on,l.ends_on,l.duration_days,l.company_limit,l.user_limit,l.modules_json,l.license_type
        FROM commercial_demo_environments e JOIN platform_organizations o ON o.id=e.organization_id
        JOIN business_company c ON c.id=e.company_id JOIN auth_users u ON u.id=e.user_id
        JOIN platform_licenses l ON l.organization_id=e.organization_id WHERE e.request_id=?');
    $q->execute([$request]);return $q->fetch()?:null;
}
function commercialDemoInitialPassword(PDO $db,array $environment): ?string
{
    if(empty($environment['must_change_password'])||empty($environment['initial_password_cipher']))return null;
    require_once __DIR__.'/company-mail.php';
    return companyMailDecrypt((string)$environment['initial_password_cipher'],(int)$environment['company_id']);
}
function commercialDemoLicenseLabel(array $license): string
{
    if($license['state']==='active'&&platformLicenseStatus($license)==='pending')return 'Pendiente de inicio';
    return ['pending'=>'Pendiente de activación','active'=>'Activa','expired'=>'Vencida','suspended'=>'Suspendida'][platformLicenseStatus($license)]??'No disponible';
}
function commercialDemoAccess(PDO $db,array $request): bool
{
    if($request['status']!=='approved')return false;
    $environment=commercialEnvironment($db,(int)$request['id']);
    // Approval authorizes preparation; access requires an existing, active environment.
    return $environment!==null&&platformLicenseStatus($environment)==='active';
}
/** Explicit commercial-admin capability; never impersonates an ERP/platform user. */
function commercialPrepareEnvironment(PDO $db,int $request,int $version,array $input,int $admin): array
{
    $previousContext=$db->query('SELECT @nexo_company_id AS company_id,@nexo_actor_id AS actor_id')->fetch();
    $db->beginTransaction();try {
        // Stable quota lock first, followed by the request lock: duplicate submissions serialize.
        authLockState($db);
        $q=$db->prepare('SELECT id FROM commercial_admin_accounts WHERE id=? AND active=1 FOR UPDATE');$q->execute([$admin]);
        if(!$q->fetchColumn())throw new InvalidArgumentException('Administración comercial no autorizada.',403);
        $q=$db->prepare('SELECT * FROM commercial_demo_requests WHERE id=? FOR UPDATE');$q->execute([$request]);$r=$q->fetch();
        if(!$r)throw new InvalidArgumentException('La solicitud no existe.',404);
        if($r['status']!=='approved')throw new InvalidArgumentException('Primero debes aprobar la solicitud.',409);
        if($existing=commercialEnvironment($db,$request)){
            $setupPreference=(($r['setup_preference']??null)==='client')?'client':'admin';
            $assignmentCheck=$db->prepare('SELECT 1 FROM commercial_demo_setup_assignment WHERE request_id=?');
            $assignmentCheck->execute([$request]);
            if(!$assignmentCheck->fetchColumn()){
                $db->prepare('INSERT INTO commercial_demo_setup_assignment(request_id,configured_by,assigned_by) VALUES(?,?,?)')
                    ->execute([$request,$setupPreference,$admin]);
                if($setupPreference==='client'&&$db->query("SHOW TABLES LIKE 'commercial_demo_setup'")->fetch()){
                    $db->prepare('INSERT INTO commercial_demo_setup(request_id,mode,version,updated_by) VALUES(?,\'guided\',1,?)')
                        ->execute([$request,$admin]);
                }
            }
            $db->commit();return $existing;
        }
        if((int)$r['version']!==$version)throw new InvalidArgumentException('La solicitud cambió. Recarga antes de preparar el ambiente.',409);
        if(!$r['portal_account_id'])throw new InvalidArgumentException('Esta solicitud necesita una cuenta de cliente en el portal.');
        $q=$db->prepare('SELECT id FROM commercial_portal_accounts WHERE id=? AND active=1');$q->execute([$r['portal_account_id']]);
        if(!$q->fetchColumn())throw new InvalidArgumentException('La cuenta del cliente no está activa.');
        $name=commercialText($input['organization_name']??'',160,true);
        $company=validateBusinessCompany(['name'=>$input['company_name']??'','email'=>$r['email'],'phone'=>$r['phone']]);
        $limits=[];foreach(['duration_days','company_limit','user_limit'] as $key){$v=filter_var($input[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);if($v===false)throw new InvalidArgumentException('Indica días y límites enteros positivos.');$limits[$key]=$v;}
        $modules=$input['modules']??[];
        if(!is_array($modules)||!array_is_list($modules)||array_filter($modules,static fn($m)=>!is_string($m))||array_diff($modules,array_keys(accessModules())))throw new InvalidArgumentException('Selecciona módulos válidos.');
        $modules[]='ajustes';$modules=array_values(array_unique($modules));
        $group=(int)$db->query("SELECT id FROM access_groups WHERE system_key='administrator' AND active=1 AND organization_id=0")->fetchColumn();
        if(!$group)throw new RuntimeException('El grupo Administrador no está disponible.');
        $data=validateAuthUser($db,['name'=>$input['user_name']??'','login'=>$input['login']??'','email'=>$r['email'],'active'=>'1','groups'=>[$group]]);
        $password=authPassword($input['password']??null);
        if(!is_string($input['password_confirmation']??null)||!hash_equals($password,$input['password_confirmation']))throw new InvalidArgumentException('Las contraseñas no coinciden.');
        $q=$db->prepare('SELECT id FROM auth_users WHERE login=?');$q->execute([$data['login']]);if($q->fetchColumn())throw new InvalidArgumentException('El usuario de acceso ya existe. Elige otro nombre.');
        $db->prepare('INSERT INTO platform_organizations(name) VALUES(?)')->execute([$name]);$org=(int)$db->lastInsertId();
        $db->prepare("INSERT INTO platform_licenses(organization_id,license_type,state,duration_days,company_limit,user_limit,modules_json) VALUES(?,'demo','pending',?,?,?,?)")
            ->execute([$org,$limits['duration_days'],$limits['company_limit'],$limits['user_limit'],json_encode($modules,JSON_THROW_ON_ERROR)]);
        // New data has no ERP author: the commercial administrator is recorded in the bridge.
        $db->exec('SET @nexo_actor_id=NULL');
        $company['organization_id']=$org;
        $db->prepare('INSERT INTO business_company('.implode(',',array_keys($company)).') VALUES('.implode(',',array_fill(0,count($company),'?')).')')->execute(array_values($company));
        $companyId=(int)$db->lastInsertId();companySeedDefaults($db,$companyId);
        $db->prepare('UPDATE platform_organizations SET companies_created=1 WHERE id=?')->execute([$org]);
        $db->prepare('INSERT INTO auth_users(name,login,email,active,password_hash,must_change_password,organization_id,platform_owner) VALUES(?,?,?,1,?,1,?,0)')
            ->execute([$data['name'],$data['login'],$data['email'],password_hash($password,PASSWORD_DEFAULT),$org]);$user=(int)$db->lastInsertId();
        $db->prepare('INSERT INTO auth_user_groups(user_id,group_id) VALUES(?,?)')->execute([$user,$group]);
        $db->prepare('INSERT INTO company_user_access(user_id,company_id) VALUES(?,?)')->execute([$user,$companyId]);
        require_once __DIR__.'/company-mail.php';
        $passwordCipher=companyMailEncrypt($password,$companyId);
        $db->prepare('INSERT INTO commercial_demo_environments(request_id,portal_account_id,organization_id,company_id,user_id,prepared_by,initial_password_cipher) VALUES(?,?,?,?,?,?,?)')
            ->execute([$request,$r['portal_account_id'],$org,$companyId,$user,$admin,$passwordCipher]);
        $setupPreference=$input['configured_by']??((($r['setup_preference']??null)==='client')?'client':'admin');
        if(!in_array($setupPreference,['admin','client'],true))throw new InvalidArgumentException('Selecciona quién configurará el ambiente.');
        $db->prepare('INSERT INTO commercial_demo_setup_assignment(request_id,configured_by,assigned_by) VALUES(?,?,?) ON DUPLICATE KEY UPDATE configured_by=VALUES(configured_by),assigned_by=VALUES(assigned_by)')
            ->execute([$request,$setupPreference,$admin]);
        if($setupPreference==='client'){
            $db->prepare('INSERT INTO commercial_demo_setup(request_id,mode,version,updated_by) VALUES(?,\'guided\',1,?) ON DUPLICATE KEY UPDATE mode=VALUES(mode),version=version+1,updated_by=VALUES(updated_by)')
                ->execute([$request,$admin]);
        }
        $snapshot=platformLicense($db,$org);$snapshot['commercial_admin_id']=$admin;$snapshot['demo_request_id']=$request;
        $db->prepare("INSERT INTO platform_license_history(organization_id,actor_id,event,snapshot_json) VALUES(?,NULL,'demo_prepared',?)")
            ->execute([$org,json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $db->prepare('UPDATE commercial_demo_requests SET version=version+1,updated_at=?,last_admin_activity=? WHERE id=?')->execute([commercialNow(),commercialNow(),$request]);
        $db->prepare('INSERT INTO commercial_demo_events(request_id,status,message) VALUES(?,?,?)')
            ->execute([$request,'approved',$setupPreference==='client'?'Tu ambiente está preparado. Continúa con Configurar mi ambiente desde tu solicitud para completar los pasos del asistente.':'Tu ambiente está preparado. Administración completará la configuración y activación. Puedes consultar su avance desde tu solicitud.']);
        commercialChatSystemEvent($db,(int)$db->lastInsertId(),'environment_ready','client','environment-ready');
        $result=commercialEnvironment($db,$request);$db->commit();return $result;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();if($e instanceof PDOException&&(int)($e->errorInfo[1]??0)===1062)throw new InvalidArgumentException('El usuario ya existe o la solicitud cambió. Recarga para comprobar el ambiente.');throw $e;}
    finally {$db->exec('SET @nexo_company_id='.($previousContext['company_id']===null?'NULL':(int)$previousContext['company_id']).', @nexo_actor_id='.($previousContext['actor_id']===null?'NULL':(int)$previousContext['actor_id']));}
}
