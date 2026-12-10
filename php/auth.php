<?php
declare(strict_types=1);
require_once __DIR__.'/connection.php';
require_once __DIR__.'/auth-repository.php';

function authBasePath(): string
{
    $configured = getenv('NEXO_BASE_PATH');
    if ($configured === false) return '/project';
    $path = rtrim(trim($configured), '/');
    if ($path === '') return '';
    if (!preg_match('~^/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+$~D', $path)) {
        throw new RuntimeException('NEXO_BASE_PATH debe ser / o una ruta como /project.');
    }
    return $path;
}
function authEscape(mixed $value): string {return htmlspecialchars((string)($value??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}

function authStartSession(): void
{
    if(session_status()===PHP_SESSION_ACTIVE)return;
    ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');
    session_name('NEXOSESSID');
    session_set_cookie_params(['lifetime'=>0,'path'=>authBasePath().'/','secure'=>isset($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off',
        'httponly'=>true,'samesite'=>'Lax']);
    if(!@session_start())throw new RuntimeException('No se pudo iniciar la sesión.');
    $_SESSION['auth_csrf']??=bin2hex(random_bytes(32));
}

function authCheckCsrf(mixed $token): bool
{
    authStartSession();return is_string($token)&&hash_equals($_SESSION['auth_csrf'],$token);
}

function authPrivacyHeaders(): void
{
    header('Cache-Control: no-store');header('Pragma: no-cache');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: SAMEORIGIN');
}

const AUTH_IDLE_SECONDS=1800;
const AUTH_MAX_SECONDS=28800;
/** A single session stays reserved this long after its last request or open-page heartbeat. */
const AUTH_SESSION_HOLD_SECONDS=300;

/** Active-session columns of a user, or null while the single-session migration is pending. */
function authSessionRow(PDO $db,int $id,bool $lock=false): ?array
{
    try {
        $q=$db->prepare('SELECT auth_version,single_session,session_token_hash,session_auth_version,session_started,session_seen,session_ip,session_agent FROM auth_users WHERE id=?'.($lock?' FOR UPDATE':''));
        $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);return $row?:null;
    }catch(PDOException $e){if((int)($e->errorInfo[1]??0)===1054)return null;throw $e;}
}

/** True while another device holds the only session this user may have. */
function authSessionOccupied(array $row,int $now): bool
{
    return !empty($row['single_session'])&&$row['session_token_hash']!==null&&$row['session_auth_version']!==null
        &&(int)$row['session_auth_version']===(int)$row['auth_version']
        &&$now-(int)$row['session_seen']<=AUTH_SESSION_HOLD_SECONDS&&$now-(int)$row['session_started']<=AUTH_MAX_SECONDS;
}

function authDeviceLabel(?string $agent): string
{
    $agent=(string)$agent;
    $browser=match(true){str_contains($agent,'Edg/')=>'Edge',str_contains($agent,'OPR/')=>'Opera',str_contains($agent,'Firefox/')=>'Firefox',
        str_contains($agent,'Chrome/')=>'Chrome',str_contains($agent,'Safari/')=>'Safari',default=>'un navegador'};
    $system=match(true){str_contains($agent,'Android')=>'Android',str_contains($agent,'iPhone')||str_contains($agent,'iPad')=>'iOS',
        str_contains($agent,'Windows')=>'Windows',str_contains($agent,'Mac OS')=>'macOS',str_contains($agent,'Linux')=>'Linux',default=>''};
    return $browser.($system!==''?' en '.$system:'');
}

function authSessionBusyMessage(array $row,int $now): string
{
    $idle=max(0,intdiv($now-(int)$row['session_seen'],60));
    $free=max(1,(int)ceil((min((int)$row['session_seen']+AUTH_SESSION_HOLD_SECONDS,(int)$row['session_started']+AUTH_MAX_SECONDS)-$now)/60));
    return 'Este usuario ya tiene una sesión abierta en otro dispositivo ('.authDeviceLabel($row['session_agent']).', última actividad hace '
        .($idle<1?'menos de un minuto':$idle.' min').'). Ciérrala con «Cerrar sesión» en ese dispositivo o pide a un administrador que la cierre. '
        .'Si ese navegador ya está cerrado, la sesión se liberará sola en '.$free.' min.';
}

/** Reserve the user's session for this browser, unless another device is using it. */
function authClaimSession(PDO $db,int $id,string $token,?string $currentHash,int $now): void
{
    $own=!$db->inTransaction();if($own)$db->beginTransaction();
    try {
        $row=authSessionRow($db,$id,true);
        if($row!==null) {
            if(authSessionOccupied($row,$now)&&($currentHash===null||!hash_equals((string)$row['session_token_hash'],$currentHash)))
                throw new InvalidArgumentException(authSessionBusyMessage($row,$now),409);
            $agent=is_string($_SERVER['HTTP_USER_AGENT']??null)?mb_substr($_SERVER['HTTP_USER_AGENT'],0,255,'UTF-8'):null;
            $db->prepare('UPDATE auth_users SET session_token_hash=?,session_auth_version=?,session_started=?,session_seen=?,session_ip=?,session_agent=? WHERE id=?')
                ->execute([hash('sha256',$token),(int)$row['auth_version'],$now,$now,substr((string)($_SERVER['REMOTE_ADDR']??''),0,45)?:null,$agent,$id]);
        }
        if($own)$db->commit();
    }catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
}

/** Free the session an administrator or the user closed, so the user can sign in elsewhere. */
function authReleaseSession(PDO $db,int $id,?string $tokenHash=null): void
{
    try {
        $sql='UPDATE auth_users SET session_token_hash=NULL,session_auth_version=NULL,session_started=NULL,session_seen=NULL,session_ip=NULL,session_agent=NULL WHERE id=?';
        $db->prepare($sql.($tokenHash!==null?' AND session_token_hash=?':''))->execute($tokenHash!==null?[$id,$tokenHash]:[$id]);
    }catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1054)throw $e;}
}

