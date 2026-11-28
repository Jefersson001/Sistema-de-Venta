<?php
declare(strict_types=1);
require_once __DIR__.'/auth.php';
require_once __DIR__.'/settings-controller.php';

function renderPlatformLicenses(): void
{
    $GLOBALS['permission_runtime']=true;$user=authRequireLogin();$GLOBALS['permission_user']=$user;permissionRequire('ajustes.company');
    $db=createDatabaseConnection(true);$owner=!empty($user['platform_owner']);
    if(!in_array($_SERVER['REQUEST_METHOD'],['GET','POST'],true))authStop(405,'Método no admitido.');
    $id=accessId($_GET['id']??null);$new=isset($_GET['new']);
    if(!$owner){if($new||($id&&$id!==(int)$user['organization_id']))authStop(403,'Solo puedes consultar tu licencia.');$id=(int)$user['organization_id'];}
    $page=['area'=>'licenses','available'=>true,'databaseStatus'=>getDatabaseStatus(),'csrf'=>$_SESSION['auth_csrf'],'errors'=>[],
        'flash'=>$_SESSION['settings_flash']??null,'record'=>[],'owner'=>$owner,'view'=>$id||$new?'form':'list'];unset($_SESSION['settings_flash']);
    if(isset($_GET['id'])&&!$id)authStop(404,'Organización no válida.');
    $defaults=['name'=>'','license_type'=>'demo','state'=>'pending','duration_days'=>15,'starts_on'=>'','ends_on'=>'','company_limit'=>1,'user_limit'=>3,'modules_json'=>json_encode(array_keys(accessModules())),'version'=>0];
    try {
        if($id){$q=$db->prepare('SELECT id FROM platform_organizations WHERE id=?');$q->execute([$id]);if(!$q->fetchColumn())authStop(404,'La organización no existe.');}
        $page['record']=$id?platformLicense($db,$id):$defaults;
        if($_SERVER['REQUEST_METHOD']==='POST') {
            if(!$owner)authStop(403,'Solo el dueño de la plataforma puede modificar la licencia.');
            if(!authCheckCsrf($_POST['csrf']??null))authStop(403,'La sesión del formulario no es válida.');
            if(!$id&&!$new)throw new InvalidArgumentException('Selecciona una organización.');
            $id=platformSaveLicense($db,$_POST,(int)$user['id'],$id);$_SESSION['settings_flash']='Organización y licencia guardadas.';
            header('Location: licencias.php?id='.$id,true,303);return;
        }
    }catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[403,409],true)?$e->getCode():200);$page['errors'][]=$e->getMessage();if($_SERVER['REQUEST_METHOD']==='POST'){$page['record']=array_intersect_key($_POST,$defaults)+$page['record'];$page['record']['modules_json']=json_encode(is_array($_POST['modules']??null)?$_POST['modules']:[]);}}
    if($id){$page['usage']=platformUsage($db,$id);$q=$db->prepare('SELECT h.*,u.name AS actor_name FROM platform_license_history h LEFT JOIN auth_users u ON u.id=h.actor_id WHERE h.organization_id=? ORDER BY h.id DESC LIMIT 30');$q->execute([$id]);$page['history']=$q->fetchAll();}
    $page['rows']=$owner?$db->query('SELECT o.name,l.* FROM platform_organizations o JOIN platform_licenses l ON l.organization_id=o.id ORDER BY o.name,o.id')->fetchAll():[];
    renderModulePage('ajustes',false,$page);
}
