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

function commercialDemoNextStep(PDO $db,array $request,string $side='client'): array
{
    $result=['title'=>'Solicitud enviada','message'=>$side==='admin'?'Revisa los datos de la solicitud y decide si corresponde aprobarla o rechazarla.':'Administración revisará tu solicitud. Puedes escribirnos desde Conversación.','href'=>'','label'=>''];
    if($request['status']==='rejected')return array_replace($result,['title'=>'Solicitud rechazada','message'=>$side==='admin'?'El cliente puede consultar el motivo y enviar una nueva solicitud.':'Consulta el motivo en la conversación. Si lo necesitas, puedes enviar una nueva solicitud.']);
    if($request['status']!=='approved')return $result;
    $env=commercialEnvironment($db,(int)$request['id']);
    if(!$env)return array_replace($result,['title'=>'Preparación del ambiente','message'=>$side==='admin'?'Prepara la empresa, el usuario y las condiciones de la demo en la pestaña Preparación de ambiente.':'Administración está preparando tu empresa y tu usuario de acceso.']);
    $status=platformLicenseStatus($env);
    if($status==='pending'&&$env['state']==='active')return array_replace($result,['title'=>'Tu demo comienza el '.$env['starts_on'],'message'=>'El acceso se habilitará al comenzar la vigencia aprobada. No necesitas activar nuevamente la demo.']);
    if($status==='active')return array_replace($result,['title'=>$side==='admin'?'La demo está activa':'Tu demo está activa','message'=>$side==='admin'?'El cliente ya puede ingresar al sistema desde su solicitud.':'Ya puedes ingresar al sistema. Consulta las instrucciones de primer ingreso junto al botón de acceso.']);
    if(in_array($status,['expired','suspended'],true))return array_replace($result,['title'=>$status==='expired'?'Tu demo venció':'Tu demo está suspendida','message'=>$side==='admin'?'La renovación o reactivación se administra desde Ajustes → Licencias con la cuenta de dueño.':'Contacta a administración desde Conversación para revisar la renovación o reactivación.']);
    $assignment=demoSetupAssignment($db,(int)$request['id']);$owner=$assignment['configured_by']??'admin';
    $state=demoSetupState($db,(int)$request['id']);$steps=demoSetupSteps($env);$first='';foreach($steps as $key=>$definition)if(!isset($state['steps'][$key])){$first=$key;break;}
    $responsible=($side==='client'&&$owner==='client')||($side==='admin'&&$owner==='admin');
    if(!$responsible)return array_replace($result,['title'=>$owner==='client'?'Configuración por el cliente':'Configuración por administración','message'=>$owner==='client'?'El cliente está completando su ambiente. Puedes consultar su avance.':'Administración está configurando tu ambiente. Te avisaremos cuando puedas ingresar.']);
    if($state['mode']==='manual'||$first===''){
        require_once __DIR__.'/commercial-activation.php';$review=demoActivationReview($db,$env);
        return array_replace($result,['title'=>$review['ready']?'Revisa y activa la demo':'Hay requisitos pendientes por corregir','message'=>$review['ready']?'La configuración está lista para su validación y activación.':count($review['blocking']).' requisitos impiden activar la demo. Abre la revisión para corregirlos.','href'=>demoSetupPageUrl((int)$request['id'],'final',true,$side==='client'),'label'=>'Abrir revisión final']);
    }
    return array_replace($result,['title'=>'Completa la configuración de la empresa','message'=>$state['mode']==='unselected'?'Elige la modalidad para continuar con la preparación.':'Siguiente paso: '.$steps[$first]['name'].'. Puedes guardar y continuar después.','href'=>demoSetupPageUrl((int)$request['id'],$state['mode']==='unselected'?'':$first,true,$side==='client'),'label'=>'Continuar configuración']);
}
