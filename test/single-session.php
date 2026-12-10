<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';

function singleCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}

$s=startAuthTestServer();$cookies=[];
$jar=static function()use(&$cookies):string{return $cookies[]=tempnam(sys_get_temp_dir(),'single-session-');};
$login=static function(string $cookie,string $user,string $password)use($s): array {
    [, $html]=authTestRequest($s,'/login.php',$cookie);
    return authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$user,'password'=>$password]);
};
$inside=static function(string $cookie)use($s): bool {[$code]=authTestRequest($s,"/perfil.php",$cookie);return $code===200;};
$logout=static function(string $cookie)use($s): void {
    [, $html]=authTestRequest($s,'/index.php',$cookie);
    singleCheck((bool)preg_match('~logout\.php".{0,300}?name="csrf" value="([a-f0-9]+)"~s',$html,$m),'No aparece Cerrar sesión.');
    singleCheck(authTestRequest($s,'/logout.php',$cookie,['csrf'=>$m[1]])[0]===303,'No se cerró la sesión.');
};
try {
    $db=$s['db'];
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261210170050_sesion_unica_por_usuario.php';$migration($db);$migration($db);
    $db->exec('SET @nexo_test_single_session=1');
    $setup=prepareFirstAdministrator($db);$password=bin2hex(random_bytes(12));$admin='admin'.bin2hex(random_bytes(4));
    $adminId=createFirstAdministrator($db,['name'=>'Administración','login'=>$admin,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $user=static function(string $name,int $single)use($db,$adminId,$password): array {
        $login=$name.bin2hex(random_bytes(4));
        $id=saveAuthUser($db,['name'=>$name,'login'=>$login,'email'=>'','active'=>'1','single_session'=>(string)$single,'groups'=>[],'password'=>$password,'password_confirmation'=>$password],null,null,$adminId,bin2hex(random_bytes(32)));
        return [$id,$login];
    };
    $busy='ya tiene una sesión abierta en otro dispositivo';

    echo "RUN un segundo dispositivo queda bloqueado\n";
    $a=$jar();$b=$jar();
    singleCheck($login($a,$admin,$password)[0]===303,'El primer inicio de sesión falló.');
    [$code,$html]=$login($b,$admin,$password);
    singleCheck($code===409&&str_contains($html,$busy),'Se permitió una segunda sesión del mismo usuario.');
    singleCheck($inside($a)&&!$inside($b),'La primera sesión debía seguir activa y la segunda no.');
    $q=$db->prepare('SELECT session_ip,session_agent,session_seen FROM auth_users WHERE id=?');$q->execute([$adminId]);$row=$q->fetch();
    singleCheck($row['session_ip']==='127.0.0.1'&&$row['session_seen']!==null,'No se registró el dispositivo de la sesión.');

    echo "RUN cerrar sesión libera al usuario\n";
    $logout($a);
    singleCheck($login($b,$admin,$password)[0]===303&&$inside($b),'Después de cerrar sesión no se pudo entrar desde otro dispositivo.');

    echo "RUN el aviso de la página abierta reserva la sesión; sin avisos se libera a los 5 minutos\n";
    singleCheck($login($a,$admin,$password)[0]===409,'Se permitió entrar con la sesión ocupada.');
    $db->prepare('UPDATE auth_users SET session_seen=session_seen-280 WHERE id=?')->execute([$adminId]);
    [$code,$body]=authTestRequest($s,'/sesion-activa.php',$b,[]);
    singleCheck($code===200&&str_contains($body,'"active":true'),'El aviso de página abierta no respondió.');
    $q=$db->prepare('SELECT UNIX_TIMESTAMP()-session_seen FROM auth_users WHERE id=?');$q->execute([$adminId]);
    singleCheck((int)$q->fetchColumn()<10,'El aviso no renovó la reserva de la sesión.');
    singleCheck(authTestRequest($s,'/sesion-activa.php',$a,[])[0]===401,'El aviso respondió para un navegador sin sesión.');
    singleCheck($login($a,$admin,$password)[0]===409,'Se liberó una sesión con la página abierta.');
    $db->prepare('UPDATE auth_users SET session_seen=session_seen-301 WHERE id=?')->execute([$adminId]);
    singleCheck($login($a,$admin,$password)[0]===303&&$inside($a),'La sesión inactiva no se liberó.');
    singleCheck(!$inside($b),'La sesión desplazada siguió activa.');
    [, $html]=authTestRequest($s,'/login.php',$b);
    singleCheck(str_contains($html,'se abrió en otro dispositivo'),'No se explicó por qué se cerró la sesión.');

    echo "RUN cambiar la contraseña en el mismo navegador conserva la sesión\n";
    [$staffId,$staff]=$user('empleado',1);$c=$jar();$d=$jar();
    [$code,, $location]=$login($c,$staff,$password);singleCheck($code===303&&str_contains((string)$location,'cambiar-contrasena.php'),'No pidió cambiar la contraseña temporal.');
    [, $html]=authTestRequest($s,'/cambiar-contrasena.php',$c);$newPassword=bin2hex(random_bytes(12));
    singleCheck(authTestRequest($s,'/cambiar-contrasena.php',$c,['csrf'=>authTestToken($html),'current_password'=>$password,'password'=>$newPassword,'password_confirmation'=>$newPassword])[0]===303,'No se cambió la contraseña.');
    singleCheck($inside($c),'Cambiar la contraseña cerró la sesión propia.');
    singleCheck($login($d,$staff,$newPassword)[0]===409,'Tras cambiar la contraseña se permitió otra sesión.');

    echo "RUN un administrador cierra la sesión activa de otro usuario\n";
    $path='/modules/ajustes/usuarios.php?id='.$staffId;[, $html]=authTestRequest($s,$path,$a);
    singleCheck(str_contains($html,'Sesión abierta')&&str_contains($html,'Cerrar sesión activa'),'La ficha no muestra la sesión abierta.');
    singleCheck((bool)preg_match('~id="user-end-session".{0,300}?name="csrf" value="([a-f0-9]+)"~s',$html,$m),'Falta el formulario para cerrar la sesión.');
    singleCheck(authTestRequest($s,$path,$a,['csrf'=>$m[1],'action'=>'end_session'])[0]===303,'No se cerró la sesión del usuario.');
    singleCheck(authTestRequest($s,'/sesion-activa.php',$c,[])[0]===401,'El aviso siguió activo tras cerrar la sesión.');
    singleCheck(!$inside($c),'La sesión cerrada por el administrador siguió activa.');
    singleCheck($login($d,$staff,$newPassword)[0]===303&&$inside($d),'El usuario no pudo entrar tras cerrarse su sesión.');
    [, $html]=authTestRequest($s,'/modules/ajustes/usuarios.php?id='.$adminId,$a);
    singleCheck(str_contains($html,'Es tu sesión actual')&&!str_contains($html,'Cerrar sesión activa'),'Se ofreció cerrar la propia sesión desde la ficha.');

    echo "RUN un usuario sin sesión única entra desde varios dispositivos\n";
    [$multiId,$multi]=$user('vendedor',0);$e=$jar();$f=$jar();
    singleCheck($login($e,$multi,$password)[0]===303&&$login($f,$multi,$password)[0]===303,'Un usuario sin sesión única fue bloqueado.');
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$multiId]);
    singleCheck($inside($e)&&$inside($f),'Las dos sesiones debían seguir activas.');

    echo "RUN la ficha guarda la opción y el valor por defecto\n";
    $q=$db->prepare('SELECT single_session FROM auth_users WHERE id=?');
    $q->execute([$staffId]);singleCheck((int)$q->fetchColumn()===1,'El usuario nuevo debía tener sesión única.');
    $record=loadAuthUser($db,$multiId);singleCheck(!array_key_exists('session_token_hash',$record),'La huella de la sesión no debe salir del repositorio.');
    saveAuthUser($db,['name'=>$record['name'],'login'=>$record['login'],'email'=>'','active'=>'1','groups'=>[]],$multiId,(int)$record['version'],$adminId);
    $q->execute([$multiId]);singleCheck((int)$q->fetchColumn()===0,'Guardar sin el campo cambió la opción del usuario.');
    echo "OK sesión única por usuario\n";
} finally {
    foreach($cookies as $cookie)if(is_file($cookie))unlink($cookie);
    stopAuthTestServer($s);
}
