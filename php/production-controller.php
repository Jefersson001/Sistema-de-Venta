<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-controller.php';
require_once __DIR__.'/production-repository.php';

function productionPageBase(string $area): array
{
    $config=require __DIR__.'/config/database.php';
    $page=['area'=>$area,'available'=>false,'errors'=>[],'record'=>[],'csrf'=>$_SESSION['auth_csrf']??'',
        'flash'=>$_SESSION['production_flash']??null,'view'=>(isset($_GET['id'])||isset($_GET['new']))?'form':'list',
        'databaseStatus'=>['connected'=>false,'database'=>$config['database'],'error'=>null]];
    unset($_SESSION['production_flash']);
    return $page;
}

function productionCsrfValid(array $page): bool
{
    return is_string($_POST['csrf']??null)&&hash_equals((string)$page['csrf'],$_POST['csrf']);
}

function productionListPage(PDO $db,array &$page,string $countSql,string $listSql,array $params): array
{
    $q=$db->prepare($countSql);$q->execute($params);$page['total']=(int)$q->fetchColumn();
    $page['pages']=max(1,(int)ceil($page['total']/20));$page['currentPage']=min(inventoryId($_GET['page']??null)??1,$page['pages']);
    $q=$db->prepare($listSql.' LIMIT 20 OFFSET '.(($page['currentPage']-1)*20));$q->execute($params);return $q->fetchAll();
}