/** False when this browser no longer owns the user's only session. Refreshes the last activity. */
function authSessionStillOwned(PDO $db,int $id,int $now): bool
{
    $row=authSessionRow($db,$id);if($row===null)return true;
    $hash=is_string($_SESSION['auth_session_token']??null)?hash('sha256',$_SESSION['auth_session_token']):'';
    $match=$row['session_token_hash']!==null&&$hash!==''&&hash_equals((string)$row['session_token_hash'],$hash);
    if(!empty($row['single_session'])&&!$match)return false;
    if($match&&$now-(int)$row['session_seen']>=30)$db->prepare('UPDATE auth_users SET session_seen=? WHERE id=? AND session_token_hash=?')->execute([$now,$id,$hash]);
    return true;
}

/**
 * Heartbeat from an open page: keeps the single session reserved without counting as user
 * activity, so the 30-minute inactivity logout still applies. Returns false once the session ended.
 */
function authTouchSession(): bool
{
    authStartSession();
    $id=accessId($_SESSION['auth_user_id']??null);if(!$id)return false;
    if(time()-(int)($_SESSION['auth_seen']??0)>AUTH_IDLE_SECONDS||time()-(int)($_SESSION['auth_started']??0)>AUTH_MAX_SECONDS) {
        authForgetSession('Tu sesión se cerró por inactividad. Vuelve a iniciar sesión.');return false;
    }
    $db=createDatabaseConnection();
    $q=$db->prepare('SELECT active,auth_version FROM auth_users WHERE id=?');$q->execute([$id]);$user=$q->fetch();
    if(!$user||!$user['active']||(int)$user['auth_version']!==(int)($_SESSION['auth_version']??0)||!authSessionStillOwned($db,$id,time()))return false;
    return true;
}

function authForgetSession(?string $notice=null): void
{
    authStartSession();
    $id=accessId($_SESSION['auth_user_id']??null);$token=$_SESSION['auth_session_token']??null;
    if($id&&is_string($token)) {
        try{authReleaseSession(createDatabaseConnection(),$id,hash('sha256',$token));}
        catch(Throwable $e){error_log('Liberar sesión: '.$e->getMessage());}
    }
    $_SESSION=[];session_regenerate_id(true);$_SESSION['auth_csrf']=bin2hex(random_bytes(32));
    if($notice!==null)$_SESSION['auth_notice']=$notice;
    unset($GLOBALS['auth_request_user']);
}

function authEstablishSession(PDO $db,int $id,?int $expectedVersion=null): array
{
    $user=loadAuthUser($db,$id);
    if(!$user||!$user['active']||($expectedVersion!==null&&(int)$user['auth_version']!==$expectedVersion))throw new InvalidArgumentException('La cuenta cambió. Vuelve a iniciar sesión.',403);
    platformAssertLogin($db,$user);
    authStartSession();$now=time();$token=bin2hex(random_bytes(32));
    // The same browser may renew its own session (password change); another device may not.
    $current=(int)($_SESSION['auth_user_id']??0)===$id&&is_string($_SESSION['auth_session_token']??null)?hash('sha256',$_SESSION['auth_session_token']):null;
    authClaimSession($db,$id,$token,$current,$now);
    $_SESSION=[];session_regenerate_id(true);
    $_SESSION['auth_session_token']=$token;$_SESSION['auth_user_id']=$id;$_SESSION['auth_version']=(int)$user['auth_version'];
    $_SESSION['auth_started']=time();$_SESSION['auth_seen']=time();$_SESSION['auth_csrf']=bin2hex(random_bytes(32));
    $GLOBALS['auth_request_user']=$user;return $user;
}

