<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-admin-auth.php';
require_once __DIR__.'/commercial-platform-mail.php';
function commercialUpdateProfile(PDO $db,int $actor,array $input): void {
    $name=commercialText($input['full_name']??'',160,true);$business=commercialText($input['business_name']??'',180,true);$phone=commercialText($input['phone']??'',40,true);
    if(!preg_match('/^\+?[0-9() .-]+$/D',$phone)||!preg_match('/^[0-9]{7,15}$/D',preg_replace('/\D/','',$phone)))throw new InvalidArgumentException('Escribe un teléfono válido.');
    $version=filter_var($input['profile_version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $q=$db->prepare('UPDATE commercial_portal_accounts SET full_name=?,business_name=?,phone=?,profile_version=profile_version+1 WHERE id=? AND active=1 AND profile_version=?');$q->execute([$name,$business,$phone,$actor,$version?:0]);
    if(!$q->rowCount())throw new InvalidArgumentException('Tus datos cambiaron. Recarga la página antes de guardar.',409);
}
function commercialResetTable(string $side): string {
    return match($side){'client'=>'commercial_portal_accounts','admin'=>'commercial_admin_accounts',default=>throw new InvalidArgumentException('Acceso no válido.',404)};
}
function commercialRequestReset(PDO $db,string $side,string $email,string $ip): void {
    $table=commercialResetTable($side);commercialPortalLimit($db,'reset-ip:'.$side,$ip,20);commercialPortalLimit($db,'reset-email:'.$side,$email,3);
    $settings=commercialPlatformMail($db);if(!$settings['enabled'])return;
    $db->beginTransaction();try{
        $q=$db->prepare('SELECT id,auth_version FROM '.$table.' WHERE email=? AND active=1 FOR UPDATE');$q->execute([$email]);$account=$q->fetch();
        if($account){
            $token=bin2hex(random_bytes(32));$expires=(new DateTimeImmutable('now',new DateTimeZone('America/Caracas')))->modify('+30 minutes')->format('Y-m-d H:i:s');
            $db->prepare('UPDATE commercial_password_resets SET used_at=? WHERE account_type=? AND account_id=? AND used_at IS NULL')->execute([commercialNow(),$side,$account['id']]);
            $db->prepare('INSERT INTO commercial_password_resets(token_hash,account_type,account_id,auth_version,expires_at) VALUES(?,?,?,?,?)')->execute([hash('sha256',$token),$side,$account['id'],$account['auth_version'],$expires]);
            $url=$settings['public_url'].'/recuperar-acceso.php?side='.$side.'&token='.$token;
            commercialMailQueue($db,'reset:'.hash('sha256',$token),$email,'Konta · Recupera tu contraseña',"Recibimos una solicitud para cambiar tu contraseña del ".($side==='client'?'portal del cliente':'acceso administrativo comercial').".\n\nAbre este enlace antes de 30 minutos:\n".$url."\n\nSi no lo solicitaste, puedes ignorar este correo. Tu contraseña no cambia hasta que completes el proceso.\n\nEquipo Konta");
        }$db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function commercialResetValid(PDO $db,string $side,string $hash): bool {
    $table=commercialResetTable($side);if(!preg_match('/^[a-f0-9]{64}$/D',$hash))return false;
    $q=$db->prepare('SELECT r.account_id FROM commercial_password_resets r JOIN '.$table.' a ON a.id=r.account_id AND a.active=1 AND a.auth_version=r.auth_version WHERE r.token_hash=? AND r.account_type=? AND r.used_at IS NULL AND r.expires_at>?');$q->execute([$hash,$side,commercialNow()]);return (bool)$q->fetchColumn();
}
function commercialConsumeReset(PDO $db,string $side,string $hash,array $input): void {
    $table=commercialResetTable($side);$password=authPassword($input['password']??null);
    if(!is_string($input['password_confirmation']??null)||!hash_equals($password,$input['password_confirmation']))throw new InvalidArgumentException('Las contraseñas no coinciden.');
    $db->beginTransaction();try{
        $q=$db->prepare('SELECT account_id FROM commercial_password_resets WHERE token_hash=? AND account_type=?');$q->execute([$hash,$side]);$id=$q->fetchColumn();
        if(!$id)throw new InvalidArgumentException('El enlace ya no es válido. Solicita uno nuevo.',422);
        $q=$db->prepare('SELECT id,auth_version FROM '.$table.' WHERE id=? AND active=1 FOR UPDATE');$q->execute([$id]);$account=$q->fetch();
        $q=$db->prepare('SELECT * FROM commercial_password_resets WHERE token_hash=? AND account_type=? FOR UPDATE');$q->execute([$hash,$side]);$reset=$q->fetch();
        if(!$account||!$reset||$reset['used_at']!==null||$reset['expires_at']<=commercialNow()||(int)$reset['auth_version']!==(int)$account['auth_version'])throw new InvalidArgumentException('El enlace venció o ya se utilizó. Solicita uno nuevo.');
        $db->prepare('UPDATE '.$table.' SET password_hash=?,auth_version=auth_version+1 WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),$id]);
        $db->prepare('UPDATE commercial_password_resets SET used_at=? WHERE account_type=? AND account_id=? AND used_at IS NULL')->execute([commercialNow(),$side,$id]);$db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function commercialManageAdmin(PDO $db,int $actor,array $input): int {
    $action=$input['action']??'';$db->beginTransaction();try{
        $db->query('SELECT id FROM commercial_admin_setup WHERE id=1 FOR UPDATE')->fetch();
        $q=$db->prepare('SELECT id FROM commercial_admin_accounts WHERE id=? AND active=1');$q->execute([$actor]);if(!$q->fetchColumn())throw new InvalidArgumentException('Acceso no autorizado.',403);
        if($action==='create_admin'){
            $name=commercialText($input['name']??'',160,true);$email=commercialPortalEmail($input['email']??'');$password=authPassword($input['password']??null);
            if(!is_string($input['password_confirmation']??null)||!hash_equals($password,$input['password_confirmation']))throw new InvalidArgumentException('Las contraseñas no coinciden.');
            $q=$db->prepare('SELECT id FROM commercial_admin_accounts WHERE email=?');$q->execute([$email]);if($q->fetchColumn())throw new InvalidArgumentException('Ya existe una cuenta administrativa con ese correo.');
            $db->prepare('INSERT INTO commercial_admin_accounts(name,email,password_hash) VALUES(?,?,?)')->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);$id=(int)$db->lastInsertId();
        }elseif($action==='save_admin'){
            $id=filter_var($input['id']??null,FILTER_VALIDATE_INT);$version=filter_var($input['version']??null,FILTER_VALIDATE_INT);
            $name=commercialText($input['name']??'',160,true);$email=commercialPortalEmail($input['email']??'');
            $q=$db->prepare('SELECT * FROM commercial_admin_accounts WHERE id=? FOR UPDATE');$q->execute([$id]);$row=$q->fetch();
            if(!$row||(int)$row['auth_version']!==$version)throw new InvalidArgumentException('La cuenta cambió. Recarga antes de guardar.',409);
            $enabled=array_key_exists('active',$input)?$input['active']==='1':(bool)$row['active'];if(!$enabled&&$id===$actor)throw new InvalidArgumentException('No puedes desactivar tu propia cuenta.');
            $q=$db->prepare('SELECT id FROM commercial_admin_accounts WHERE email=? AND id<>?');$q->execute([$email,$id]);if($q->fetchColumn())throw new InvalidArgumentException('Ese correo ya pertenece a otro administrador.');
            $db->prepare('UPDATE commercial_admin_accounts SET name=?,email=?,active=?,auth_version=auth_version+1 WHERE id=?')->execute([$name,$email,(int)$enabled,$id]);
        }elseif($action==='toggle_admin'){
            $id=filter_var($input['id']??null,FILTER_VALIDATE_INT);$version=filter_var($input['version']??null,FILTER_VALIDATE_INT);
            if(!$id||$id===$actor)throw new InvalidArgumentException('No puedes desactivar tu propia cuenta.');
            $q=$db->prepare('SELECT active,auth_version FROM commercial_admin_accounts WHERE id=? FOR UPDATE');$q->execute([$id]);$row=$q->fetch();
            if(!$row||(int)$row['auth_version']!==$version)throw new InvalidArgumentException('La cuenta cambió. Recarga antes de continuar.',409);
            if($row['active']&&(int)$db->query('SELECT COUNT(*) FROM commercial_admin_accounts WHERE active=1')->fetchColumn()<=1)throw new InvalidArgumentException('Debe permanecer al menos un administrador activo.');
            $db->prepare('UPDATE commercial_admin_accounts SET active=?,auth_version=auth_version+1 WHERE id=?')->execute([$row['active']?0:1,$id]);
        }else throw new InvalidArgumentException('Acción no válida.');$db->commit();return (int)$id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
