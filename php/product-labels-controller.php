<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-controller.php';
require_once __DIR__.'/product-barcodes.php';

const INVENTORY_LABEL_LIMIT=1000;
const INVENTORY_LABEL_FORMATS=['thermal'=>'Etiqueta térmica 50 × 25 mm','a4'=>'Hoja A4 · 24 etiquetas (70 × 37 mm)'];

/** Requested quantities from GET/POST «qty[product]=n», limited to whole numbers. */
function inventoryLabelQuantities(mixed $input): array
{
    $result=[];
    foreach(is_array($input)?$input:[] as $id=>$qty){
        if($qty===''||$qty===null)continue;
        $id=inventoryId($id);$qty=is_scalar($qty)?filter_var($qty,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>INVENTORY_LABEL_LIMIT]]):false;
        if(!$id||$qty===false)throw new InvalidArgumentException('Indica cantidades enteras de etiquetas, de 0 a '.INVENTORY_LABEL_LIMIT.'.');
        if($qty)$result[$id]=$qty;
    }
    if(array_sum($result)>INVENTORY_LABEL_LIMIT)throw new InvalidArgumentException('Puedes imprimir hasta '.INVENTORY_LABEL_LIMIT.' etiquetas por vez.');
    return $result;
}

function inventoryLabelProducts(PDO $db,array $ids): array
{
    if(!$ids)return [];
    $q=$db->prepare("SELECT p.id,p.name,p.barcode,p.sale_price,p.currency_code,COALESCE(t.rate,0) AS tax_rate FROM inventory_products p LEFT JOIN business_taxes t ON t.id=p.sale_tax_id
        WHERE p.company_id=COALESCE(@nexo_company_id,1) AND p.id IN (".implode(',',array_fill(0,count($ids),'?')).') ORDER BY p.name,p.id');
    $q->execute(array_values($ids));return $q->fetchAll();
}

function renderInventoryLabels(): void
{
    $page=['area'=>'labels','available'=>true,'errors'=>[],'csrf'=>$_SESSION['auth_csrf']??'','flash'=>$_SESSION['inventory_flash']??null,'products'=>[]];
    unset($_SESSION['inventory_flash']);
    try{
        $db=createDatabaseConnection();
        $page['canGenerate']=permissionHas('inventario.products','edit');
        if($_SERVER['REQUEST_METHOD']==='POST'){
            if(!authCheckCsrf($_POST['csrf']??null))throw new InvalidArgumentException('La sesión del formulario no es válida. Recarga la página.',403);
            if(($_POST['action']??'')!=='generate_barcodes')throw new InvalidArgumentException('Acción no válida.');
            if(!$page['canGenerate'])throw new InvalidArgumentException('Tu grupo no permite asignar códigos de barras.',403);
            $all=($_POST['scope']??'')==='all';$selected=array_keys(inventoryLabelQuantities($_POST['qty']??[]));
            if(!$all&&!$selected)throw new InvalidArgumentException('Indica cuántas etiquetas quieres de cada producto antes de generar sus códigos.');
            $count=inventoryAssignBarcodes($db,$all?null:$selected);
            $_SESSION['inventory_flash']=$count?'Se generaron '.$count.' '.($count===1?'código':'códigos').' de barras.':'Todos los productos elegidos ya tenían código.';
            $back=['q'=>is_string($_POST['q']??null)?$_POST['q']:'','qty'=>$_POST['qty']??[],'format'=>$_POST['format']??null,'price'=>$_POST['price']??null];
            header('Location: etiquetas.php?'.http_build_query(array_filter($back,static fn($v)=>$v!==null&&$v!==''&&$v!==[])),true,303);exit;
        }
        $page['format']=is_string($_GET['format']??null)&&isset(INVENTORY_LABEL_FORMATS[$_GET['format']])?$_GET['format']:'thermal';
        $page['showPrice']=!isset($_GET['format'])||($_GET['price']??'')==='1';
        $page['quantities']=inventoryLabelQuantities($_GET['qty']??[]);
        if($productId=inventoryId($_GET['product_id']??null))$page['quantities']+=[$productId=>1];
        if(isset($_GET['print'])){
            $labels=[];$missing=[];
            foreach(inventoryLabelProducts($db,array_keys($page['quantities'])) as $product){
                if(($product['barcode']??'')===''){$missing[]=$product['name'];continue;}
                $product['price']=commerceAmounts('1.00',$product['sale_price'],$product['tax_rate'])['total_amount'];
                [$product['svg']]=barcodeSvg($product['barcode']);
                for($i=0;$i<$page['quantities'][(int)$product['id']];$i++)$labels[]=$product;
            }
            $page['labels']=$labels;$page['missing']=$missing;
            require dirname(__DIR__).'/html/inventory/labels-print.php';return;
        }
        $page['search']=is_string($_GET['q']??null)?mb_substr(trim($_GET['q']),0,160):'';
        $sql="SELECT p.id,p.name,p.barcode,p.sale_price,p.currency_code,p.parent_product_id FROM inventory_products p WHERE p.company_id=COALESCE(@nexo_company_id,1) AND p.product_type='goods' AND ".inventoryConcreteCondition('p');$params=[];
        if($page['search']!==''){$sql.=' AND (p.name LIKE ? OR p.barcode LIKE ?)';$params=['%'.$page['search'].'%','%'.$page['search'].'%'];}
        $q=$db->prepare($sql.' ORDER BY p.name,p.id LIMIT 200');$q->execute($params);$products=[];
        foreach($q->fetchAll() as $row)$products[(int)$row['id']]=$row;
        // Products already marked (for example, from «Imprimir etiquetas» in the product form) stay listed even outside the search.
        $marked=array_diff(array_keys($page['quantities']),array_keys($products));
        if($marked){
            $q=$db->prepare('SELECT p.id,p.name,p.barcode,p.sale_price,p.currency_code,p.parent_product_id FROM inventory_products p WHERE p.company_id=COALESCE(@nexo_company_id,1) AND p.id IN ('.implode(',',array_fill(0,count($marked),'?')).')');
            $q->execute(array_values($marked));foreach($q->fetchAll() as $row)$products[(int)$row['id']]=$row;
        }
        uasort($products,static fn($a,$b)=>[mb_strtolower($a['name']),(int)$a['id']]<=>[mb_strtolower($b['name']),(int)$b['id']]);
        $page['products']=array_values($products);
        $page['missingCount']=(int)$db->query("SELECT COUNT(*) FROM inventory_products p WHERE p.company_id=COALESCE(@nexo_company_id,1) AND p.product_type='goods' AND (p.barcode IS NULL OR p.barcode='') AND ".inventoryConcreteCondition('p'))->fetchColumn();
    }catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[403,404],true)?$e->getCode():422);$page['errors'][]=$e->getMessage();$page['available']=$e->getCode()!==403;$page['products']??=[];$page['format']??='thermal';$page['showPrice']??=true;$page['quantities']??=[];$page['search']??='';$page['missingCount']??=0;}
    catch(PDOException $e){error_log('Etiquetas: '.$e->getMessage());http_response_code(503);$page['available']=false;$page['errors'][]='No se pudieron cargar los productos.';}
    renderModulePage('inventario',false,$page);
}
