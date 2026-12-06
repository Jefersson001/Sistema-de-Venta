<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-controller.php';
require_once __DIR__.'/product-attributes.php';

function renderInventoryVariants(): void
{
    if(isset($_GET['new'])){renderInventoryProducts(true);return;}
    $page=['area'=>'variants','available'=>true,'errors'=>[],'record'=>[],'view'=>'list',
        'csrf'=>$_SESSION['inventory_csrf']??$_SESSION['auth_csrf'],'flash'=>$_SESSION['inventory_flash']??null];
    unset($_SESSION['inventory_flash']);
    try{
        $db=createDatabaseConnection();
        if(isset($_GET['id']))throw new InvalidArgumentException('Edita la variante desde su ficha de producto.',404);
        $page['parents']=$db->query('SELECT id,name,sale_price,currency_code FROM inventory_products WHERE parent_product_id IS NULL AND company_id='.($db instanceof CompanyConnection?$db->activeCompanyId():1).' ORDER BY name,id')->fetchAll();
        $page['parentId']=inventoryId($_GET['parent_id']??null);
        if(isset($_GET['parent_id'])&&$_GET['parent_id']!==''&&!$page['parentId'])throw new InvalidArgumentException('Selecciona un producto principal válido.');
        $page['csrf']=$_SESSION['auth_csrf']??$page['csrf'];
        if(isset($_GET['attributes']))$page['view']='attributes';elseif(isset($_GET['generate']))$page['view']='generate';
        if($page['view']!=='list'){
            $page['attributes']=loadInventoryAttributes($db);
            $page['attributeId']=inventoryId($_GET['attribute']??null);
            $page['attributeRecord']=null;
            foreach($page['attributes'] as $attribute)if((int)$attribute['id']===$page['attributeId'])$page['attributeRecord']=$attribute;
            if($page['attributeId']&&!$page['attributeRecord'])throw new InvalidArgumentException('El atributo no existe.',404);
            if($page['view']==='generate'){
                $page['generateParents']=$db->query('SELECT p.id,p.name,(SELECT COUNT(*) FROM inventory_products v WHERE v.parent_product_id=p.id) AS variants FROM inventory_products p WHERE p.parent_product_id IS NULL AND p.company_id='.($db instanceof CompanyConnection?$db->activeCompanyId():1).' ORDER BY p.name,p.id')->fetchAll();
                $page['selectedValues']=array_map('intval',is_array($_POST['values']??null)?$_POST['values']:[]);
            }
        }
        if($_SERVER['REQUEST_METHOD']==='POST'){
            $action=$_POST['action']??'';
            if(!authCheckCsrf($_POST['csrf']??null))throw new InvalidArgumentException('La sesión del formulario no es válida. Recarga la página.',403);
            try{
                if($action==='save_attribute'&&$page['view']==='attributes'){
                    if(!permissionHas('inventario.products',$page['attributeId']?'edit':'create'))throw new InvalidArgumentException('Tu grupo no permite modificar atributos.',403);
                    $saved=saveInventoryAttribute($db,$page['attributeId'],inventoryId($_POST['version']??null),$_POST);
                    $_SESSION['inventory_flash']='Atributo guardado.';header('Location: variantes.php?attributes=1&attribute='.$saved,true,303);exit;
                }
                if($action==='generate_variants'&&$page['view']==='generate'){
                    if(!permissionHas('inventario.products','create'))throw new InvalidArgumentException('Tu grupo no permite crear variantes.',403);
                    $page['parentId']=inventoryId($_POST['parent_id']??null)??$page['parentId'];
                    if(!$page['parentId'])throw new InvalidArgumentException('Selecciona el producto principal.');
                    [$created,$skipped]=inventoryGenerateVariants($db,$page['parentId'],$_POST['values']??[]);
                    $_SESSION['inventory_flash']=($created?'Se crearon '.$created.' '.($created===1?'variante':'variantes').'.':'No se creó ninguna variante nueva.').($skipped?' '.$skipped.' '.($skipped===1?'combinación ya existía':'combinaciones ya existían').'.':'');
                    header('Location: variantes.php?parent_id='.$page['parentId'],true,303);exit;
                }
                throw new InvalidArgumentException('Acción no válida.');
            }catch(InvalidArgumentException $e){
                if(in_array($e->getCode(),[403],true))throw $e;
                http_response_code(422);$page['errors'][]=$e->getMessage();
                if($page['view']==='attributes')$page['attributeDraft']=['name'=>is_string($_POST['name']??null)?$_POST['name']:'','values'=>is_string($_POST['values']??null)?$_POST['values']:''];
            }
        }
        if($page['view']==='list'){
            $page['search']=is_string($_GET['q']??null)?mb_substr(trim($_GET['q']),0,160):'';
            $where=' WHERE v.parent_product_id IS NOT NULL';$parameters=[];
            if($page['parentId']){$where.=' AND v.parent_product_id=?';$parameters[]=$page['parentId'];}
            if($page['search']!==''){$where.=' AND (v.name LIKE ? OR p.name LIKE ? OR v.barcode LIKE ?)';$parameters[]='%'.$page['search'].'%';$parameters[]='%'.$page['search'].'%';$parameters[]='%'.$page['search'].'%';}
            $from=' FROM inventory_products v JOIN inventory_products p ON p.id=v.parent_product_id';
            $q=$db->prepare('SELECT COUNT(*)'.$from.$where);$q->execute($parameters);$page['total']=(int)$q->fetchColumn();
            $page['pages']=max(1,(int)ceil($page['total']/20));$page['currentPage']=min(inventoryId($_GET['page']??null)??1,$page['pages']);
            $q=$db->prepare('SELECT v.id,v.name,v.barcode,v.parent_product_id,v.sale_price,v.currency_code,p.name AS parent_name'.$from.$where.' ORDER BY p.name,v.name,v.id LIMIT 20 OFFSET '.(($page['currentPage']-1)*20));
            $q->execute($parameters);$page['variants']=$q->fetchAll();
            $labels=inventoryVariantAttributeLabels($db,array_column($page['variants'],'id'));
            foreach($page['variants'] as &$variant)$variant['attributes']=$labels[(int)$variant['id']]??'';unset($variant);
        }
    }catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[403,404,409],true)?$e->getCode():422);$page['errors'][]=$e->getMessage();if($page['view']==='list'||in_array($e->getCode(),[403,404],true))$page['available']=false;}
    catch(PDOException $e){error_log('Variantes: '.$e->getMessage());http_response_code(503);$page['available']=false;$page['errors'][]='No se pudieron cargar las variantes. Verifica la instalación de Inventario.';}
    renderModulePage('inventario',false,$page);
}
