<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-activation.php';
require_once __DIR__.'/ui-icons.php';
require_once __DIR__.'/commercial-request-progress.php';

function renderDemoSetup(bool $inline=false,?int $requestId=null): ?array
{
    $user=commercialAdminRequire();authPrivacyHeaders();$method=$inline?'GET':$_SERVER['REQUEST_METHOD'];$errors=[];$inRequest=$inline||($_GET['in_request']??'')==='1';
    if(!in_array($method,['GET','POST'],true))authStop(405,'Método no admitido.');
    $id=$requestId??accessId($_GET['request']??null);if(!$id)authStop(404,'Solicitud no disponible.');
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
                header('Location: '.demoSetupPageUrl($id,'final',$inRequest).'&activated=1',true,303);return null;
            }
            $state=demoSetupSave($db,$id,filter_var($_POST['version']??null,FILTER_VALIDATE_INT)?:0,(int)$user['id'],$action,$_POST);
            $next='';foreach(array_keys($steps) as $key)if(!isset($state['steps'][$key])){$next=$key;break;}
            if($action==='mode'&&$state['mode']==='manual')$next='';
            if($action==='step'&&$next==='')$next='final';
            header('Location: '.demoSetupPageUrl($id,$next,$inRequest).'&saved=1',true,303);return null;
        }catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[403,409],true)?$e->getCode():422);$errors[]=$e->getMessage();}
        catch(PDOException $e){error_log('Configuración demo: '.$e->getMessage());http_response_code(422);$errors[]='No se guardó el paso. Revisa los nombres duplicados y las relaciones de las líneas.';}
        catch(Throwable $e){error_log('Asistente demo: '.$e->getMessage());http_response_code(503);$errors[]='No se pudo completar este paso. No se guardaron cambios parciales.';}
        if($inRequest){$preserve=array_intersect_key($_POST,array_flip(['name','legal_name','tax_id','phone','email','website','address','primary_code','alternate_code','rate','rate_date','warehouses','categories','accounts','terms','taxes','tables','reviewed']));$_SESSION['demo_setup_error'][$id]=['errors'=>$errors,'input'=>$preserve];header('Location: '.demoSetupPageUrl($id,is_string($_GET['step']??null)?$_GET['step']:'',$inRequest),true,303);return null;}
    }
    $selected=($inline?($_GET['setup_step']??''):($_GET['step']??''));if(!is_string($selected)||($selected!==''&&$selected!=='final'&&!isset($steps[$selected])))authStop(404,'Paso no disponible.');
    $firstPending='';foreach(array_keys($steps) as $key)if(!isset($state['steps'][$key])){$firstPending=$key;break;}
    if($selected!==''&&$selected!=='final')foreach(array_keys($steps) as $key){if($key===$selected)break;if(!isset($state['steps'][$key]))authStop(409,'Completa primero los pasos anteriores.');}
    if($state['mode']==='unselected'&&$selected!=='final')$selected='';
    $data=demoSetupData($db,$environment);$base=authBasePath();$e='authEscape';
    $editable=$environment['state']==='pending';$completed=count(array_intersect(array_keys($steps),array_keys($state['steps'])));
    if($selected==='final'){$review=demoActivationReview($db,$environment);$activation=demoActivationRecord($db,$id);$currentLicense=platformLicense($db,(int)$environment['organization_id']);}
    if($inline&&isset($_SESSION['demo_setup_error'][$id])){$flash=$_SESSION['demo_setup_error'][$id];$errors=$flash['errors'];$replayedInput=$flash['input'];unset($_SESSION['demo_setup_error'][$id]);}
    if($inline)return get_defined_vars();
    require dirname(__DIR__).'/html/commercial/onboarding.php';
    return null;
}
