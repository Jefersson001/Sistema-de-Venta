<?php
declare(strict_types=1);
function commercialNow(): string {return (new DateTimeImmutable('now',new DateTimeZone('America/Caracas')))->format('Y-m-d H:i:s');}
function commercialPlatformMail(PDO $db,bool $secret=false,?int $id=null): array {
    $query=$db->prepare('SELECT * FROM commercial_mail_profiles WHERE '.($id===null?'enabled=1':'id=?').' LIMIT 1');$query->execute($id===null?[]:[$id]);
    $row=$query->fetch()?:['id'=>0,'name'=>'','version'=>0,'enabled'=>0,'smtp_host'=>'smtp.gmail.com','smtp_port'=>587,'encryption'=>'starttls','smtp_user'=>'','from_email'=>'','from_name'=>'Equipo Konta','public_url'=>'','password_cipher'=>null];
    $row['has_password']=!empty($row['password_cipher']);if(!$secret)unset($row['password_cipher']);return $row;
}
function commercialEncrypt(string $value): string {
    require_once __DIR__.'/company-mail.php';$iv=random_bytes(12);$tag='';$cipher=openssl_encrypt($value,'aes-256-gcm',companyMailKey(),OPENSSL_RAW_DATA,$iv,$tag,'commercial-portal');
    if($cipher===false)throw new RuntimeException('No se pudo proteger la configuración comercial.');return base64_encode($iv.$tag.$cipher);
}
function commercialDecrypt(string $value): string {
    require_once __DIR__.'/company-mail.php';$data=base64_decode($value,true);
    if($data===false||strlen($data)<28)throw new RuntimeException('Credencial comercial no válida.');
    $plain=openssl_decrypt(substr($data,28),'aes-256-gcm',companyMailKey(),OPENSSL_RAW_DATA,substr($data,0,12),substr($data,12,16),'commercial-portal');
    if($plain===false)throw new RuntimeException('Revisa la clave de cifrado del servidor.');return $plain;
}
function commercialMailSave(PDO $db,array $input): int {
    $host=commercialText($input['smtp_host']??'',253,true);if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.\-]*$/D',$host))throw new InvalidArgumentException('Servidor SMTP no válido.');
    $port=filter_var($input['smtp_port']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
    $security=$input['encryption']??'';if(!$port||!in_array($security,['starttls','ssl'],true))throw new InvalidArgumentException('Revisa el puerto y la seguridad SMTP.');
    $from=commercialPortalEmail($input['from_email']??'');$name=commercialText($input['from_name']??'',160,true);$user=commercialText($input['smtp_user']??'',254,true);
    if(preg_match('/[\r\n]/',$name.$user))throw new InvalidArgumentException('El remitente y el usuario SMTP deben ocupar una sola línea.');
    $url=rtrim(commercialText($input['public_url']??'',500,true),'/');$parts=parse_url($url);
    if(!filter_var($url,FILTER_VALIDATE_URL)||!$parts||!isset($parts['host'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||(!in_array($parts['scheme']??'',['https'],true)&&!(($parts['scheme']??'')==='http'&&in_array($parts['host'],['localhost','127.0.0.1'],true))))throw new InvalidArgumentException('Indica la URL HTTPS pública completa del portal; localhost admite HTTP para pruebas.');
    $password=$input['smtp_password']??'';if(!is_string($password)||strlen($password)>1024||preg_match('/[\r\n\x00]/',$password))throw new InvalidArgumentException('Credencial no válida.');
    $db->beginTransaction();try{
        $db->query('SELECT id FROM commercial_platform_settings WHERE id=1 FOR UPDATE')->fetch();$id=isset($input['id'])?filter_var($input['id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]):null;if($id===false)throw new InvalidArgumentException('Registro no válido.');
        $current=commercialPlatformMail($db,true,$id);if($id>0&&!$current['id'])throw new InvalidArgumentException('Configuración no disponible.',404);
        $nameProfile=commercialText($input['name']??($current['name']?:'Correo principal'),160,true);
        if((string)($input['version']??'')!==(string)$current['version'])throw new InvalidArgumentException('La configuración cambió. Recarga antes de guardar.',409);
        $cipher=$current['password_cipher'];
        if($cipher&&$password===''&&($input['remove_password']??'')!=='1'&&($current['smtp_host']!==$host||$current['smtp_user']!==$user||(int)$current['smtp_port']!==$port||$current['encryption']!==$security))throw new InvalidArgumentException('Introduce nuevamente la credencial al cambiar la conexión SMTP.');
        if(($input['remove_password']??'')==='1')$cipher=null;if($password!=='')$cipher=commercialEncrypt($password);
        $enabled=($input['enabled']??'')==='1';if($enabled&&!$cipher)throw new InvalidArgumentException('Configura una contraseña de aplicación para habilitar los envíos.');
        $id=(int)$current['id'];
        if($enabled)$db->prepare('UPDATE commercial_mail_profiles SET enabled=0,version=version+1 WHERE enabled<>0 AND id<>?')->execute([$id]);
        $values=[$nameProfile,(int)$enabled,$host,$port,$security,$user,$from,$name,$url,$cipher];
        if($id){$values[]=$id;$db->prepare('UPDATE commercial_mail_profiles SET name=?,enabled=?,smtp_host=?,smtp_port=?,encryption=?,smtp_user=?,from_email=?,from_name=?,public_url=?,password_cipher=?,version=version+1 WHERE id=?')->execute($values);}
        else{$db->prepare('INSERT INTO commercial_mail_profiles(name,enabled,smtp_host,smtp_port,encryption,smtp_user,from_email,from_name,public_url,password_cipher) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute($values);$id=(int)$db->lastInsertId();}
        // Retain the singleton for the previous container version during replacement.
        $active=commercialPlatformMail($db,true);$db->prepare('UPDATE commercial_platform_settings SET enabled=?,smtp_host=?,smtp_port=?,encryption=?,smtp_user=?,from_email=?,from_name=?,public_url=?,password_cipher=?,version=version+1 WHERE id=1')->execute([(int)$active['enabled'],$active['smtp_host'],$active['smtp_port'],$active['encryption'],$active['smtp_user'],$active['from_email'],$active['from_name'],$active['public_url'],$active['password_cipher']??null]);
        $db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function commercialMailQueue(PDO $db,string $key,string $to,string $subject,string $body): void {
    if(!commercialPlatformMail($db)['enabled'])return;
    $db->prepare('INSERT IGNORE INTO commercial_mail_outbox(dedupe_key,recipient,subject,body_cipher,created_at) VALUES(?,?,?,?,?)')->execute([$key,$to,$subject,commercialEncrypt($body),commercialNow()]);
}
function commercialNotifyDemo(PDO $db,int $request,string $kind): void {
    $settings=commercialPlatformMail($db);if(!$settings['enabled'])return;
    $q=$db->prepare('SELECT * FROM commercial_demo_requests WHERE id=?');$q->execute([$request]);$row=$q->fetch();if(!$row)return;
    $label=commercialStatuses()[$row['status']]??$row['status'];$url=$settings['public_url'].'/portal-demo.php?request='.$request;
    commercialMailQueue($db,'demo:'.$request.':'.$row['version'],$row['email'],'Konta · Solicitud #'.$request.' · '.$label,"Hola, {$row['full_name']}.\n\n".($kind==='new'?'Recibimos tu solicitud de demostración.':'El estado de tu solicitud es: '.$label.'.').(!empty($row['rejection_reason'])&&$row['status']==='rejected'?"\nMotivo: ".$row['rejection_reason']:'')."\n\nConsulta tu solicitud y conversa con el equipo aquí:\n".$url."\n\nEquipo Konta");
    if($kind==='new')foreach($db->query('SELECT id,email FROM commercial_admin_accounts WHERE active=1')->fetchAll() as $admin)commercialMailQueue($db,'new-demo:'.$request.':'.$admin['id'],$admin['email'],'Konta · Nueva solicitud #'.$request,"{$row['full_name']} solicitó una demostración para {$row['business_name']}.\n\n".$settings['public_url'].'/solicitudes-demo.php?request='.$request);
}
function commercialMailDrain(PDO $db,int $limit=2,?callable $transport=null): int {
    $settings=commercialPlatformMail($db,true);if(!$settings['enabled'])return 0;$sent=0;
    for($n=0;$n<$limit;$n++){
        $db->beginTransaction();try{
            $q=$db->prepare('SELECT * FROM commercial_mail_outbox WHERE sent_at IS NULL AND attempts<5 AND (next_attempt_at IS NULL OR next_attempt_at<=?) AND (locked_until IS NULL OR locked_until<?) ORDER BY id LIMIT 1 FOR UPDATE');$q->execute([commercialNow(),commercialNow()]);$job=$q->fetch();
            if(!$job){$db->commit();break;}
            $lock=(new DateTimeImmutable('now',new DateTimeZone('America/Caracas')))->modify('+2 minutes')->format('Y-m-d H:i:s');
            $db->prepare('UPDATE commercial_mail_outbox SET locked_until=?,attempts=attempts+1 WHERE id=?')->execute([$lock,$job['id']]);$db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        try{
            $body=commercialDecrypt($job['body_cipher']);
            if($transport)$transport($job['recipient'],$job['subject'],$body);else{
                require_once dirname(__DIR__).'/vendor/autoload.php';$mail=new \PHPMailer\PHPMailer\PHPMailer(true);$mail->isSMTP();$mail->Host=$settings['smtp_host'];$mail->Port=(int)$settings['smtp_port'];$mail->SMTPAuth=true;$mail->Username=$settings['smtp_user'];$mail->Password=commercialDecrypt($settings['password_cipher']);$mail->SMTPSecure=$settings['encryption']==='ssl'?'ssl':'tls';$mail->Timeout=10;$mail->CharSet='UTF-8';$mail->setFrom($settings['from_email'],$settings['from_name']);$mail->addAddress($job['recipient']);$mail->Subject=$job['subject'];$mail->Body=$body;$mail->send();
            }
            $db->prepare('UPDATE commercial_mail_outbox SET sent_at=?,locked_until=NULL,last_error=NULL WHERE id=?')->execute([commercialNow(),$job['id']]);$sent++;
        }catch(Throwable $e){$retry=(new DateTimeImmutable('now',new DateTimeZone('America/Caracas')))->modify('+10 minutes')->format('Y-m-d H:i:s');$db->prepare('UPDATE commercial_mail_outbox SET locked_until=NULL,next_attempt_at=?,last_error=? WHERE id=?')->execute([$retry,'No se pudo entregar. Revisa la conexión SMTP y la credencial.',$job['id']]);}
    }return $sent;
}
function commercialMailTryDrain(PDO $db): void {
    try{commercialMailDrain($db,2);}catch(Throwable $e){error_log('No se pudo procesar la bandeja comercial.');}
}
