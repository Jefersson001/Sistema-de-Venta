<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-activation.php';
require_once __DIR__.'/ui-icons.php';

function renderDemoSetup(): void
{
    $user=commercialAdminRequire();authPrivacyHeaders();$method=$_SERVER['REQUEST_METHOD'];$errors=[];
    if(!in_array($method,['GET','POST'],true))authStop(405,'Método no admitido.');
    $id=accessId($_GET['request']??null);if(!$id)authStop(404,'Solicitud no disponible.');
    $db=createDatabaseConnection(true);$environment=commercialEnvironment($db,$id);if(!$environment)authStop(404,'Primero prepara el ambiente de la solicitud.');
    $q=$db->prepare('SELECT status,business_name FROM commercial_demo_requests WHERE id=?');$q->execute([$id]);$request=$q->fetch();
    if(!$request||$request['status']!=='approved')authStop(409,'La solicitud debe estar aprobada.');
    $state=demoSetupState($db,$id);$steps=demoSetupSteps($environment);
    if($method==='POST'){
        if(!authCheckCsrf($_POST['csrf']??null))authStop(403,'El formulario venció. Recarga la página.');
        if((int)($_SERVER['CONTENT_LENGTH']??0)>60000)authStop(413,'El formulario es demasiado extenso.');
        try{
            $action=$_POST['action']??'';if(!is_string($action))throw new InvalidArgumentException('Acción no válida.');
            if($action==='activate'){
                demoActivate($db,$id,(int)$user['id'],$_POST);commercialMailTryDrain($db);
                header('Location: '.authBasePath().'/configurar-demo.php?request='.$id.'&step=final&activated=1',true,303);return;
            }
            $state=demoSetupSave($db,$id,filter_var($_POST['version']??null,FILTER_VALIDATE_INT)?:0,(int)$user['id'],$action,$_POST);
            $next='';foreach(array_keys($steps) as $key)if(!isset($state['steps'][$key])){$next=$key;break;}
            if($action==='mode'&&$state['mode']==='manual')$next='';
            if($action==='step'&&$next==='')$next='final';
            header('Location: '.authBasePath().'/configurar-demo.php?'.http_build_query(['request'=>$id,'step'=>$next,'saved'=>1]),true,303);return;
        }catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[403,409],true)?$e->getCode():422);$errors[]=$e->getMessage();}
        catch(PDOException $e){error_log('Configuración demo: '.$e->getMessage());http_response_code(422);$errors[]='No se guardó el paso. Revisa los nombres duplicados y las relaciones de las líneas.';}
        catch(Throwable $e){error_log('Asistente demo: '.$e->getMessage());http_response_code(503);$errors[]='No se pudo completar este paso. No se guardaron cambios parciales.';}
    }
    $selected=$_GET['step']??'';if(!is_string($selected)||($selected!==''&&$selected!=='final'&&!isset($steps[$selected])))authStop(404,'Paso no disponible.');
    $firstPending='';foreach(array_keys($steps) as $key)if(!isset($state['steps'][$key])){$firstPending=$key;break;}
    if($selected!==''&&$selected!=='final')foreach(array_keys($steps) as $key){if($key===$selected)break;if(!isset($state['steps'][$key]))authStop(409,'Completa primero los pasos anteriores.');}
    if($state['mode']==='unselected'&&$selected!=='final')$selected='';
    $data=demoSetupData($db,$environment);$base=authBasePath();$e='authEscape';
    $editable=$environment['state']==='pending';$completed=count(array_intersect(array_keys($steps),array_keys($state['steps'])));
    if($selected==='final'){$review=demoActivationReview($db,$environment);$activation=demoActivationRecord($db,$id);$currentLicense=platformLicense($db,(int)$environment['organization_id']);}
    require dirname(__DIR__).'/html/commercial/onboarding.php';
}
