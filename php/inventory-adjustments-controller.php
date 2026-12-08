<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-controller.php';
require_once __DIR__.'/inventory-adjustments.php';

function renderInventoryAdjustments(): void
{
    $config=require __DIR__.'/config/database.php';
    $page=['area'=>'adjustments','available'=>false,'errors'=>[],'record'=>[],'csrf'=>$_SESSION['auth_csrf']??'',
        'flash'=>$_SESSION['inventory_flash']??null,'view'=>(isset($_GET['id'])||isset($_GET['new']))?'form':'list',
        'databaseStatus'=>['connected'=>false,'database'=>$config['database'],'error'=>null]];
    unset($_SESSION['inventory_flash']);
    try{
        $db=createDatabaseConnection();$page['databaseStatus']['connected']=true;$page['available']=true;
        $page['storage']=loadStorageRelations($db);$page['locations']=inventoryAdjustmentLocations($page['storage']);
        $id=inventoryId($_GET['id']??null);$existing=null;
        if(isset($_GET['id'])){
            $existing=$id?loadInventoryAdjustment($db,$id):null;
            if(!$existing){http_response_code(404);$page['available']=false;$page['errors'][]='El ajuste solicitado no existe.';}
        }
        $page['record']=$existing??['name'=>'Nuevo','version'=>0,'status'=>'draft','lines'=>[],'reason'=>'','notes'=>'',
            'location_id'=>inventoryId($_GET['location_id']??null),'adjustment_date'=>commerceToday(),'operations'=>[]];
        if($page['view']==='form'&&$page['available']){
            $productIds=array_map('intval',array_column($page['record']['lines'],'product_id'));
            $page['products']=$db->query("SELECT id,name,tracking_mode,expiration_enabled FROM inventory_products p WHERE product_type='goods' AND consumable=0 AND (".inventoryConcreteCondition('p').($productIds?' OR p.id IN ('.implode(',',$productIds).')':'').') ORDER BY name,id')->fetchAll();
            $page['lots']=$db->query('SELECT id,product_id,name,expiration_date FROM inventory_lots ORDER BY name,id')->fetchAll();
            $page['stock']=permissionHas('inventario.stock')||permissionHas('inventario.adjustments','edit')
                ?$db->query("SELECT s.product_id,s.location_id,s.quantity FROM inventory_stock s JOIN inventory_locations l ON l.id=s.location_id WHERE l.location_type='internal'")->fetchAll():[];
            $page['lotStock']=$page['stock']?$db->query("SELECT s.lot_id,s.location_id,s.quantity FROM inventory_lot_stock s JOIN inventory_locations l ON l.id=s.location_id WHERE l.location_type='internal' AND s.quantity<>0")->fetchAll():[];
        }
        if($_SERVER['REQUEST_METHOD']==='POST'&&$page['available']){
            $action=$_POST['action']??'';$version=inventoryId($_POST['version']??null);
            if(!is_string($_POST['csrf']??null)||!hash_equals((string)$page['csrf'],$_POST['csrf'])){http_response_code(403);$page['errors'][]='La sesión del formulario no es válida. Recarga la página.';}
            elseif($page['view']!=='form'||!in_array($action,['save_adjustment','load_adjustment_stock','apply_adjustment','cancel_adjustment'],true)){http_response_code(400);$page['errors'][]='La acción solicitada no es válida.';}
            elseif(in_array($action,['apply_adjustment','cancel_adjustment'],true)){
                if(!$id)$page['errors'][]='Guarda el ajuste antes de continuar.';
                else try{
                    if($action==='apply_adjustment'){$changed=applyInventoryAdjustment($db,$id,$version);$_SESSION['inventory_flash']=$changed?'Ajuste aplicado. Existencias actualizadas en '.$changed.' '.($changed===1?'línea':'líneas').'.':'Ajuste aplicado. Lo contado coincide con las existencias; no hubo cambios.';}
                    else{cancelInventoryAdjustment($db,$id,$version);$_SESSION['inventory_flash']='Ajuste cancelado. Las existencias no cambiaron.';}
                    header('Location: ajustes.php?id='.$id,true,303);exit;
                }catch(InvalidArgumentException $e){$page['errors'][]=$e->getMessage();}
            }else{
                [$data,$page['errors']]=validateInventoryAdjustment($_POST,$page['locations']);
                [$lines,$lineErrors]=validateInventoryAdjustmentLines($_POST['lines']??[],$page['products']);
                $page['errors']=array_merge($page['errors'],$lineErrors);
                if(!$page['errors']){
                    try{
                        $saved=saveInventoryAdjustment($db,$data,$id,$version,$lines);$flash='Ajuste guardado. Aún no modifica existencias.';
                        if($action==='load_adjustment_stock'){
                            $q=$db->prepare('SELECT version FROM inventory_adjustments WHERE id=?');$q->execute([$saved]);
                            $added=inventoryAdjustmentLoadStock($db,$saved,(int)$q->fetchColumn());
                            $flash=$added?'Se agregaron '.$added.' '.($added===1?'línea':'líneas').' con las existencias de la ubicación. Registra lo contado y aplica el ajuste.':'No hay más existencias en la ubicación para agregar.';
                        }
                        $_SESSION['inventory_flash']=$flash;header('Location: ajustes.php?id='.$saved,true,303);exit;
                    }catch(InvalidArgumentException $e){$page['errors'][]=$e->getMessage();}
                }
                $page['record']=$data+['lines'=>array_map(static function(array $line) use($page){
                    $product=storageRecord($page['products'],$line['product_id']);
                    return $line+['product_name'=>$product['name']??'','tracking_mode'=>$product['tracking_mode']??'none','theoretical_quantity'=>'','difference'=>null,'counted_quantity'=>$line['counted_input']];
                },$lines)]+$page['record'];
            }
        }
        if($page['view']==='list'&&$page['available']){
            $page['search']=is_string($_GET['q']??null)?mb_substr(trim($_GET['q']),0,160):'';
            $page['status']=is_string($_GET['status']??null)&&isset(inventoryAdjustmentStatuses()[$_GET['status']])?$_GET['status']:'';
            $where=' WHERE 1=1';$params=[];
            if($page['search']!==''){$where.=' AND (a.name LIKE ? OR a.reason LIKE ?)';$params[]='%'.$page['search'].'%';$params[]='%'.$page['search'].'%';}
            if($page['status']!==''){$where.=' AND a.status=?';$params[]=$page['status'];}
            $q=$db->prepare('SELECT COUNT(*) FROM inventory_adjustments a'.$where);$q->execute($params);$page['total']=(int)$q->fetchColumn();
            $page['pages']=max(1,(int)ceil($page['total']/20));$page['currentPage']=min(inventoryId($_GET['page']??null)??1,$page['pages']);
            $q=$db->prepare('SELECT a.*,(SELECT COUNT(*) FROM inventory_adjustment_lines l WHERE l.adjustment_id=a.id) AS line_count FROM inventory_adjustments a'.$where.' ORDER BY a.id DESC LIMIT 20 OFFSET '.(($page['currentPage']-1)*20));
            $q->execute($params);$page['adjustments']=$q->fetchAll();
        }
    }catch(PDOException $e){
        error_log('Ajustes de inventario: '.$e->getMessage());http_response_code(503);$page['available']=false;
        $page['errors'][]='No se pudieron cargar los ajustes. Verifica que la migración de Ajustes de inventario esté aplicada.';
    }
    renderModulePage('inventario',false,$page);
}
