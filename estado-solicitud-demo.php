<?php
declare(strict_types=1);
require_once __DIR__.'/php/commercial-chat.php';
require_once __DIR__.'/php/commercial-provisioning.php';
require_once __DIR__.'/php/commercial-request-progress.php';
require_once __DIR__.'/php/commercial-demo-support.php';
authStartSession();authPrivacyHeaders();header('Content-Type: application/json; charset=utf-8');
try{
    if($_SERVER['REQUEST_METHOD']!=='GET')throw new InvalidArgumentException('Método no admitido.',405);
    $side=$_GET['side']??'';if(!is_string($side)||!in_array($side,['client','admin'],true))throw new InvalidArgumentException('Canal no válido.',422);
    $user=$side==='client'?commercialPortalUser():commercialAdminCurrent();if(!$user)throw new InvalidArgumentException('Inicia sesión de nuevo.',401);
    $id=filter_var($_GET['request']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)throw new InvalidArgumentException('Solicitud no disponible.',404);
    $db=createDatabaseConnection(true);commercialChatRequest($db,$id,$side,(int)$user['id']);
    $q=$db->prepare('SELECT status,version FROM commercial_demo_requests WHERE id=?');$q->execute([$id]);$row=$q->fetch();
    $phases=commercialRequestProgress($db,$row+['id'=>$id]);
    $environment=commercialEnvironment($db,$id);
    echo json_encode(['status'=>$row['status'],'version'=>(int)$row['version'],'phases'=>$phases,'access'=>$side==='client'&&commercialDemoAccess($db,$row+['id'=>$id]),'license_label'=>$environment?commercialDemoLicenseLabel($environment):'','next_step'=>commercialDemoNextStep($db,$row+['id'=>$id],$side),'demo_time'=>$side==='client'&&$environment?commercialDemoTime($db,$environment):null],JSON_THROW_ON_ERROR);
}catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[401,404,405],true)?$e->getCode():422);echo json_encode(['error'=>$e->getMessage()]);}
catch(Throwable $e){http_response_code(503);echo json_encode(['error'=>'No pudimos actualizar el estado.']);}
