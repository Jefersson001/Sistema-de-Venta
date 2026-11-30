<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-provisioning.php';
require_once __DIR__.'/upload-storage.php';

function tutorialClientHasActiveDemo(PDO $db,int $client): bool
{
    $q=$db->prepare("SELECT l.state,l.starts_on,l.ends_on FROM commercial_demo_requests r JOIN commercial_demo_environments e ON e.request_id=r.id JOIN platform_licenses l ON l.organization_id=e.organization_id WHERE r.portal_account_id=? AND r.status='approved'");$q->execute([$client]);
    foreach($q->fetchAll() as $license)if(platformLicenseStatus($license)==='active')return true;
    return false;
}

function tutorialSections(PDO $db,bool $admin,bool $activeDemo=false): array
{
    $where=$admin?'':' WHERE s.active=1'.($activeDemo?'':' AND s.requires_demo=0');
    $visible=$admin?'':' AND v.active=1'.($activeDemo?'':' AND v.requires_demo=0');
    return $db->query('SELECT s.*,(SELECT COUNT(*) FROM commercial_tutorial_videos v WHERE v.section_id=s.id'.$visible.') AS video_count FROM commercial_tutorial_sections s'.$where.' ORDER BY s.sort_order,s.title,s.id')->fetchAll();
}

function tutorialClientCanBrowse(PDO $db,int $client): bool
{
    if(tutorialClientHasActiveDemo($db,$client))return true;
    return (bool)$db->query('SELECT id FROM commercial_tutorial_sections WHERE active=1 AND requires_demo=0 LIMIT 1')->fetchColumn();
}

function tutorialVideo(PDO $db,int $id,bool $admin,bool $activeDemo=false): ?array
{
    $sql='SELECT v.*,s.title AS section_title,s.requires_demo AS section_requires_demo,s.active AS section_active FROM commercial_tutorial_videos v JOIN commercial_tutorial_sections s ON s.id=v.section_id WHERE v.id=?';
    if(!$admin)$sql.=' AND v.active=1 AND s.active=1'.($activeDemo?'':' AND v.requires_demo=0 AND s.requires_demo=0');
    $q=$db->prepare($sql);$q->execute([$id]);return $q->fetch()?:null;
}

function tutorialExternalVideo(string $url): array
{
    $parts=parse_url($url);
    if(!$parts||($parts['scheme']??'')!=='https'||isset($parts['user'],$parts['pass'])||isset($parts['user'])||isset($parts['port']))throw new InvalidArgumentException('Usa un enlace HTTPS de YouTube o Vimeo.');
    $host=strtolower($parts['host']??'');$path=trim($parts['path']??'','/');$id='';
    if($host==='youtu.be')$id=$path;
    elseif(in_array($host,['youtube.com','www.youtube.com','m.youtube.com','youtube-nocookie.com','www.youtube-nocookie.com'],true)){
        if($path==='watch'){parse_str($parts['query']??'',$query);$id=is_string($query['v']??null)?$query['v']:'';}
        elseif(preg_match('~^(?:embed|shorts)/([^/]+)$~D',$path,$match))$id=$match[1];
    }
    if($id!==''&&preg_match('/^[a-zA-Z0-9_-]{11}$/D',$id))return ['source_type'=>'youtube','external_id'=>$id];
    if(in_array($host,['vimeo.com','www.vimeo.com','player.vimeo.com'],true)&&preg_match('~^(?:video/)?([0-9]{1,20})$~D',$path,$match))return ['source_type'=>'vimeo','external_id'=>$match[1]];
    throw new InvalidArgumentException('El enlace no corresponde a un video válido de YouTube o Vimeo.');
}

function tutorialSourceUrl(array $video): string
{
    return match($video['source_type']){
        'youtube'=>'https://www.youtube-nocookie.com/embed/'.$video['external_id'],
        'vimeo'=>'https://player.vimeo.com/video/'.$video['external_id'],
        default=>authBasePath().'/video-tutorial.php?id='.(int)$video['id'],
    };
}

function tutorialFilePath(string $key): string
{
    if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new RuntimeException('Referencia de video no válida.');
    return privateUploadDirectory('tutorial-videos').'/'.$key.'.bin';
}

