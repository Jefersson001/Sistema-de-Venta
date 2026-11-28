<?php
declare(strict_types=1);
require_once __DIR__.'/php/commercial-account-services.php';
require_once __DIR__.'/php/ui-icons.php';
$user=commercialAdminRequire();authPrivacyHeaders();$db=createDatabaseConnection(true);$base=authBasePath();$e='authEscape';$errors=[];$success='';$section=($_GET['section']??'')==='usuarios'?'usuarios':'correo';
$listUrl=$base.'/administracion-portal.php?section='.$section;
$new=($_GET['new']??'')==='1';$recordId=isset($_GET['id'])?filter_var($_GET['id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):null;
$formView=$new||isset($_GET['id']);$settings=null;$adminRecord=null;
try{
    if(isset($_GET['id'])&&!$recordId)throw new InvalidArgumentException('Registro no disponible.',404);
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if((int)($_SERVER['CONTENT_LENGTH']??0)>16000||!authCheckCsrf($_POST['csrf']??null))throw new InvalidArgumentException('Recarga la página antes de guardar.',403);
        $action=$_POST['action']??'';
        if($action==='retry_mail'&&$section==='correo'){
            $db->exec('UPDATE commercial_mail_outbox SET attempts=0,next_attempt_at=NULL WHERE sent_at IS NULL AND (locked_until IS NULL OR locked_until<='.$db->quote(commercialNow()).')');commercialMailTryDrain($db);
            header('Location: '.$listUrl.'&saved=1',true,303);exit;
        }
        if(!$formView||($recordId!==null&&(int)($_POST['id']??0)!==$recordId)||($new&&(int)($_POST['id']??0)!==0))throw new InvalidArgumentException('El formulario no corresponde al registro.',403);
        if($section==='usuarios'){
            if(!in_array($action,$new?['create_admin']:['save_admin'],true))throw new InvalidArgumentException('Acción no disponible.');
            $savedId=commercialManageAdmin($db,(int)$user['id'],$_POST);
            if($savedId===(int)$user['id']){$q=$db->prepare('SELECT id,auth_version FROM commercial_admin_accounts WHERE id=?');$q->execute([$savedId]);commercialAdminSession($q->fetch());}
        }else{
            if($action!=='save_mail')throw new InvalidArgumentException('Acción no disponible.');
            $savedId=commercialMailSave($db,$_POST);
        }
        header('Location: '.$listUrl.'&id='.$savedId.'&saved=1',true,303);exit;
    }elseif($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
    if(($_GET['saved']??'')==='1')$success='Cambios guardados.';
}catch(InvalidArgumentException $ex){http_response_code(in_array($ex->getCode(),[403,404,409],true)?$ex->getCode():422);$errors[]=$ex->getMessage();}
catch(Throwable $ex){error_log('Administración comercial: operación no disponible.');http_response_code(503);$errors[]='No pudimos completar la operación.';}
if($formView){
    if($section==='correo'){$settings=commercialPlatformMail($db,false,$new?0:(int)$recordId);if(!$new&&!$settings['id']){http_response_code(404);$formView=false;$errors[]='Configuración no disponible.';}}
    elseif(!$new){$q=$db->prepare('SELECT id,name,email,active,auth_version FROM commercial_admin_accounts WHERE id=?');$q->execute([$recordId]);$adminRecord=$q->fetch()?:null;if(!$adminRecord){http_response_code(404);$formView=false;$errors[]='Administrador no disponible.';}}
    else $adminRecord=['id'=>0,'name'=>'','email'=>'','active'=>1,'auth_version'=>0];
    if($_SERVER['REQUEST_METHOD']==='POST'&&$errors&&authCheckCsrf($_POST['csrf']??null)){
        if($settings){foreach(['name','from_name','from_email','public_url','smtp_host','smtp_port','encryption','smtp_user','version'] as $key)if(is_string($_POST[$key]??null))$settings[$key]=$_POST[$key];$settings['enabled']=($_POST['enabled']??'')==='1';}
        if($adminRecord){foreach(['name','email'] as $key)if(is_string($_POST[$key]??null))$adminRecord[$key]=$_POST[$key];$adminRecord['active']=($_POST['active']??'')==='1';}
    }
}
$profiles=$db->query('SELECT id,name,from_email,smtp_host,enabled,version FROM commercial_mail_profiles ORDER BY enabled DESC,id DESC')->fetchAll();
$admins=$db->query('SELECT id,name,email,active,auth_version FROM commercial_admin_accounts ORDER BY active DESC,name')->fetchAll();
$mailCounts=$db->query('SELECT COUNT(*) total,SUM(sent_at IS NULL) pending,SUM(sent_at IS NULL AND attempts>=5) failed FROM commercial_mail_outbox')->fetch();
require __DIR__.'/html/commercial/admin-management.php';
