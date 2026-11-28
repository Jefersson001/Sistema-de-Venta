<?php
declare(strict_types=1);
require_once __DIR__.'/php/commercial-account-services.php';
authStartSession();authPrivacyHeaders();$base=authBasePath();$e='authEscape';$errors=[];$success='';$reset=false;
$side=($_GET['side']??'client')==='admin'?'admin':'client';$scope='commercial_reset_'.$side;
try{
    $db=createDatabaseConnection(true);
    if($_SERVER['REQUEST_METHOD']==='GET'&&isset($_GET['token'])){
        $token=$_GET['token'];if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token)||!commercialResetValid($db,$side,hash('sha256',$token)))throw new InvalidArgumentException('El enlace venció o ya se utilizó. Solicita uno nuevo.');
        $_SESSION[$scope]=hash('sha256',$token);header('Location: '.$base.'/recuperar-acceso.php?side='.$side.'&restablecer=1',true,303);exit;
    }
    $reset=isset($_SESSION[$scope])&&($_GET['restablecer']??'')==='1';
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if((int)($_SERVER['CONTENT_LENGTH']??0)>8000||!authCheckCsrf($_POST['csrf']??null))throw new InvalidArgumentException('Recarga el formulario antes de continuar.',403);
        if(($_POST['action']??'')==='reset'&&$reset){
            commercialConsumeReset($db,$side,$_SESSION[$scope],$_POST);unset($_SESSION[$scope]);$side==='client'?commercialPortalForget():commercialAdminForget();$reset=false;$success='Contraseña actualizada. Ya puedes iniciar sesión.';
        }elseif(($_POST['action']??'')==='forgot'){
            $email=commercialPortalEmail($_POST['email']??'');
            try{commercialRequestReset($db,$side,$email,$_SERVER['REMOTE_ADDR']??'');}catch(InvalidArgumentException $ex){if($ex->getCode()!==429)throw $ex;}
            $success='Si el correo corresponde a una cuenta activa, recibirás un enlace para recuperar tu contraseña.';
            commercialMailDrain($db,1);
        }else throw new InvalidArgumentException('Solicitud no válida.');
    }elseif($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
}catch(InvalidArgumentException $ex){http_response_code(in_array($ex->getCode(),[403,409,429],true)?$ex->getCode():422);$errors[]=$ex->getMessage();}
catch(Throwable $ex){error_log('Recuperación comercial no disponible.');http_response_code(503);$errors[]='No pudimos procesar la solicitud. Inténtalo más tarde.';}
require __DIR__.'/html/commercial/recovery.php';
