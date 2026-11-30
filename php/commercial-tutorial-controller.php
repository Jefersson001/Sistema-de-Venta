<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-tutorials.php';
require_once __DIR__.'/ui-icons.php';

function renderCommercialTutorials(): void
{
    authStartSession();authPrivacyHeaders();$base=authBasePath();$e='authEscape';
    $side=$_GET['side']??'client';if(!in_array($side,['admin','client'],true))authStop(404,'Vista no disponible.');$admin=$side==='admin';
    if($admin)$user=commercialAdminRequire();else{$user=commercialPortalUser();if(!$user){header('Location: '.$base.'/portal-demo.php?view=login',true,303);return;}}
    $db=createDatabaseConnection(true);$activeDemo=$admin||tutorialClientHasActiveDemo($db,(int)$user['id']);
    $method=$_SERVER['REQUEST_METHOD'];if(!in_array($method,['GET','POST'],true))authStop(405,'Método no admitido.');
    $form=$admin&&in_array($_GET['form']??'',['section','video'],true)?$_GET['form']:'';
    $id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:null;
    $sectionId=filter_var($_GET['section']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:null;
    $videoId=filter_var($_GET['video']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:null;
    $errors=[];$saved=($_GET['saved']??'')==='1';$record=null;$input=[];
    if($form&&$id){$table=$form==='section'?'commercial_tutorial_sections':'commercial_tutorial_videos';$q=$db->prepare("SELECT * FROM $table WHERE id=?");$q->execute([$id]);$record=$q->fetch();if(!$record)authStop(404,'Registro no disponible.');if($form==='video')$sectionId=(int)$record['section_id'];}
    $input=['title'=>'','description'=>'','requires_demo'=>'1','active'=>'1','sort_order'=>'0','section_id'=>(string)($sectionId??''),'source'=>'upload','link_url'=>'','version'=>'0'];
    if($record){foreach(['title','description','requires_demo','active','sort_order','section_id','version'] as $key)if(isset($record[$key]))$input[$key]=(string)$record[$key];if($form==='video'){$input['source']=$record['source_type']==='upload'?'upload':'link';if($input['source']==='link')$input['link_url']=$record['source_type']==='youtube'?'https://www.youtube.com/watch?v='.$record['external_id']:'https://vimeo.com/'.$record['external_id'];}}
    if($method==='POST'){
        if(!$admin||!$form)authStop(403,'No tienes permiso para modificar los tutoriales.');
        try{
            if((int)($_SERVER['CONTENT_LENGTH']??0)>11*1024*1024||((int)($_SERVER['CONTENT_LENGTH']??0)>0&&!$_POST&&!$_FILES))throw new InvalidArgumentException('La carga supera el límite del servidor. Utiliza un archivo de hasta 10 MB o un enlace de YouTube/Vimeo.',413);
            if(!authCheckCsrf($_POST['csrf']??null))throw new InvalidArgumentException('El formulario venció. Recarga la página.',403);
            foreach(array_keys($input) as $key)$input[$key]=is_string($_POST[$key]??null)?$_POST[$key]:'';
            $savedId=tutorialSave($db,(int)$user['id'],$form,$id,$_POST,is_array($_FILES['video_file']??null)?$_FILES['video_file']:[]);
            $destination=$base.'/tutoriales.php?side=admin&'.($form==='section'?'section='.$savedId:'section='.(int)$_POST['section_id']).'&saved=1';header('Location: '.$destination,true,303);return;
        }catch(InvalidArgumentException $error){http_response_code(in_array($error->getCode(),[403,404,409,413],true)?$error->getCode():422);$errors[]=$error->getMessage();}
        catch(Throwable $error){error_log('Tutoriales: '.$error->getMessage());http_response_code(503);$errors[]='No se pudo guardar el tutorial. Comprueba el almacenamiento e inténtalo nuevamente.';}
    }
    $sections=tutorialSections($db,$admin,$activeDemo);$section=null;foreach($sections as $item)if((int)$item['id']===$sectionId)$section=$item;
    if($sectionId&&!$section&&!$form)authStop(404,'Sección no disponible.');
    $video=$videoId?tutorialVideo($db,$videoId,$admin,$activeDemo):null;
    if($videoId&&!$video)authStop(404,'Video no disponible.');
    if($video){$sectionId=(int)$video['section_id'];foreach($sections as $item)if((int)$item['id']===$sectionId)$section=$item;}
    $videos=[];if($section){$q=$db->prepare('SELECT * FROM commercial_tutorial_videos WHERE section_id=?'.($admin?'':' AND active=1'.($activeDemo?'':' AND requires_demo=0')).' ORDER BY sort_order,title,id');$q->execute([$sectionId]);$videos=$q->fetchAll();}
    $canRequest=false;$total=0;$accountPage=false;$newRequestPage=false;$tutorialPage=true;
    if(!$admin){$q=$db->prepare('SELECT COUNT(*) FROM commercial_demo_requests WHERE portal_account_id=?');$q->execute([$user['id']]);$total=(int)$q->fetchColumn();$canRequest=commercialBlockingDemo($db,(int)$user['id'])===null;}
    require dirname(__DIR__).'/html/commercial/tutorials.php';
}

function serveCommercialTutorial(): void
{
    authStartSession();authPrivacyHeaders();$side=$_GET['side']??'client';
    if(!in_array($side,['admin','client'],true))authStop(404,'Video no disponible.');$admin=$side==='admin';
    $user=$admin?commercialAdminCurrent():commercialPortalUser();if(!$user)authStop(401,'Inicia sesión para ver el video.');
    if(!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true))authStop(405,'Método no admitido.');
    $id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)authStop(404,'Video no disponible.');
    $db=createDatabaseConnection(true);$video=tutorialVideo($db,(int)$id,$admin,$admin||tutorialClientHasActiveDemo($db,(int)$user['id']));
    if(!$video||$video['source_type']!=='upload')authStop(404,'Video no disponible.');
    $path=tutorialFilePath($video['file_key']);$handle=@fopen($path,'rb');if(!$handle)authStop(404,'Archivo no disponible.');$stat=fstat($handle);$size=(int)$stat['size'];
    $start=0;$end=$size-1;$partial=false;$range=$_SERVER['HTTP_RANGE']??'';
    if($range!==''){
        if(!preg_match('/^bytes=([0-9]*)-([0-9]*)$/D',$range,$match)||($match[1]===''&&$match[2]==='')){fclose($handle);header('Content-Range: bytes */'.$size);authStop(416,'Rango no disponible.');}
        if($match[1]===''){$suffix=(int)$match[2];$start=max(0,$size-$suffix);if($suffix===0)$start=$size;}
        else{$start=(int)$match[1];if($match[2]!=='')$end=min($end,(int)$match[2]);}
        if($start>$end||$start>=$size){fclose($handle);header('Content-Range: bytes */'.$size);authStop(416,'Rango no disponible.');}$partial=true;
    }
    session_write_close();header('X-Content-Type-Options: nosniff');header('Content-Type: '.$video['mime_type']);header('Accept-Ranges: bytes');header('Content-Length: '.($end-$start+1));header('Content-Disposition: inline; filename="tutorial.'.($video['mime_type']==='video/mp4'?'mp4':'webm').'"');
    if($partial){http_response_code(206);header('Content-Range: bytes '.$start.'-'.$end.'/'.$size);}
    if($_SERVER['REQUEST_METHOD']==='HEAD'){fclose($handle);return;}
    fseek($handle,$start);$remaining=$end-$start+1;while($remaining>0&&!feof($handle)&&!connection_aborted()){$chunk=fread($handle,min(1024*1024,$remaining));if($chunk===false||$chunk==='')break;echo $chunk;$remaining-=strlen($chunk);}fclose($handle);
}
