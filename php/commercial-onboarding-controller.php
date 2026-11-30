<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-activation.php';
require_once __DIR__.'/ui-icons.php';
require_once __DIR__.'/commercial-request-progress.php';
require_once __DIR__.'/commercial-portal-auth.php';

function renderDemoSetup(bool $inline=false,?int $requestId=null,bool $clientSetup=false): ?array
{
    if($clientSetup){$user=commercialPortalUser();if(!$user){header('Location: '.authBasePath().'/portal-demo.php?view=login',true,303);return null;}}
    else $user=commercialAdminRequire();
    authPrivacyHeaders();$method=$inline?'GET':$_SERVER['REQUEST_METHOD'];$errors=[];$inRequest=$clientSetup||$inline||($_GET['in_request']??'')==='1';
    if(!in_array($method,['GET','POST'],true))authStop(405,'Método no admitido.');
    $id=$requestId??accessId($_GET['request']??null);if(!$id)authStop(404,'Solicitud no disponible.');
    $db=createDatabaseConnection(true);
    if($clientSetup&&!demoClientSetupVisible($db,$id,(int)$user['id']))authStop(403,'No tienes permiso para consultar este ambiente.');
    if($clientSetup&&$method==='POST'&&!demoClientSetupAllowed($db,$id,(int)$user['id']))authStop(403,'La demo ya no permite cambios ni activación.');
    $environment=commercialEnvironment($db,$id);if(!$environment)authStop(404,'Primero prepara el ambiente de la solicitud.');
    $q=$db->prepare('SELECT status,business_name FROM commercial_demo_requests WHERE id=?');$q->execute([$id]);$request=$q->fetch();
    if(!$request||$request['status']!=='approved')authStop(409,'La solicitud debe estar aprobada.');
    $state=demoSetupState($db,$id);$steps=demoSetupSteps($environment);$completed=count(array_intersect(array_keys($steps),array_keys($state['steps'])));$setupLocked=$completed===count($steps);$assignment=demoSetupAssignment($db,$id);$setupEndpoint=$clientSetup?'/configurar-demo-cliente.php':'/configurar-demo.php';$flashKey=$clientSetup?'demo_client_setup_error':'demo_setup_error';
    if($method==='POST'){
        if(!authCheckCsrf($_POST['csrf']??null))authStop(403,'El formulario venció. Recarga la página.');
        if((int)($_SERVER['CONTENT_LENGTH']??0)>60000)authStop(413,'El formulario es demasiado extenso.');
        try{
            $action=$_POST['action']??'';if(!is_string($action))throw new InvalidArgumentException('Acción no válida.');
            if($clientSetup&&!in_array($action,['step','reopen','validate','activate'],true))throw new InvalidArgumentException('Solo puedes guardar tus pasos, corregirlos, validar la configuración y activar la demo.',403);
            if($action==='validate'){
                if(!$clientSetup)throw new InvalidArgumentException('Solo el cliente responsable puede validar esta configuración.',403);
                if(!$setupLocked)throw new InvalidArgumentException('Completa todos los pasos antes de validar la configuración.',409);
                $review=demoActivationReview($db,$environment);$license=platformLicense($db,(int)$environment['organization_id']);
                $_SESSION['demo_client_activation_review'][$id]=['fingerprint'=>$review['fingerprint'],'license_version'=>(int)$license['version']];
                header('Location: '.demoSetupPageUrl($id,'final',$inRequest,true).'&validated=1',true,303);return null;
            }
            if($action==='activate'){
                if($clientSetup){
                    $review=demoActivationReview($db,$environment);$license=platformLicense($db,(int)$environment['organization_id']);
                    $validated=$_SESSION['demo_client_activation_review'][$id]??null;
                    if(!is_array($validated)||!is_string($validated['fingerprint']??null)||!hash_equals($review['fingerprint'],$validated['fingerprint'])||(int)($validated['license_version']??0)!==(int)$license['version'])
                        throw new InvalidArgumentException('Valida nuevamente la configuración antes de activar la demo.',409);
                    demoActivate($db,$id,0,$_POST,(int)$user['id']);unset($_SESSION['demo_client_activation_review'][$id]);
                    commercialMailTryDrain($db);header('Location: '.authBasePath().'/portal-demo.php?request='.$id.'&tab=datos&activated=1',true,303);return null;
                }
                demoActivate($db,$id,(int)$user['id'],$_POST);commercialMailTryDrain($db);
                header('Location: '.demoSetupPageUrl($id,'final',$inRequest,false).'&activated=1',true,303);return null;
            }
            $state=demoSetupSave($db,$id,filter_var($_POST['version']??null,FILTER_VALIDATE_INT)?:0,$clientSetup?0:(int)$user['id'],$action,$_POST,$clientSetup?(int)$user['id']:null);
            if($clientSetup)unset($_SESSION['demo_client_activation_review'][$id]);
            if($action==='assignment'){header('Location: '.authBasePath().'/'.($inRequest?'solicitudes-demo.php?request='.$id.'&tab=preparacion':'preparar-demo.php?request='.$id).'&assigned=1',true,303);return null;}
            $next='';foreach(array_keys($steps) as $key)if(!isset($state['steps'][$key])){$next=$key;break;}
            if($action==='mode'&&$state['mode']==='manual')$next='final';
            if($action==='mode'&&(demoSetupAssignment($db,$id)['configured_by']??'admin')==='client')$next='';
            if($action==='step'&&$next==='')$next='final';
            header('Location: '.demoSetupPageUrl($id,$next,$inRequest,$clientSetup).'&saved=1',true,303);return null;
        }catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[403,409],true)?$e->getCode():422);$errors[]=$e->getMessage();}
        catch(PDOException $e){error_log('Configuración demo: '.$e->getMessage());http_response_code(422);$errors[]='No se guardó el paso. Revisa los nombres duplicados y las relaciones de las líneas.';}
        catch(Throwable $e){error_log('Asistente demo: '.$e->getMessage());http_response_code(503);$errors[]='No se pudo completar este paso. No se guardaron cambios parciales.';}
        if($inRequest){$preserve=array_intersect_key($_POST,array_flip(['name','legal_name','tax_id','phone','email','website','address','primary_code','alternate_code','rate','rate_date','warehouses','categories','accounts','terms','taxes','tables','reviewed']));$_SESSION[$flashKey][$id]=['errors'=>$errors,'input'=>$preserve];header('Location: '.demoSetupPageUrl($id,is_string($_GET['step']??null)?$_GET['step']:'',$inRequest,$clientSetup),true,303);return null;}
    }
    $changeMode=($_GET['change_mode']??'')==='1';
    $selected=($inline?($_GET['setup_step']??''):($_GET['step']??''));if(!is_string($selected)||($selected!==''&&$selected!=='final'&&!isset($steps[$selected])))authStop(404,'Paso no disponible.');
    if($state['mode']==='manual'&&$selected===''&&!$changeMode)$selected='final';
    if($state['mode']==='manual'&&$selected!==''&&$selected!=='final')$selected='final';
    if($clientSetup&&($assignment['configured_by']??'admin')!=='client')$selected='final';
    $firstPending='';foreach(array_keys($steps) as $key)if(!isset($state['steps'][$key])){$firstPending=$key;break;}
    if($setupLocked&&$selected!==''&&$selected!=='final'&&$inline)$selected='final';
    if($selected!==''&&$selected!=='final')foreach(array_keys($steps) as $key){if($key===$selected)break;if(!isset($state['steps'][$key]))authStop(409,'Completa primero los pasos anteriores.');}
    if($state['mode']==='unselected'&&$selected!=='final')$selected='';
    $data=demoSetupData($db,$environment);$base=authBasePath();$e='authEscape';
    $editable=$environment['state']==='pending';
    $setupEditable=$editable&&!$setupLocked&&($clientSetup||($assignment['configured_by']??'admin')==='admin');
    $canReopen=$editable&&$setupLocked&&$state['mode']==='guided'&&($clientSetup?($assignment['configured_by']??'admin')==='client':($assignment['configured_by']??'admin')==='admin');
    $clientActivationReviewed=false;$clientActivationReady=false;$initialPassword=null;
    if($selected==='final'){
        $review=demoActivationReview($db,$environment);$activation=demoActivationRecord($db,$id);$currentLicense=platformLicense($db,(int)$environment['organization_id']);
        $licenseStatus=platformLicenseStatus($currentLicense);
        if($licenseStatus==='active')$initialPassword=commercialDemoInitialPassword($db,$environment);
        if($clientSetup){
            $validated=$_SESSION['demo_client_activation_review'][$id]??null;
            $clientActivationReviewed=is_array($validated)&&is_string($validated['fingerprint']??null)
                &&hash_equals($review['fingerprint'],$validated['fingerprint'])
                &&(int)($validated['license_version']??0)===(int)$currentLicense['version'];
            $clientActivationReady=$clientActivationReviewed&&$review['ready'];
        }
    }
    if($inline&&isset($_SESSION[$flashKey][$id])){$flash=$_SESSION[$flashKey][$id];$errors=$flash['errors'];$replayedInput=$flash['input'];unset($_SESSION[$flashKey][$id]);}
    if($clientSetup&&!$inline){header('Location: '.demoSetupPageUrl($id,$selected,true,true),true,303);return null;}
    if($inline)return get_defined_vars();
    require dirname(__DIR__).'/html/commercial/onboarding.php';
    return null;
}