function renderProductionOrders(): void
{
    $page=productionPageBase('orders');
    try{
        $db=createDatabaseConnection();$page['databaseStatus']['connected']=true;$page['available']=true;
        $page['storage']=loadStorageRelations($db);$page['locations']=inventoryAdjustmentLocations($page['storage']);
        $id=inventoryId($_GET['id']??null);$existing=null;
        if(isset($_GET['id'])){
            $existing=$id?loadProductionOrder($db,$id):null;
            if(!$existing){http_response_code(404);$page['available']=false;$page['errors'][]='La orden de producción solicitada no existe.';}
        }
        $defaultLocation=$page['locations'][0]['id']??null;
        $page['record']=$existing??['name'=>'Nueva','version'=>0,'status'=>'draft','lines'=>[],'notes'=>'','bom_id'=>inventoryId($_GET['bom_id']??null),
            'product_id'=>null,'quantity'=>'1.00','scheduled_date'=>commerceToday(),'component_location_id'=>$defaultLocation,'finished_location_id'=>$defaultLocation,
            'lot_name'=>null,'expiration_date'=>null,'operations'=>[],'missing'=>0,'estimated_cost'=>'0.00','tracking_mode'=>'none'];
        if($page['view']==='form'&&$page['available']){
            $include=array_merge([(int)($page['record']['product_id']??0)],array_map('intval',array_column($page['record']['lines'],'product_id')));
            $page['products']=productionProducts($db,$include);
            $page['boms']=productionActiveBoms($db,$page['record']['bom_id']?(int)$page['record']['bom_id']:null);
            if(!$existing&&$page['record']['bom_id']&&($bom=storageRecord($page['boms'],(int)$page['record']['bom_id']))){
                $page['record']['product_id']=(int)$bom['product_id'];$page['record']['quantity']=$bom['quantity'];
            }
        }
        if($_SERVER['REQUEST_METHOD']==='POST'&&$page['available']){
            $action=$_POST['action']??'';$version=inventoryId($_POST['version']??null);
            if(!productionCsrfValid($page)){http_response_code(403);$page['errors'][]='La sesión del formulario no es válida. Recarga la página.';}
            elseif($page['view']!=='form'||!in_array($action,['save_production','load_bom_lines','confirm_production','reset_production','finish_production','cancel_production'],true)){http_response_code(400);$page['errors'][]='La acción solicitada no es válida.';}
            elseif(in_array($action,['confirm_production','reset_production','finish_production','cancel_production'],true)){
                if(!$id)$page['errors'][]='Guarda la orden antes de continuar.';
                else try{
                    if($action==='confirm_production'){confirmProductionOrder($db,$id,$version);$_SESSION['production_flash']='Orden confirmada. Cuando termines de fabricar, pulsa «Terminar producción».';}
                    elseif($action==='reset_production'){resetProductionOrder($db,$id,$version);$_SESSION['production_flash']='La orden volvió a borrador. Corrígela y confírmala de nuevo.';}
                    elseif($action==='finish_production'){$result=finishProductionOrder($db,$id,$version);$_SESSION['production_flash']='Producción terminada. Se consumieron los componentes y el producto terminado entró al inventario con un costo unitario de '.$result['unit_cost'].'.';}
                    else{cancelProductionOrder($db,$id,$version);$_SESSION['production_flash']='Orden cancelada. Las existencias no cambiaron.';}
                    header('Location: index.php?id='.$id,true,303);exit;
                }catch(InvalidArgumentException $e){$page['errors'][]=$e->getMessage();$page['record']=loadProductionOrder($db,$id)??$page['record'];}
            }else{
                [$data,$page['errors']]=validateProductionOrder($_POST,$page['products'],$page['locations'],$page['boms']);
                [$lines,$lineErrors]=validateProductionLines($_POST['lines']??[],$page['products'],'orden');
                $page['errors']=array_merge($page['errors'],$lineErrors);
                if(!$page['errors']){
                    // Changing the list or the quantity recalculates the components from the list.
                    $fromBom=$action==='load_bom_lines'||($data['bom_id']&&($existing
                        ?((int)$existing['bom_id']!==$data['bom_id']||bccomp((string)$existing['quantity'],(string)$data['quantity'],2)!==0)
                        :!$lines));
                    try{
                        $saved=saveProductionOrder($db,$data,$id,$version,$lines,$fromBom);
                        $_SESSION['production_flash']=$fromBom?'Orden guardada. Los componentes se calcularon desde la lista de materiales.':'Orden guardada. Aún no modifica existencias.';
                        header('Location: index.php?id='.$saved,true,303);exit;
                    }catch(InvalidArgumentException $e){$page['errors'][]=$e->getMessage();}
                }
                $page['record']=$data+['lines'=>array_map(static function(array $line) use($page){
                    $product=storageRecord($page['products'],$line['product_id']);
                    return ['product_id'=>$line['product_id'],'quantity'=>$line['quantity']??$line['quantity_input'],'product_name'=>$product['name']??'',
                        'uom_name'=>$product['uom_name']??'','consumable'=>$product['consumable']??0,'cost_price'=>$product['cost_price']??'0.00','available'=>null];
                },$lines)]+$page['record'];
                $product=storageRecord($page['products'],$data['product_id']);$page['record']['tracking_mode']=$product['tracking_mode']??'none';
            }
        }
        if($page['view']==='list'&&$page['available']){
            $page['search']=is_string($_GET['q']??null)?mb_substr(trim($_GET['q']),0,160):'';
            $page['status']=is_string($_GET['status']??null)&&isset(productionOrderStatuses()[$_GET['status']])?$_GET['status']:'';
            $where=' WHERE 1=1';$params=[];
            if($page['search']!==''){$where.=' AND (o.name LIKE ? OR p.name LIKE ?)';$params[]='%'.$page['search'].'%';$params[]='%'.$page['search'].'%';}
            if($page['status']!==''){$where.=' AND o.status=?';$params[]=$page['status'];}
            $from=" FROM production_orders o JOIN inventory_products p ON p.id=o.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id".$where;
            $page['orders']=productionListPage($db,$page,'SELECT COUNT(*)'.$from,"SELECT o.*,p.name AS product_name,COALESCE(u.name,'Unidades') AS uom_name".$from." ORDER BY FIELD(o.status,'confirmed','draft','done','cancel'),o.scheduled_date DESC,o.id DESC",$params);
        }
    }catch(PDOException $e){
        error_log('Órdenes de producción: '.$e->getMessage());http_response_code(503);$page['available']=false;
        $page['errors'][]='No se pudieron cargar las órdenes de producción. Verifica que la migración de Producción esté aplicada.';
    }
    renderModulePage('produccion',false,$page);
}

