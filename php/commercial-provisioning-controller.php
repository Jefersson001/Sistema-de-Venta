<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-provisioning.php';
require_once __DIR__.'/commercial-onboarding.php';
require_once __DIR__.'/commercial-repository.php';
require_once __DIR__.'/ui-icons.php';
require_once __DIR__.'/commercial-request-progress.php';

function renderCommercialPreparation(bool $inline=false,?int $requestId=null): ?array
{
    $user=commercialAdminRequire();authPrivacyHeaders();$method=$inline?'GET':$_SERVER['REQUEST_METHOD'];$errors=[];$inRequest=$inline||($_GET['in_request']??'')==='1';
    if(!in_array($method,['GET','POST'],true))authStop(405,'Método no admitido.');
    $id=$requestId??accessId($_GET['request']??null);if(!$id)authStop(404,'Solicitud no disponible.');
    $db=createDatabaseConnection(true);$q=$db->prepare('SELECT * FROM commercial_demo_requests WHERE id=?');$q->execute([$id]);$request=$q->fetch();
    if(!$request)authStop(404,'Solicitud no disponible.');
    if($request['status']!=='approved')authStop(409,'Primero debes aprobar la solicitud.',false,authBasePath().'/solicitudes-demo.php?request='.$id);
    $environment=commercialEnvironment($db,$id);
    $setupAssignment=$environment?demoSetupAssignment($db,$id):null;
    $setupState=null;$setupComplete=false;$showSetupNext=false;
    if($environment){
        $setupState=demoSetupState($db,$id);$setupSteps=demoSetupSteps($environment);
        $setupComplete=count(array_intersect(array_keys($setupSteps),array_keys($setupState['steps'])))===count($setupSteps);
        $showSetupNext=($setupAssignment['configured_by']??'admin')!=='client'
            &&platformLicenseStatus($environment)==='pending'
            &&$setupState['mode']!=='manual'
            &&!$setupComplete;
    }
    $input=['organization_name'=>mb_substr($request['business_name'],0,160),'company_name'=>mb_substr($request['business_name'],0,160),
        'user_name'=>$request['full_name'],'login'=>mb_strlen($request['email'])<=120?$request['email']:'demo.'.$id,
        'duration_days'=>'15','company_limit'=>(string)max(1,(int)$request['company_count']),
        'user_limit'=>['1-3'=>'3','4-6'=>'6','7-12'=>'12','13-25'=>'25','26+'=>'26'][$request['user_count']]??'3',
        'modules'=>array_keys(accessModules()),'configured_by'=>($request['setup_preference']??'admin')==='client'?'client':'admin'];
    if($method==='POST') {
        if(!authCheckCsrf($_POST['csrf']??null))authStop(403,'El formulario venció. Recarga la página.');
        if((int)($_SERVER['CONTENT_LENGTH']??0)>20000)authStop(413,'El formulario es demasiado extenso.');
        try {
            commercialPrepareEnvironment($db,$id,accessId($_POST['version']??null)??0,$_POST,(int)$user['id']);
            header('Location: '.($inRequest?authBasePath().'/solicitudes-demo.php?request='.$id.'&tab=preparacion&prepared=1':authBasePath().'/preparar-demo.php?request='.$id.'&prepared=1'),true,303);return null;
        }catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[403,404,409],true)?$e->getCode():422);$errors[]=$e->getMessage();foreach(array_keys($input) as $key)if($key==='modules'?is_array($_POST[$key]??null):is_string($_POST[$key]??null))$input[$key]=$_POST[$key];}
        catch(Throwable $e){error_log('Preparación demo: '.$e->getMessage());http_response_code(503);$errors[]='No se pudo completar la preparación. No se guardaron cambios parciales. Inténtalo de nuevo.';}
        $environment=commercialEnvironment($db,$id);
        if($inRequest){$_SESSION['demo_preparation_error'][$id]=['errors'=>$errors,'input'=>$input];header('Location: '.authBasePath().'/solicitudes-demo.php?request='.$id.'&tab=preparacion',true,303);return null;}
    }
    if($inline&&isset($_SESSION['demo_preparation_error'][$id])){$flash=$_SESSION['demo_preparation_error'][$id];unset($_SESSION['demo_preparation_error'][$id]);$errors=$flash['errors'];$input=$flash['input'];}
    $base=authBasePath();$e='authEscape';if($inline)return get_defined_vars();
    require dirname(__DIR__).'/html/commercial/preparation.php';
    return null;
}
