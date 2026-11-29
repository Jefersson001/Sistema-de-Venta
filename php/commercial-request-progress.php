<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-onboarding.php';

function commercialRequestProgress(PDO $db,array $request): array
{
    $labels=commercialDemoPhases($request['status']);$seen=['new'];
    $q=$db->prepare('SELECT DISTINCT status FROM commercial_demo_events WHERE request_id=?');$q->execute([$request['id']]);$seen=array_merge($seen,$q->fetchAll(PDO::FETCH_COLUMN));
    $current=$request['status'];
    if($current==='approved'){
        $labels+=['preparation'=>'Preparación de ambiente','configuration'=>'Configuración','validation'=>'Validación','active'=>'Demo activa'];
        $environment=commercialEnvironment($db,(int)$request['id']);$current='preparation';
        if($environment){
            $current='configuration';$licenseStatus=platformLicenseStatus($environment);
            if($db->query("SHOW TABLES LIKE 'commercial_demo_setup'")->fetch()){$state=demoSetupState($db,(int)$request['id']);$steps=demoSetupSteps($environment);if($state['mode']==='manual'||count(array_intersect(array_keys($steps),array_keys($state['steps'])))===count($steps))$current='validation';}
            if($licenseStatus==='active')$current='active';
            elseif(in_array($licenseStatus,['expired','suspended'],true)){$current=$licenseStatus;$labels[$current]=$current==='expired'?'Demo vencida':'Demo suspendida';}
        }
        $keys=array_keys($labels);$position=array_search($current,$keys,true);$seen=array_merge($seen,array_slice($keys,0,$position));
    }
    $phases=[];foreach($labels as $key=>$label)$phases[]=['key'=>$key,'label'=>$label,'current'=>$current===$key,'recorded'=>in_array($key,$seen,true)||($key==='active'&&$current==='active')];
    return $phases;
}
function demoSetupPageUrl(int $request,string $step='',bool $inRequest=false,bool $clientSetup=false): string
{
    if($clientSetup)return authBasePath().'/portal-demo.php?'.http_build_query(['request'=>$request,'tab'=>'preparacion','setup_step'=>$step]);
    return authBasePath().($inRequest?'/solicitudes-demo.php?'.http_build_query(['request'=>$request,'tab'=>'configuracion','setup_step'=>$step]):'/configurar-demo.php?'.http_build_query(['request'=>$request,'step'=>$step]));
}