function renderProductionBoms(): void
{
    $page=productionPageBase('boms');
    try{
        $db=createDatabaseConnection();$page['databaseStatus']['connected']=true;$page['available']=true;
        $id=inventoryId($_GET['id']??null);$existing=null;
        if(isset($_GET['id'])){
            $existing=$id?loadProductionBom($db,$id):null;
            if(!$existing){http_response_code(404);$page['available']=false;$page['errors'][]='La lista de materiales solicitada no existe.';}
        }
        $page['record']=$existing??['version'=>0,'active'=>1,'lines'=>[],'notes'=>'','reference'=>'','product_id'=>inventoryId($_GET['product_id']??null),
            'quantity'=>'1.00','order_count'=>0,'estimated_cost'=>'0.00','estimated_unit_cost'=>'0.00','uom_name'=>''];
        if($page['view']==='form'&&$page['available']){
            $include=array_merge([(int)($page['record']['product_id']??0)],array_map('intval',array_column($page['record']['lines'],'product_id')));
            $page['products']=productionProducts($db,$include);
        }
        if($_SERVER['REQUEST_METHOD']==='POST'&&$page['available']){
            $action=$_POST['action']??'';$version=inventoryId($_POST['version']??null);
            if(!productionCsrfValid($page)){http_response_code(403);$page['errors'][]='La sesión del formulario no es válida. Recarga la página.';}
            elseif($page['view']!=='form'||!in_array($action,['save_bom','toggle_active'],true)){http_response_code(400);$page['errors'][]='La acción solicitada no es válida.';}
            elseif($action==='toggle_active'){
                if(!$id)$page['errors'][]='Guarda la lista antes de archivarla.';
                else try{
                    $active=toggleProductionBom($db,$id,$version);
                    $_SESSION['production_flash']=$active?'Lista de materiales restaurada. Ya puedes usarla en órdenes nuevas.':'Lista de materiales archivada. Las órdenes existentes la conservan.';
                    header('Location: listas.php?id='.$id,true,303);exit;
                }catch(InvalidArgumentException $e){$page['errors'][]=$e->getMessage();}
            }else{
                [$data,$page['errors']]=validateProductionBom($_POST,$page['products']);
                [$lines,$lineErrors]=validateProductionLines($_POST['lines']??[],$page['products'],'lista de materiales');
                $page['errors']=array_merge($page['errors'],$lineErrors);
                if(!$page['errors']){
                    try{
                        $saved=saveProductionBom($db,$data,$id,$version,$lines);
                        $_SESSION['production_flash']='Lista de materiales guardada.';header('Location: listas.php?id='.$saved,true,303);exit;
                    }catch(InvalidArgumentException $e){$page['errors'][]=$e->getMessage();}
                }
                $page['record']=$data+['lines'=>array_map(static function(array $line) use($page){
                    $product=storageRecord($page['products'],$line['product_id']);
                    return ['product_id'=>$line['product_id'],'quantity'=>$line['quantity']??$line['quantity_input'],'product_name'=>$product['name']??'','uom_name'=>$product['uom_name']??'','cost_price'=>$product['cost_price']??'0.00'];
                },$lines)]+$page['record'];
            }
        }
        if($page['view']==='list'&&$page['available']){
            $page['search']=is_string($_GET['q']??null)?mb_substr(trim($_GET['q']),0,160):'';
            $page['archived']=($_GET['archived']??'')==='1';
            $where=' WHERE b.active=?';$params=[$page['archived']?0:1];
            if($page['search']!==''){$where.=' AND (p.name LIKE ? OR b.reference LIKE ?)';$params[]='%'.$page['search'].'%';$params[]='%'.$page['search'].'%';}
            $from=' FROM production_boms b JOIN inventory_products p ON p.id=b.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id'.$where;
            $page['boms']=productionListPage($db,$page,'SELECT COUNT(*)'.$from,"SELECT b.*,p.name AS product_name,COALESCE(u.name,'Unidades') AS uom_name,(SELECT COUNT(*) FROM production_bom_lines l WHERE l.bom_id=b.id) AS line_count".$from.' ORDER BY p.name,b.reference,b.id',$params);
        }
    }catch(PDOException $e){
        error_log('Listas de materiales: '.$e->getMessage());http_response_code(503);$page['available']=false;
        $page['errors'][]='No se pudieron cargar las listas de materiales. Verifica que la migración de Producción esté aplicada.';
    }
    renderModulePage('produccion',false,$page);
}
