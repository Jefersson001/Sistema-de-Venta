<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-controller.php';
require_once __DIR__.'/product-barcodes.php';

/*
 * Etiquetas desde «⚙ Opciones»:
 * - Ficha: «Imprimir código de barras» abre la vista de impresión de ese producto.
 * - Listado: con productos marcados, «Imprimir etiquetas» imprime los que tienen código y avisa de los
 *   demás; «Generar códigos de barras» pide confirmación y solo asigna a los que no tienen código.
 * Una plantilla con variantes cuenta como sus variantes.
 */

const INVENTORY_LABEL_LIMIT=1000;
const INVENTORY_LABEL_COPIES=100;
const INVENTORY_LABEL_FORMATS=['thermal'=>'Térmica 50 × 25 mm','a4'=>'Hoja A4 · 24 etiquetas (70 × 37 mm)'];

/** Product ids from «ids[]». */
function inventoryLabelSelection(mixed $input): array
{
    $ids=[];
    foreach(is_array($input)?$input:[$input] as $value){
        if($value===null||$value==='')continue;
        $id=is_scalar($value)?inventoryId($value):null;
        if(!$id)throw new InvalidArgumentException('La selección de productos no es válida.');
        $ids[$id]=$id;
    }
    if(count($ids)>INVENTORY_LABEL_LIMIT)throw new InvalidArgumentException('Puedes elegir hasta '.INVENTORY_LABEL_LIMIT.' productos por vez.');
    return array_values($ids);
}

/** Concrete products of the selection: the products themselves, or the variants of a selected template. */
function inventoryLabelProducts(PDO $db,array $ids): array
{
    if(!$ids)return [];
    $in=implode(',',array_fill(0,count($ids),'?'));
    $q=$db->prepare("SELECT p.id,p.name,p.barcode,p.product_type,p.sale_price,p.currency_code,COALESCE(t.rate,0) AS tax_rate FROM inventory_products p LEFT JOIN business_taxes t ON t.id=p.sale_tax_id
        WHERE p.company_id=COALESCE(@nexo_company_id,1) AND (p.id IN ($in) OR p.parent_product_id IN ($in)) AND ".inventoryConcreteCondition('p').' ORDER BY p.name,p.id');
    $q->execute(array_merge($ids,$ids));return $q->fetchAll();
}

/** Where «Volver» goes: the inventory page the action came from, or the product list. */
function inventoryLabelReturn(mixed $source): string
{
    if(!is_string($source)||$source==='')return 'index.php';
    $path=(string)parse_url($source,PHP_URL_PATH);$query=(string)parse_url($source,PHP_URL_QUERY);
    if(!preg_match('~(?:^|/)modules/inventario/(index|variantes)\.php$~D',$path,$m))return 'index.php';
    return $m[1].'.php'.($query!==''?'?'.$query:'');
}

function renderInventoryLabels(): void
{
    $page=['area'=>'labels','available'=>true,'errors'=>[],'flash'=>null,'csrf'=>$_SESSION['auth_csrf']??'','ids'=>[],'missing'=>[],'withCode'=>0,'skipped'=>0,'return'=>'index.php'];
    try{
        $db=createDatabaseConnection();$canGenerate=permissionHas('inventario.products','edit');
        $input=$_SERVER['REQUEST_METHOD']==='POST'?$_POST:$_GET;
        $page['return']=inventoryLabelReturn($input['source']??null);
        if($_SERVER['REQUEST_METHOD']==='POST'){
            if(!authCheckCsrf($_POST['csrf']??null))throw new InvalidArgumentException('La sesión del formulario no es válida. Recarga la página.',403);
            if(($_POST['action']??'')!=='generate_barcodes')throw new InvalidArgumentException('Acción no válida.');
            if(!$canGenerate)throw new InvalidArgumentException('Tu grupo no permite asignar códigos de barras.',403);
            $ids=inventoryLabelSelection($_POST['ids']??[]);
            if(!$ids)throw new InvalidArgumentException('Selecciona los productos a los que deseas generar código.');
            $count=inventoryAssignBarcodes($db,array_map('intval',array_column(inventoryLabelProducts($db,$ids),'id')));
            $_SESSION['inventory_flash']=$count?'Se generaron '.$count.' '.($count===1?'código':'códigos').' de barras. Los productos que ya tenían código no cambiaron.':'Los productos seleccionados ya tenían código de barras.';
            header('Location: '.$page['return'],true,303);exit;
        }
        $ids=inventoryLabelSelection($_GET['ids']??[]);
        if(!$ids){header('Location: '.$page['return'],true,303);exit;}
        $products=inventoryLabelProducts($db,$ids);
        if(($_GET['action']??'')==='generate'){
            if(!$canGenerate)throw new InvalidArgumentException('Tu grupo no permite asignar códigos de barras.',403);
            foreach($products as $product){
                if(($product['barcode']??'')!=='')$page['withCode']++;
                elseif($product['product_type']==='goods')$page['missing'][]=$product['name'];
                else $page['skipped']++;
            }
            $page['ids']=$ids;renderModulePage('inventario',false,$page);return;
        }
        $page['format']=is_string($_GET['format']??null)&&isset(INVENTORY_LABEL_FORMATS[$_GET['format']])?$_GET['format']:'thermal';
        $page['showPrice']=!isset($_GET['format'])||($_GET['price']??'')==='1';
        $copies=$_GET['copies']??'1';
        $page['copies']=is_scalar($copies)?filter_var($copies,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>INVENTORY_LABEL_COPIES]]):false;
        if($page['copies']===false)throw new InvalidArgumentException('Indica de 1 a '.INVENTORY_LABEL_COPIES.' copias por producto.');
        $labels=[];
        foreach($products as $product){
            if(($product['barcode']??'')===''){$page['missing'][]=$product['name'];continue;}
            $product['price']=commerceAmounts('1.00',$product['sale_price'],$product['tax_rate'])['total_amount'];
            [$product['svg']]=barcodeSvg($product['barcode']);
            for($i=0;$i<$page['copies'];$i++)$labels[]=$product;
        }
        if(count($labels)>INVENTORY_LABEL_LIMIT)throw new InvalidArgumentException('Puedes imprimir hasta '.INVENTORY_LABEL_LIMIT.' etiquetas por vez. Elige menos productos o menos copias.');
        $page['labels']=$labels;$page['ids']=$ids;
        require dirname(__DIR__).'/html/inventory/labels-print.php';return;
    }catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[403,404],true)?$e->getCode():422);$page['errors'][]=$e->getMessage();$page['available']=false;}
    catch(PDOException $e){error_log('Etiquetas: '.$e->getMessage());http_response_code(503);$page['available']=false;$page['errors'][]='No se pudieron cargar los productos.';}
    renderModulePage('inventario',false,$page);
}