function authCurrentUser(): ?array
{
    authStartSession();
    if(array_key_exists('auth_request_user',$GLOBALS))return $GLOBALS['auth_request_user'];
    $id=accessId($_SESSION['auth_user_id']??null);
    if(!$id)return $GLOBALS['auth_request_user']=null;
    if(time()-(int)($_SESSION['auth_seen']??0)>AUTH_IDLE_SECONDS||time()-(int)($_SESSION['auth_started']??0)>AUTH_MAX_SECONDS) {authForgetSession('Tu sesión se cerró por inactividad. Vuelve a iniciar sesión.');return $GLOBALS['auth_request_user']=null;}
    $db=createDatabaseConnection();$user=loadAuthUser($db,$id);
    if(!$user||!$user['active']||(int)$user['auth_version']!==(int)($_SESSION['auth_version']??0)) {authForgetSession();return $GLOBALS['auth_request_user']=null;}
    if(!authSessionStillOwned($db,$id,time())) {authForgetSession('Tu sesión se cerró porque un administrador la finalizó o se abrió en otro dispositivo.');return $GLOBALS['auth_request_user']=null;}
    $_SESSION['auth_seen']=time();return $GLOBALS['auth_request_user']=$user;
}

function authSafeNext(mixed $next): string
{
    $fallback=authBasePath().'/index.php';
    if(!is_string($next)||strlen($next)>2000||!str_starts_with($next,authBasePath().'/')
        ||preg_match('/[\x00-\x20\\\\]/',rawurldecode($next))||parse_url($next,PHP_URL_HOST)!==null||parse_url($next,PHP_URL_SCHEME)!==null)return $fallback;
    $path=parse_url($next,PHP_URL_PATH);
    if(in_array($path,array_map(static fn($p)=>authBasePath().'/'.$p,['login.php','activar.php','logout.php','cambiar-contrasena.php']),true))return $fallback;
    return $next;
}

function authStop(int $status,string $message,bool $json=false,?string $redirect=null,?string $title=null,?string $action=null): never
{
    authPrivacyHeaders();http_response_code($status);
    if($json){header('Content-Type: application/json; charset=utf-8');echo json_encode(['error'=>$message,'redirect'=>$redirect],JSON_UNESCAPED_UNICODE);}
    else {
        header('Content-Type: text/html; charset=utf-8');
        $title??='Acceso al sistema';$icon=__DIR__.'/../img/konta-mark.svg';
        echo '<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.authEscape($title).' | Konta</title><link rel="icon" type="image/svg+xml" href="'.authEscape(authBasePath().'/img/konta-mark.svg?v='.(string)@filemtime($icon)).'"><link rel="stylesheet" href="'.authBasePath().'/css/app.css"><link rel="stylesheet" href="'.authBasePath().'/css/vent-as-theme.css?v='.(string)filemtime(__DIR__.'/../css/vent-as-theme.css').'"><main class="auth-page"><section class="contact-sheet auth-card"><h1>'.authEscape($title).'</h1><p>'.authEscape($message).'</p><a class="contact-button" href="'.authEscape($redirect??authBasePath().'/index.php').'">'.authEscape($action??'Continuar').'</a></section></main></html>';
    }
    exit;
}

function authRequireLogin(bool $json=false,bool $allowPasswordChange=false): array
{
    authPrivacyHeaders();
    try {$user=authCurrentUser();}
    catch(Throwable $exception){error_log('Sesión: '.$exception->getMessage());authStop(503,'No se pudo comprobar la sesión. Verifica la instalación de Ajustes.',$json);}
    if(!$user) {
        $url=authBasePath().'/login.php?'.http_build_query(['next'=>authSafeNext($_SERVER['REQUEST_URI']??null)]);
        if($json)authStop(401,'Inicia sesión para continuar.',$json,$url);
        header('Location: '.$url,true,303);exit;
    }
    if($user['must_change_password']&&!$allowPasswordChange) {
        $url=authBasePath().'/cambiar-contrasena.php';
        if($json)authStop(403,'Debes cambiar tu contraseña temporal antes de continuar.',$json,$url);
        header('Location: '.$url,true,303);exit;
    }
    require_once __DIR__.'/company.php';
    try {platformAssertLogin(createDatabaseConnection(true),$user);}
    catch(InvalidArgumentException $e){authForgetSession();authStop(403,$e->getMessage(),$json,authBasePath().'/login.php');}
    $user=companyInitialize($user,$json);
    if(empty($user['platform_owner'])&&platformInstalled($db=createDatabaseConnection(true))) {
        $license=platformLicense($db,(int)$user['organization_id']);$GLOBALS['platform_license']=$license;
        if(preg_match('~/modules/([^/]+)/~',$_SERVER['SCRIPT_NAME']??'',$m)&&!platformModuleAllowed($license,$m[1]))authStop(403,'Este módulo no está incluido en la licencia de tu organización.',$json);
    }
    return $user;
}
