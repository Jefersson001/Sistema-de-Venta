<?php
declare(strict_types=1);
require_once __DIR__.'/php/commercial-account-services.php';
authStartSession();authPrivacyHeaders();header('Content-Type: application/json; charset=utf-8');
try{
    $user=commercialAdminCurrent();if(!$user)throw new InvalidArgumentException('Acceso administrativo requerido.',401);
    if($_SERVER['REQUEST_METHOD']!=='POST')throw new InvalidArgumentException('Método no admitido.',405);
    if((int)($_SERVER['CONTENT_LENGTH']??0)>3000||!authCheckCsrf($_POST['csrf']??null))throw new InvalidArgumentException('Recarga la página antes de probar.',403);
    $db=createDatabaseConnection(true);commercialPortalLimit($db,'test-smtp',(string)$user['id'],5);
    $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)throw new InvalidArgumentException('Guarda la configuración antes de probar.');
    $settings=commercialPlatformMail($db,true,$id);if(!$settings['id'])throw new InvalidArgumentException('Configuración no disponible.',404);
    if((string)($_POST['version']??'')!==(string)$settings['version'])throw new InvalidArgumentException('La configuración cambió. Recarga antes de probar.',409);
    if(!$settings['has_password'])throw new InvalidArgumentException('Guarda una contraseña de aplicación antes de probar.');
    $recipient=commercialPortalEmail($_POST['recipient']??'');
    commercialDeliverMail($settings,$recipient,'Konta · Prueba de correo del portal',"Esta es una prueba de la configuración guardada: ".$settings['name'].".\n\nEl correo fue aceptado por el servidor SMTP.\n\nEquipo Konta");
    echo json_encode(['ok'=>true,'message'=>'El servidor SMTP aceptó el correo de prueba. Revisa la bandeja de entrada y spam del destinatario.']);
}catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[401,403,404,405,409,429],true)?$e->getCode():422);echo json_encode(['error'=>$e->getMessage()]);}
catch(Throwable $e){http_response_code(502);echo json_encode(['error'=>$e instanceof RuntimeException&&$e->getPrevious()?$e->getMessage():'No pudimos realizar la prueba de correo. Revisa la configuración.']);}
