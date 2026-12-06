<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-controller.php';
require_once __DIR__.'/inventory-uom.php';

function renderInventoryUoms(): void
{
    $page=['area'=>'uoms','available'=>true,'errors'=>[],'csrf'=>$_SESSION['auth_csrf']??'','flash'=>$_SESSION['inventory_flash']??null,'record'=>null,'draft'=>null];
    unset($_SESSION['inventory_flash']);
    try{
        $db=createDatabaseConnection();
        $page['uoms']=loadInventoryUoms($db);
        $page['uomId']=inventoryId($_GET['id']??null);
        if(isset($_GET['id'])&&!$page['uomId'])throw new InvalidArgumentException('La unidad no existe.',404);
        foreach($page['uoms'] as $uom)if((int)$uom['id']===$page['uomId'])$page['record']=$uom;
        if($page['uomId']&&!$page['record'])throw new InvalidArgumentException('La unidad no existe.',404);
        if($_SERVER['REQUEST_METHOD']==='POST'){
            if(!authCheckCsrf($_POST['csrf']??null))throw new InvalidArgumentException('La sesión del formulario no es válida. Recarga la página.',403);
            if(($_POST['action']??'')!=='save_uom')throw new InvalidArgumentException('Acción no válida.');
            if(!permissionHas('inventario.configuration','configure'))throw new InvalidArgumentException('Tu grupo no permite modificar unidades de medida.',403);
            try{
                $saved=saveInventoryUom($db,$page['uomId'],inventoryId($_POST['version']??null),$_POST);
                $_SESSION['inventory_flash']='Unidad de medida guardada.';header('Location: unidades.php?id='.$saved,true,303);exit;
            }catch(InvalidArgumentException $e){
                http_response_code(422);$page['errors'][]=$e->getMessage();
                $page['draft']=[];foreach(['name','category','factor'] as $field)$page['draft'][$field]=is_string($_POST[$field]??null)?$_POST[$field]:'';
                $page['draft']['active']=($_POST['active']??'0')==='1'?1:0;
            }
        }
    }catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[403,404],true)?$e->getCode():422);$page['errors'][]=$e->getMessage();$page['available']=false;}
    catch(PDOException $e){error_log('Unidades de medida: '.$e->getMessage());http_response_code(503);$page['available']=false;$page['errors'][]='No se pudieron cargar las unidades de medida. Verifica la instalación de Inventario.';}
    renderModulePage('inventario',false,$page);
}