function tutorialUpload(array $file): array
{
    if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new InvalidArgumentException('No se recibió el video. Revisa el tamaño permitido por el servidor.');
    if(!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))throw new InvalidArgumentException('El archivo no es una carga válida.');
    $size=filesize($file['tmp_name']);
    if(!$size||$size>10*1024*1024)throw new InvalidArgumentException('El video debe pesar como máximo 10 MB. Para videos más grandes puedes usar YouTube o Vimeo.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if(!in_array($mime,['video/mp4','video/webm'],true))throw new InvalidArgumentException('Selecciona un archivo MP4 o WebM.');
    return ['file_key'=>bin2hex(random_bytes(32)),'original_name'=>mb_substr(basename(str_replace('\\','/',(string)($file['name']??'video'))),0,255),'mime_type'=>$mime,'byte_size'=>$size,'tmp_name'=>$file['tmp_name']];
}

function tutorialSave(PDO $db,int $admin,string $entity,?int $id,array $input,array $file=[]): int
{
    if(!in_array($entity,['section','video'],true))throw new InvalidArgumentException('Formulario no válido.');
    $fields=['title'=>commercialText($input['title']??'',160,true),'description'=>commercialText($input['description']??'',4000),
        'requires_demo'=>($input['requires_demo']??'0')==='1'?1:0,'active'=>($input['active']??'0')==='1'?1:0];
    $order=filter_var($input['sort_order']??'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>9999]]);
    if($order===false)throw new InvalidArgumentException('El orden debe ser un número entero entre 0 y 9999.');$fields['sort_order']=$order;
    $upload=null;$moved=null;$oldFile=null;$table=$entity==='section'?'commercial_tutorial_sections':'commercial_tutorial_videos';
    $db->beginTransaction();try{
        authLockState($db);$q=$db->prepare('SELECT id FROM commercial_admin_accounts WHERE id=? AND active=1 FOR UPDATE');$q->execute([$admin]);if(!$q->fetchColumn())throw new InvalidArgumentException('Administración no autorizada.',403);
        $old=null;if($id){$q=$db->prepare("SELECT * FROM $table WHERE id=? FOR UPDATE");$q->execute([$id]);$old=$q->fetch();if(!$old)throw new InvalidArgumentException('Registro no disponible.',404);
            if((int)($input['version']??0)!==(int)$old['version'])throw new InvalidArgumentException('El registro cambió en otra ventana. Recarga antes de guardar.',409);}
        if($entity==='video'){
            $section=filter_var($input['section_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$section)throw new InvalidArgumentException('Selecciona una sección.');
            $q=$db->prepare('SELECT id FROM commercial_tutorial_sections WHERE id=? FOR UPDATE');$q->execute([$section]);if(!$q->fetchColumn())throw new InvalidArgumentException('La sección no está disponible.');$fields['section_id']=$section;
            $fields+=['external_id'=>null,'file_key'=>null,'original_name'=>null,'mime_type'=>null,'byte_size'=>null];
            if(($input['source']??'')==='link'){$link=tutorialExternalVideo(commercialText($input['link_url']??'',500,true));$fields=array_replace($fields,$link);}
            elseif(($input['source']??'')==='upload'){
                $fields['source_type']='upload';
                if(($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE&&$old&&$old['source_type']==='upload')foreach(['file_key','original_name','mime_type','byte_size'] as $key)$fields[$key]=$old[$key];
                else{$upload=tutorialUpload($file);foreach(['file_key','original_name','mime_type','byte_size'] as $key)$fields[$key]=$upload[$key];}
            }else throw new InvalidArgumentException('Selecciona un archivo o un enlace de video.');
            if($old&&$old['file_key']!==$fields['file_key'])$oldFile=$old['file_key'];
        }
        if($upload){ensurePrivateUploadDirectory(privateUploadDirectory('tutorial-videos'));$moved=tutorialFilePath($upload['file_key']);if(!@move_uploaded_file($upload['tmp_name'],$moved))throw new RuntimeException('No se pudo guardar el archivo de video.');}
        $fields['updated_by']=$admin;
        if($id){$db->prepare("UPDATE $table SET ".implode(',',array_map(static fn($key)=>"$key=?",array_keys($fields))).',version=version+1 WHERE id=?')->execute([...array_values($fields),$id]);}
        else{$db->prepare("INSERT INTO $table (".implode(',',array_keys($fields)).') VALUES('.implode(',',array_fill(0,count($fields),'?')).')')->execute(array_values($fields));$id=(int)$db->lastInsertId();}
        $db->commit();if($oldFile)@unlink(tutorialFilePath($oldFile));return $id;
    }catch(Throwable $error){if($db->inTransaction())$db->rollBack();if($moved)@unlink($moved);throw $error;}
}
