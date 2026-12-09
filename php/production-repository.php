<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-repository.php';
require_once __DIR__.'/storage-repository.php';
require_once __DIR__.'/inventory-stock-repository.php';
require_once __DIR__.'/inventory-tracking.php';
require_once __DIR__.'/inventory-adjustments.php';
require_once __DIR__.'/production-kits.php';

/*
 * Producción, al estilo de Fabricación de Odoo.
 * Una lista de materiales «Fabricar» indica qué componentes y en qué cantidad se necesitan para
 * fabricar una cantidad del producto terminado, y opcionalmente qué subproductos salen con su
 * parte del costo. Una orden de producción escala esa lista; al confirmarla reserva los
 * componentes disponibles en una operación lista, y al terminarla consume lo realmente usado
 * y agrega lo realmente producido en una sola transacción, mediante operaciones 'production'
 * realizadas contra la ubicación virtual «Producción». Si se produce menos de lo planificado
 * se puede crear una orden por el resto. Las listas «Kit» se tratan en production-kits.php.
 */

function productionOrderStatuses(): array { return ['draft'=>'Borrador','confirmed'=>'Confirmada','done'=>'Terminada','cancel'=>'Cancelada']; }
function productionBomTypes(): array { return ['normal'=>'Fabricar','kit'=>'Kit (se descuenta al vender)']; }

/** Concrete goods of the active company, with their unit, cost and tracking. */
function productionProducts(PDO $db,array $include=[]): array
{
    $include=array_values(array_unique(array_filter(array_map('intval',$include))));
    return $db->query("SELECT p.id,p.name,p.consumable,p.tracking_mode,p.expiration_enabled,p.cost_price,COALESCE(u.name,'Unidades') AS uom_name
        FROM inventory_products p LEFT JOIN inventory_uoms u ON u.id=p.uom_id
        WHERE p.product_type='goods' AND (".inventoryConcreteCondition('p').($include?' OR p.id IN ('.implode(',',$include).')':'').') ORDER BY p.name,p.id')->fetchAll();
}

function productionText(array $input,string $field,int $max,string $label,array &$errors): string
{
    $value=is_string($input[$field]??null)?trim($input[$field]):'';
    if(mb_strlen($value)>$max)$errors[]=$label.' admite hasta '.$max.' caracteres.';
    return $value;
}

function productionPositive(mixed $value): ?string
{
    $quantity=inventoryQuantity(is_string($value)?$value:'');
    return $quantity!==null&&bccomp($quantity,'0',2)>0?$quantity:null;
}



/** Component lines of a list or an order: [product_id, quantity]. */
function validateProductionLines(mixed $input,array $products,string $owner): array
{
    if($input===null||$input==='')$input=[];
    if(!is_array($input)||count($input)>200)return [[],['La '.$owner.' admite hasta 200 componentes.']];
    $lines=[];$errors=[];$seen=[];
    foreach(array_values($input) as $index=>$raw){
        if(!is_array($raw)){$errors[]='Componente no válido.';continue;}
        if(($raw['product_id']??'')===''&&trim((string)($raw['quantity']??''))==='')continue;
        $number='Componente '.($index+1).': ';
        $product=inventoryId($raw['product_id']??null);$record=storageRecord($products,$product);
        if(!$record)$errors[]=$number.'selecciona un producto.';
        $quantityInput=is_string($raw['quantity']??null)?trim($raw['quantity']):'';
        $quantity=productionPositive($quantityInput);
        if($quantity===null)$errors[]=$number.'indica una cantidad mayor que cero, con hasta dos decimales.';
        if($record&&isset($seen[$product]))$errors[]=$number.'«'.$record['name'].'» ya está en otra línea. Suma las cantidades en una sola.';
        if($record)$seen[$product]=true;
        $lines[]=['product_id'=>$product,'quantity'=>$quantity,'quantity_input'=>$quantityInput];
    }
    return [$lines,$errors];
}

/** Byproducts of a list: [product_id, quantity, cost_share]. */
function validateProductionByproducts(mixed $input,array $products): array
{
    if($input===null||$input==='')$input=[];
    if(!is_array($input)||count($input)>50)return [[],['La lista admite hasta 50 subproductos.']];
    $lines=[];$errors=[];$seen=[];$share='0.00';
    foreach(array_values($input) as $index=>$raw){
        if(!is_array($raw)){$errors[]='Subproducto no válido.';continue;}
        if(($raw['product_id']??'')===''&&trim((string)($raw['quantity']??''))==='')continue;
        $number='Subproducto '.($index+1).': ';
        $product=inventoryId($raw['product_id']??null);$record=storageRecord($products,$product);
        if(!$record)$errors[]=$number.'selecciona un producto.';
        elseif($record['consumable'])$errors[]=$number.'«'.$record['name'].'» es consumible y no lleva existencias.';
        elseif($record['tracking_mode']==='serial')$errors[]=$number.'«'.$record['name'].'» usa números de serie; no se admite como subproducto.';
        $quantityInput=is_string($raw['quantity']??null)?trim($raw['quantity']):'';
        $quantity=productionPositive($quantityInput);
        if($quantity===null)$errors[]=$number.'indica una cantidad mayor que cero, con hasta dos decimales.';
        $shareInput=is_string($raw['cost_share']??null)?trim($raw['cost_share']):'';
        $costShare=$shareInput===''?'0.00':inventoryQuantity($shareInput);
        if($costShare===null||bccomp($costShare,'100',2)>0){$errors[]=$number.'la parte del costo va de 0 a 100 %.';$costShare='0.00';}
        $share=bcadd($share,$costShare,2);
        if($record&&isset($seen[$product]))$errors[]=$number.'«'.$record['name'].'» ya está en otra línea.';
        if($record)$seen[$product]=true;
        $lines[]=['product_id'=>$product,'quantity'=>$quantity,'quantity_input'=>$quantityInput,'cost_share'=>$costShare,'cost_share_input'=>$shareInput];
    }
    if(bccomp($share,'100',2)>=0)$errors[]='La suma de las partes del costo de los subproductos debe ser menor que 100 %: el producto principal conserva el resto.';
    return [$lines,$errors];
}

/** Locks the products of the lines and the finished product, in id order, and checks their kind. */
function productionRequireProducts(PDO $db,int $finished,array $lines,array $byproducts=[],string $type='normal'): array
{
    $all=array_merge($lines,$byproducts,[['product_id'=>$finished]]);
    $products=trackingLockProducts($db,$all);
    inventoryRequireConcreteProducts($db,$all);
    $product=$products[$finished];
    if($product['product_type']!=='goods')throw new InvalidArgumentException('«'.$product['name'].'» es un servicio. Solo se fabrican bienes.');
    if($type==='kit'&&!$product['consumable'])throw new InvalidArgumentException('«'.$product['name'].'» es almacenable. Un kit es un producto consumible (por ejemplo un plato) que se arma al venderlo; para fabricarlo y guardarlo usa el tipo «Fabricar».');
    if($type!=='kit'&&$product['consumable'])throw new InvalidArgumentException('«'.$product['name'].'» es consumible y no lleva existencias. Cámbialo a almacenable para fabricarlo, o usa una lista tipo «Kit».');
    foreach($lines as $line){
        $component=$products[(int)$line['product_id']];
        if((int)$component['id']===$finished)throw new InvalidArgumentException('«'.$component['name'].'» no puede ser componente de sí mismo.');
        if($component['product_type']!=='goods')throw new InvalidArgumentException('«'.$component['name'].'» es un servicio y no puede consumirse como componente.');
    }
    foreach($byproducts as $line){
        $byproduct=$products[(int)$line['product_id']];
        if((int)$byproduct['id']===$finished)throw new InvalidArgumentException('«'.$byproduct['name'].'» ya es el producto principal.');
        if($byproduct['product_type']!=='goods'||$byproduct['consumable'])throw new InvalidArgumentException('«'.$byproduct['name'].'» no lleva existencias y no puede ser subproducto.');
        if($byproduct['tracking_mode']==='serial')throw new InvalidArgumentException('«'.$byproduct['name'].'» usa números de serie; no se admite como subproducto.');
    }
    return $products;
}

/* ---------- Listas de materiales ---------- */

function validateProductionBom(array $input,array $products): array
{
    $errors=[];
    $type=is_string($input['bom_type']??null)&&isset(productionBomTypes()[$input['bom_type']])?$input['bom_type']:'normal';
    $product=inventoryId($input['product_id']??null);$record=storageRecord($products,$product);
    if(!$record)$errors[]='Selecciona el producto que se fabrica.';
    elseif($type==='normal'&&$record['consumable'])$errors[]='«'.$record['name'].'» es consumible. Para descontar sus ingredientes al venderlo usa el tipo «Kit»; para fabricarlo debe ser almacenable.';
    elseif($type==='kit'&&!$record['consumable'])$errors[]='«'.$record['name'].'» es almacenable. Un kit es un producto consumible que se arma al venderlo; usa el tipo «Fabricar» para producirlo y guardarlo.';
    $quantity=productionPositive($input['quantity']??'');
    if($quantity===null)$errors[]='Indica cuánto rinde la lista: una cantidad mayor que cero, con hasta dos decimales.';
    $reference=productionText($input,'reference',64,'La referencia',$errors);
    $notes=productionText($input,'notes',5000,'Las notas',$errors);
    return [['bom_type'=>$type,'product_id'=>$product,'quantity'=>$quantity??'','reference'=>$reference,'notes'=>$notes],$errors];
}

function productionBomLock(PDO $db,int $id,?int $version): array
{
    $q=$db->prepare('SELECT * FROM production_boms WHERE id=? FOR UPDATE');$q->execute([$id]);$current=$q->fetch();
    if(!$current)throw new InvalidArgumentException('La lista de materiales no existe.');
    if($db instanceof CompanyConnection&&(int)$current['company_id']!==$db->activeCompanyId())throw new InvalidArgumentException('Activa la empresa de la lista antes de modificarla.');
    if((int)$current['version']!==$version)throw new InvalidArgumentException('La lista cambió en otra ventana. Recarga antes de continuar.');
    return $current;
}

/** A product sells with one kit at a time, so a sale knows which ingredients to take. */
function productionRequireSingleKit(PDO $db,int $product,?int $exclude): void
{
    $q=$db->prepare("SELECT reference FROM production_boms WHERE product_id=? AND bom_type='kit' AND active=1 AND id<>? LIMIT 1");$q->execute([$product,$exclude??0]);
    $other=$q->fetchColumn();
    if($other!==false)throw new InvalidArgumentException('Este producto ya tiene un kit activo'.($other!==''?' («'.$other.'»)':'').'. Archívalo antes de activar otro: al vender se usa un solo kit.');
}

function saveProductionBom(PDO $db,array $data,?int $id,?int $version,array $lines,array $byproducts=[]): int
{
    $type=$data['bom_type']??'normal';
    if(!$lines)throw new InvalidArgumentException('Agrega al menos un componente a la lista de materiales.');
    if($type==='kit'&&$byproducts)throw new InvalidArgumentException('Un kit no tiene subproductos: solo descuenta sus ingredientes al venderse.');
    workflowBegin($db);
    try{
        $active=1;
        if($id)$active=(int)productionBomLock($db,$id,$version)['active'];
        $products=productionRequireProducts($db,(int)$data['product_id'],$lines,$byproducts,$type);
        if($type==='kit'){
            if($active)productionRequireSingleKit($db,(int)$data['product_id'],$id);
            foreach($lines as $line)if(productionKitFor($db,(int)$line['product_id']))throw new InvalidArgumentException('«'.$products[(int)$line['product_id']]['name'].'» también es un kit. Agrega directamente sus ingredientes.');
        }
        if($id){
            $db->prepare('UPDATE production_boms SET bom_type=?,product_id=?,reference=?,quantity=?,notes=?,version=version+1 WHERE id=?')
                ->execute([$type,$data['product_id'],$data['reference'],$data['quantity'],$data['notes'],$id]);
        }else{
            $db->prepare('INSERT INTO production_boms(bom_type,product_id,reference,quantity,notes) VALUES(?,?,?,?,?)')
                ->execute([$type,$data['product_id'],$data['reference'],$data['quantity'],$data['notes']]);
            $id=(int)$db->lastInsertId();
        }
        $db->prepare('DELETE FROM production_bom_lines WHERE bom_id=?')->execute([$id]);
        $insert=$db->prepare('INSERT INTO production_bom_lines(bom_id,position,product_id,quantity) VALUES(?,?,?,?)');
        foreach(array_values($lines) as $position=>$line)$insert->execute([$id,$position,$line['product_id'],$line['quantity']]);
        $db->prepare('DELETE FROM production_bom_byproducts WHERE bom_id=?')->execute([$id]);
        $insert=$db->prepare('INSERT INTO production_bom_byproducts(bom_id,position,product_id,quantity,cost_share) VALUES(?,?,?,?,?)');
        foreach(array_values($byproducts) as $position=>$line)$insert->execute([$id,$position,$line['product_id'],$line['quantity'],$line['cost_share']]);
        // A kit is sold, not stocked: its cost is the cost of its ingredients.
        if($type==='kit'&&$active)productionKitRefreshCost($db,$id);
        $db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function toggleProductionBom(PDO $db,int $id,?int $version): bool
{
    workflowBegin($db);
    try{
        $current=productionBomLock($db,$id,$version);$active=!(int)$current['active'];
        if($active&&$current['bom_type']==='kit'){trackingProduct($db,(int)$current['product_id'],true);productionRequireSingleKit($db,(int)$current['product_id'],$id);}
        $db->prepare('UPDATE production_boms SET active=?,version=version+1 WHERE id=?')->execute([(int)$active,$id]);
        if($active&&$current['bom_type']==='kit')productionKitRefreshCost($db,$id);
        $db->commit();return $active;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function loadProductionBom(PDO $db,int $id): ?array
{
    $q=$db->prepare("SELECT b.*,p.name AS product_name,COALESCE(u.name,'Unidades') AS uom_name FROM production_boms b JOIN inventory_products p ON p.id=b.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id WHERE b.id=?");
    $q->execute([$id]);$record=$q->fetch();if(!$record)return null;
    $q=$db->prepare("SELECT l.*,p.name AS product_name,p.cost_price,p.consumable,COALESCE(u.name,'Unidades') AS uom_name FROM production_bom_lines l JOIN inventory_products p ON p.id=l.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id WHERE l.bom_id=? ORDER BY l.position,l.id");
    $q->execute([$id]);$record['lines']=$q->fetchAll();
    $q=$db->prepare("SELECT l.*,p.name AS product_name,COALESCE(u.name,'Unidades') AS uom_name FROM production_bom_byproducts l JOIN inventory_products p ON p.id=l.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id WHERE l.bom_id=? ORDER BY l.position,l.id");
    $q->execute([$id]);$record['byproducts']=$q->fetchAll();
    $cost='0.0000';foreach($record['lines'] as $line)$cost=bcadd($cost,bcmul((string)$line['quantity'],(string)$line['cost_price'],4),4);
    $share='0.00';foreach($record['byproducts'] as $line)$share=bcadd($share,(string)$line['cost_share'],2);
    $main=bcdiv(bcmul($cost,bcsub('100',$share,2),6),'100',6);
    $record['estimated_cost']=productionRound($cost);
    $record['estimated_unit_cost']=bccomp((string)$record['quantity'],'0',2)>0?productionRound(bcdiv($main,(string)$record['quantity'],6)):'0.00';
    $q=$db->prepare('SELECT COUNT(*) FROM production_orders WHERE bom_id=?');$q->execute([$id]);$record['order_count']=(int)$q->fetchColumn();
    return $record;
}

/** Active «Fabricar» lists of the company, for the order form. */
function productionActiveBoms(PDO $db,?int $include=null): array
{
    $q=$db->prepare("SELECT b.id,b.product_id,b.reference,b.quantity,b.active,p.name AS product_name FROM production_boms b JOIN inventory_products p ON p.id=b.product_id WHERE b.bom_type='normal' AND (b.active=1 OR b.id=?) ORDER BY p.name,b.reference,b.id");
    $q->execute([$include??0]);return $q->fetchAll();
}

function productionBomLabel(array $bom): string
{
    return $bom['product_name'].($bom['reference']!==''?' · '.$bom['reference']:'').' (rinde '.$bom['quantity'].')';
}

/** Components and byproducts of a list scaled to the quantity to produce. */
function productionScaleBom(PDO $db,int $bom,string $quantity,bool $byproducts=false): array
{
    $q=$db->prepare('SELECT quantity FROM production_boms WHERE id=?');$q->execute([$bom]);$yield=$q->fetchColumn();
    if($yield===false)throw new InvalidArgumentException('La lista de materiales no está disponible.');
    $q=$db->prepare($byproducts?'SELECT product_id,quantity,cost_share FROM production_bom_byproducts WHERE bom_id=? ORDER BY position,id':'SELECT product_id,quantity FROM production_bom_lines WHERE bom_id=? ORDER BY position,id');
    $q->execute([$bom]);$lines=[];
    foreach($q->fetchAll() as $line){
        $scaled=productionScale((string)$line['quantity'],$quantity,(string)$yield);
        if(bccomp($scaled,'0',2)<=0)$scaled='0.01';
        $lines[]=['product_id'=>(int)$line['product_id'],'quantity'=>$scaled]+($byproducts?['cost_share'=>(string)$line['cost_share']]:[]);
    }
    return $lines;
}

/* ---------- Órdenes de producción ---------- */

function validateProductionOrder(array $input,array $products,array $locations,array $boms): array
{
    $errors=[];
    $bom=inventoryId($input['bom_id']??null);$bomRecord=$bom?storageRecord($boms,$bom):null;
    if($bom&&!$bomRecord)$errors[]='La lista de materiales seleccionada no está disponible.';
    $product=inventoryId($input['product_id']??null);
    if(!$product&&$bomRecord)$product=(int)$bomRecord['product_id'];
    $record=storageRecord($products,$product);
    if(!$record)$errors[]='Selecciona el producto que vas a fabricar.';
    elseif($record['consumable'])$errors[]='«'.$record['name'].'» es consumible. Solo se fabrican productos almacenables.';
    if($bomRecord&&$record&&(int)$bomRecord['product_id']!==(int)$record['id'])$errors[]='La lista de materiales corresponde a otro producto.';
    $quantity=productionPositive($input['quantity']??'');
    if($quantity===null)$errors[]='Indica la cantidad a producir: mayor que cero, con hasta dos decimales.';
    $date=is_string($input['scheduled_date']??null)?$input['scheduled_date']:'';
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if(!$parsed||$parsed->format('Y-m-d')!==$date||$date<'1000-01-01'||$date>'9999-12-31')$errors[]='Selecciona una fecha prevista válida.';
    $components=inventoryId($input['component_location_id']??null);
    if(!storageRecord($locations,$components))$errors[]='Selecciona la ubicación de donde se toman los componentes.';
    $finished=inventoryId($input['finished_location_id']??null);
    if(!storageRecord($locations,$finished))$errors[]='Selecciona la ubicación donde se guarda el producto terminado.';
    $lotName=productionText($input,'lot_name',100,'El lote o serie',$errors);
    if($lotName!==''&&preg_match('/[\x00-\x1F\x7F]/u',$lotName))$errors[]='El lote o serie no admite saltos de línea.';
    $expiration=is_string($input['expiration_date']??null)?trim($input['expiration_date']):'';
    try{$expiration=trackingDate($expiration);}catch(InvalidArgumentException $e){$errors[]=$e->getMessage();$expiration=null;}
    $mode=$record['tracking_mode']??'none';
    if($record&&$mode==='none'&&$lotName!=='')$errors[]='«'.$record['name'].'» no usa lotes ni series.';
    if($record&&$mode==='serial'&&$quantity!==null&&$quantity!=='1.00')$errors[]='«'.$record['name'].'» se controla por número de serie: produce una unidad por orden.';
    $notes=productionText($input,'notes',5000,'Las notas',$errors);
    return [['bom_id'=>$bomRecord?$bom:null,'product_id'=>$product,'quantity'=>$quantity??(is_string($input['quantity']??null)?trim($input['quantity']):''),
        'scheduled_date'=>$date,'component_location_id'=>$components,'finished_location_id'=>$finished,
        'lot_name'=>$mode==='none'||$lotName===''?null:$lotName,'expiration_date'=>$mode==='none'?null:$expiration,'notes'=>$notes],$errors];
}

function productionOrderLock(PDO $db,int $id,?int $version,array $statuses=['draft']): array
{
    $q=$db->prepare('SELECT * FROM production_orders WHERE id=? FOR UPDATE');$q->execute([$id]);$current=$q->fetch();
    if(!$current)throw new InvalidArgumentException('La orden de producción no existe.');
    if($db instanceof CompanyConnection&&(int)$current['company_id']!==$db->activeCompanyId())throw new InvalidArgumentException('Activa la empresa de la orden antes de modificarla.');
    if((int)$current['version']!==$version)throw new InvalidArgumentException('La orden cambió en otra ventana. Recarga antes de continuar.');
    if(!in_array($current['status'],$statuses,true))throw new InvalidArgumentException(match($current['status']){
        'done'=>'La orden ya fue terminada y no admite cambios.','cancel'=>'La orden está cancelada.',
        'confirmed'=>'La orden ya está confirmada. Vuelve a borrador para corregirla, termínala o cancélala.',default=>in_array('confirmed',$statuses,true)?'Confirma la orden antes de continuar.':'La orden ya no está en borrador.'});
    return $current;
}

function productionRequireLocations(PDO $db,array $order): array
{
    $result=[];
    foreach(['component_location_id','finished_location_id'] as $field){
        $q=$db->prepare("SELECT id,warehouse_id FROM inventory_locations WHERE id=? AND location_type='internal'");$q->execute([$order[$field]]);$row=$q->fetch();
        if(!$row)throw new InvalidArgumentException('Selecciona ubicaciones internas de la empresa activa para la orden.');
        $result[$field]=$row;
    }
    return $result;
}

function productionOrderRows(PDO $db,string $table,int $order): array
{
    $q=$db->prepare('SELECT * FROM '.$table.' WHERE order_id=? ORDER BY position,id');$q->execute([$order]);return $q->fetchAll();
}

/**
 * Saves a draft order. With $fromBom the components are taken again from the list,
 * scaled to the quantity; otherwise the submitted lines are kept (they may be edited).
 * Byproducts always follow the list and the quantity.
 */
function saveProductionOrder(PDO $db,array $data,?int $id,?int $version,array $lines,bool $fromBom=false): int
{
    workflowBegin($db);
    try{
        if($id)productionOrderLock($db,$id,$version);
        productionRequireLocations($db,$data);
        $byproducts=[];
        if($data['bom_id']){
            $q=$db->prepare('SELECT product_id,bom_type FROM production_boms WHERE id=?');$q->execute([$data['bom_id']]);$bom=$q->fetch();
            if(!$bom||(int)$bom['product_id']!==(int)$data['product_id']||$bom['bom_type']!=='normal')throw new InvalidArgumentException('La lista de materiales corresponde a otro producto.');
            if($fromBom||!$lines)$lines=productionScaleBom($db,(int)$data['bom_id'],(string)$data['quantity']);
            $byproducts=productionScaleBom($db,(int)$data['bom_id'],(string)$data['quantity'],true);
        }
        if(!$lines)throw new InvalidArgumentException('Selecciona una lista de materiales o agrega los componentes a consumir.');
        productionRequireProducts($db,(int)$data['product_id'],$lines,$byproducts);
        $values=[$data['bom_id'],$data['product_id'],$data['quantity'],$data['scheduled_date'],$data['component_location_id'],$data['finished_location_id'],$data['lot_name'],$data['expiration_date'],$data['notes']];
        if($id){
            $db->prepare('UPDATE production_orders SET bom_id=?,product_id=?,quantity=?,scheduled_date=?,component_location_id=?,finished_location_id=?,lot_name=?,expiration_date=?,notes=?,version=version+1 WHERE id=?')
                ->execute([...$values,$id]);
        }else{
            $id=productionInsertOrder($db,$values);
        }
        productionWriteOrderLines($db,$id,$lines,$byproducts);
        $db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function productionInsertOrder(PDO $db,array $values,?int $backorderOf=null): int
{
    $db->prepare('INSERT INTO production_orders(bom_id,product_id,quantity,scheduled_date,component_location_id,finished_location_id,lot_name,expiration_date,notes,backorder_of_id) VALUES(?,?,?,?,?,?,?,?,?,?)')
        ->execute([...$values,$backorderOf]);
    $id=(int)$db->lastInsertId();
    $db->prepare('UPDATE production_orders SET name=? WHERE id=?')->execute(['PRD/'.str_pad((string)$id,5,'0',STR_PAD_LEFT),$id]);
    return $id;
}

function productionWriteOrderLines(PDO $db,int $id,array $lines,array $byproducts): void
{
    $db->prepare('DELETE FROM production_order_lines WHERE order_id=?')->execute([$id]);
    $insert=$db->prepare('INSERT INTO production_order_lines(order_id,position,product_id,quantity) VALUES(?,?,?,?)');
    foreach(array_values($lines) as $position=>$line)$insert->execute([$id,$position,$line['product_id'],$line['quantity']]);
    $db->prepare('DELETE FROM production_order_byproducts WHERE order_id=?')->execute([$id]);
    $insert=$db->prepare('INSERT INTO production_order_byproducts(order_id,position,product_id,quantity,cost_share) VALUES(?,?,?,?,?)');
    foreach(array_values($byproducts) as $position=>$line)$insert->execute([$id,$position,$line['product_id'],$line['quantity'],$line['cost_share']]);
}

/** Free quantity of a product at an internal location: on hand minus reservations of other operations. */
function productionAvailable(PDO $db,int $product,int $location,int $exclude=0): string
{
    $q=$db->prepare('SELECT quantity FROM inventory_stock WHERE product_id=? AND location_id=?');$q->execute([$product,$location]);
    $onHand=bcadd((string)($q->fetchColumn()?:'0'),'0',2);
    $q=$db->prepare('SELECT COALESCE(SUM(quantity),0) FROM inventory_reservations WHERE product_id=? AND location_id=? AND operation_id<>?');$q->execute([$product,$location,$exclude]);
    return bcsub($onHand,bcadd((string)$q->fetchColumn(),'0',2),2);
}

function loadProductionOrder(PDO $db,int $id): ?array
{
    $q=$db->prepare("SELECT o.*,p.name AS product_name,p.tracking_mode,p.expiration_enabled,COALESCE(u.name,'Unidades') AS uom_name,t.name AS produced_lot,b.name AS backorder_of_name
        FROM production_orders o JOIN inventory_products p ON p.id=o.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id LEFT JOIN inventory_lots t ON t.id=o.lot_id LEFT JOIN production_orders b ON b.id=o.backorder_of_id WHERE o.id=?");
    $q->execute([$id]);$record=$q->fetch();if(!$record)return null;
    $open=in_array($record['status'],['draft','confirmed'],true);$consume=(int)($record['consume_operation_id']??0);
    $reserved=[];
    if($consume&&$record['status']==='confirmed'){
        $q=$db->prepare('SELECT product_id,quantity FROM inventory_reservations WHERE operation_id=?');$q->execute([$consume]);
        foreach($q->fetchAll() as $row)$reserved[(int)$row['product_id']]=bcadd($reserved[(int)$row['product_id']]??'0',(string)$row['quantity'],2);
    }
    $q=$db->prepare("SELECT l.*,p.name AS product_name,p.consumable,p.tracking_mode,p.cost_price,COALESCE(u.name,'Unidades') AS uom_name FROM production_order_lines l JOIN inventory_products p ON p.id=l.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id WHERE l.order_id=? ORDER BY l.position,l.id");
    $q->execute([$id]);$record['lines']=$q->fetchAll();
    $cost='0.0000';$record['missing']=0;
    foreach($record['lines'] as &$line){
        $unit=$open?(string)$line['cost_price']:(string)($line['unit_cost']??'0');
        $cost=bcadd($cost,bcmul((string)($open?$line['quantity']:($line['consumed_quantity']??$line['quantity'])),$unit,4),4);
        $line['reserved']=$record['status']==='confirmed'&&!$line['consumable']?($reserved[(int)$line['product_id']]??'0.00'):null;
        $line['available']=$open&&!$line['consumable']?productionAvailable($db,(int)$line['product_id'],(int)$record['component_location_id'],$consume):null;
        // Available already includes what this order reserved: it only excludes other operations.
        if($line['available']!==null&&bccomp($line['available'],(string)$line['quantity'],2)<0)$record['missing']++;
        // Waste: consumed minus what the list plans for the quantity actually produced.
        $line['expected']=$record['status']==='done'?productionScale((string)$line['quantity'],(string)($record['produced_quantity']??$record['quantity']),(string)$record['quantity']):null;
        $line['difference']=$record['status']==='done'&&$line['consumed_quantity']!==null?bcsub((string)$line['consumed_quantity'],$line['expected'],2):null;
    }unset($line);
    $q=$db->prepare("SELECT l.*,p.name AS product_name,p.tracking_mode,COALESCE(u.name,'Unidades') AS uom_name FROM production_order_byproducts l JOIN inventory_products p ON p.id=l.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id WHERE l.order_id=? ORDER BY l.position,l.id");
    $q->execute([$id]);$record['byproducts']=$q->fetchAll();
    $record['estimated_cost']=productionRound($cost);
    $q=$db->prepare('SELECT id,name,status FROM inventory_operations WHERE production_order_id=? AND status=\'done\' ORDER BY id');$q->execute([$id]);$record['operations']=$q->fetchAll();
    $q=$db->prepare('SELECT id,name,status,quantity FROM production_orders WHERE backorder_of_id=? ORDER BY id');$q->execute([$id]);$record['backorders']=$q->fetchAll();
    return $record;
}

/* ---------- Reservas ---------- */

/**
 * Reserves the available quantity of each storable component in a ready 'production'
 * operation of the order (Componentes → Producción). Lots and serials are taken by
 * expiration (FEFO). Called with the order locked; returns the lines still short.
 */
function productionReserve(PDO $db,array $order): array
{
    $from=(int)$order['component_location_id'];$virtual=productionLocation($db);
    $lines=productionOrderRows($db,'production_order_lines',(int)$order['id']);
    $products=productionRequireProducts($db,(int)$order['product_id'],$lines);
    $operation=(int)($order['consume_operation_id']??0);
    if($operation){
        $q=$db->prepare('SELECT id,status FROM inventory_operations WHERE id=? FOR UPDATE');$q->execute([$operation]);$row=$q->fetch();
        if(!$row||$row['status']==='done')$operation=0;
    }
    if(!$operation){
        $q=$db->prepare("SELECT warehouse_id FROM inventory_locations WHERE id=?");$q->execute([$from]);
        $db->prepare("INSERT INTO inventory_operations(name,operation_type,scheduled_date,source_location_id,destination_location_id,source_warehouse_id,notes,status,production_order_id) VALUES(?,'production',?,?,?,?,?,'ready',?)")
            ->execute([$order['name'].'-C',$order['scheduled_date'],$from,$virtual,$q->fetchColumn()?:null,'Consumo de componentes de la orden de producción '.$order['name'],$order['id']]);
        $operation=(int)$db->lastInsertId();
        $db->prepare('UPDATE production_orders SET consume_operation_id=? WHERE id=?')->execute([$operation,$order['id']]);
    }else{
        $db->prepare("UPDATE inventory_operations SET status='ready',source_location_id=?,scheduled_date=? WHERE id=?")->execute([$from,$order['scheduled_date'],$operation]);
    }
    productionClearOperation($db,$operation);
    $short=[];$position=0;
    foreach($lines as $line){
        $product=$products[(int)$line['product_id']];if($product['consumable'])continue;
        $needed=bcadd((string)$line['quantity'],'0',2);
        $db->prepare('INSERT INTO inventory_stock(product_id,location_id) VALUES(?,?) ON DUPLICATE KEY UPDATE product_id=VALUES(product_id)')->execute([$product['id'],$from]);
        $onHand=inventoryAdjustmentTheoretical($db,(int)$product['id'],null,$from,true);
        $available=bcsub($onHand,inventoryReserved($db,(int)$product['id'],$from,$operation),2);
        $take=bccomp($available,'0',2)<=0?'0.00':(bccomp($available,$needed,2)<0?$available:$needed);
        $lots=[];
        if($product['tracking_mode']!=='none'&&bccomp($take,'0',2)>0){
            if($product['tracking_mode']==='serial')$take=bcadd($take,'0',0).'.00';
            $left=$take;
            foreach(trackingAvailableLots($db,$product,$from,$operation) as $lot){
                if(bccomp($left,'0',2)<=0)break;
                if(bccomp($lot['available'],'0',2)<=0)continue;
                $part=bccomp($lot['available'],$left,2)<0?$lot['available']:$left;
                $lots[]=[(int)$lot['id'],$part];$left=bcsub($left,$part,2);
            }
            $take=bcsub($take,$left,2);
        }
        $db->prepare('INSERT INTO inventory_operation_lines(operation_id,position,product_id,demand,quantity) VALUES(?,?,?,?,0)')->execute([$operation,$position++,$product['id'],$needed]);
        $lineId=(int)$db->lastInsertId();
        foreach($lots as [$lot,$part])$db->prepare('INSERT INTO inventory_lot_lines(line_id,lot_id,quantity) VALUES(?,?,?)')->execute([$lineId,$lot,$part]);
        if(bccomp($take,'0',2)>0)$db->prepare('INSERT INTO inventory_reservations(operation_id,product_id,location_id,quantity) VALUES(?,?,?,?)')->execute([$operation,$product['id'],$from,$take]);
        if(bccomp($take,$needed,2)<0)$short[]=['product'=>$product['name'],'missing'=>bcsub($needed,$take,2)];
    }
    return $short;
}

/** Removes the reservations and pending lines of a not yet done consumption operation. */
function productionClearOperation(PDO $db,int $operation): void
{
    $db->prepare('DELETE FROM inventory_reservations WHERE operation_id=?')->execute([$operation]);
    $db->prepare('DELETE FROM inventory_lot_lines WHERE line_id IN (SELECT id FROM inventory_operation_lines WHERE operation_id=?)')->execute([$operation]);
    $db->prepare('DELETE FROM inventory_operation_lines WHERE operation_id=?')->execute([$operation]);
}

/** Releases the reservation of a confirmed order and removes its pending consumption. */
function productionRelease(PDO $db,array $order): void
{
    $operation=(int)($order['consume_operation_id']??0);if(!$operation)return;
    $q=$db->prepare('SELECT status FROM inventory_operations WHERE id=? FOR UPDATE');$q->execute([$operation]);if($q->fetchColumn()==='done')return;
    productionClearOperation($db,$operation);
    $db->prepare('UPDATE production_orders SET consume_operation_id=NULL WHERE id=?')->execute([$order['id']]);
    $db->prepare('DELETE FROM inventory_operations WHERE id=?')->execute([$operation]);
}

function productionShortMessage(array $short): string
{
    return implode('; ',array_map(static fn($s)=>'«'.$s['product'].'» faltan '.$s['missing'],$short));
}

/** Confirms the order and reserves what is available. Returns the components still short. */
function confirmProductionOrder(PDO $db,int $id,?int $version): array
{
    workflowBegin($db);
    try{
        $order=productionOrderLock($db,$id,$version);
        productionRequireLocations($db,$order);
        if(!productionOrderRows($db,'production_order_lines',$id))throw new InvalidArgumentException('Agrega al menos un componente antes de confirmar la orden.');
        $db->prepare("UPDATE production_orders SET status='confirmed',confirmed_at=CURRENT_TIMESTAMP,version=version+1 WHERE id=?")->execute([$id]);
        $short=productionReserve($db,$order);
        $db->commit();return $short;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

/** «Comprobar disponibilidad»: reserves again, taking what arrived since the confirmation. */
function reserveProductionOrder(PDO $db,int $id,?int $version): array
{
    workflowBegin($db);
    try{
        $order=productionOrderLock($db,$id,$version,['confirmed']);
        productionRequireLocations($db,$order);
        $short=productionReserve($db,$order);
        $db->prepare('UPDATE production_orders SET version=version+1 WHERE id=?')->execute([$id]);
        $db->commit();return $short;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

/** A confirmed order goes back to draft to correct it; its reservation is released. */
function resetProductionOrder(PDO $db,int $id,?int $version): void
{
    workflowBegin($db);
    try{
        $order=productionOrderLock($db,$id,$version,['draft','confirmed']);
        if($order['status']==='draft')throw new InvalidArgumentException('La orden ya está en borrador.');
        productionRelease($db,$order);
        $db->prepare("UPDATE production_orders SET status='draft',confirmed_at=NULL,version=version+1 WHERE id=?")->execute([$id]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function cancelProductionOrder(PDO $db,int $id,?int $version): void
{
    workflowBegin($db);
    try{
        $order=productionOrderLock($db,$id,$version,['draft','confirmed']);
        productionRelease($db,$order);
        $db->prepare("UPDATE production_orders SET status='cancel',version=version+1 WHERE id=?")->execute([$id]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

/* ---------- Terminar: merma, subproductos y producción parcial ---------- */

/**
 * Reads the «Registrar producción» form. Empty values take the planned quantity scaled to
 * what is produced. Returns [produced, consumed by line id, byproducts by line id, backorder].
 */
function productionFinishInput(array $order,array $lines,array $byproducts,array $input): array
{
    $planned=bcadd((string)$order['quantity'],'0',2);
    $raw=is_string($input['produced_quantity']??null)?trim($input['produced_quantity']):'';
    $produced=$raw===''?$planned:productionPositive($raw);
    if($produced===null)throw new InvalidArgumentException('Indica la cantidad producida: mayor que cero, con hasta dos decimales.');
    $read=static function(array $rows,string $field,bool $zero) use($input,$produced,$planned): array{
        $values=[];
        foreach($rows as $row){
            $raw=$input[$field][(string)$row['id']]??'';$raw=is_string($raw)?trim($raw):'';
            if($raw===''){$values[(int)$row['id']]=productionScale((string)$row['quantity'],$produced,$planned);continue;}
            $value=inventoryQuantity($raw);
            if($value===null||(!$zero&&bccomp($value,'0',2)===0))throw new InvalidArgumentException('Revisa las cantidades: no negativas, con hasta dos decimales.');
            $values[(int)$row['id']]=$value;
        }
        return $values;
    };
    return [$produced,$read($lines,'consumed',true),$read($byproducts,'byproduct',true),bccomp($produced,$planned,2)<0&&!empty($input['create_backorder'])];
}


/** Lot for a produced product or byproduct: the order lot name, or the order reference. */
function productionOutputLot(PDO $db,array $product,array $order,string $quantity): array
{
    if($product['tracking_mode']==='serial'&&$quantity!=='1.00')throw new InvalidArgumentException('«'.$product['name'].'» se controla por número de serie: produce una unidad por orden.');
    $name=(int)$product['id']===(int)$order['product_id']&&$order['lot_name']!==null&&$order['lot_name']!==''?$order['lot_name']:$order['name'];
    $lot=trackingLot($db,$product,['name'=>$name,'expiration_date'=>(int)$product['id']===(int)$order['product_id']?$order['expiration_date']:null],true);
    if($product['expiration_enabled']&&!$lot['expiration_date'])throw new InvalidArgumentException('Indica el vencimiento del lote producido de «'.$product['name'].'».');
    if($product['tracking_mode']==='serial'){
        $q=$db->prepare("SELECT COALESCE(SUM(s.quantity),0) FROM inventory_lot_stock s JOIN inventory_locations l ON l.id=s.location_id WHERE s.lot_id=? AND l.location_type='internal'");
        $q->execute([$lot['id']]);
        if(bccomp((string)$q->fetchColumn(),'0',2)>0)throw new InvalidArgumentException('La serie «'.$lot['name'].'» ya está en existencias. Indica otro número de serie.');
    }
    return $lot;
}

/**
 * Consumes what was really used and adds what was really produced, all or nothing.
 * The difference against the plan is the waste (merma). Components with lots or serials
 * use the reserved lots first and then expiration order (FEFO). Consumables add their cost
 * but do not move stock. Byproducts take their share of the cost; the main product keeps
 * the rest. Producing less than planned can leave a confirmed order for the remainder.
 */
function finishProductionOrder(PDO $db,int $id,?int $version,array $input=[]): array
{
    workflowBegin($db);
    try{
        $order=productionOrderLock($db,$id,$version,['confirmed']);
        $locations=productionRequireLocations($db,$order);$from=(int)$order['component_location_id'];$to=(int)$order['finished_location_id'];
        $lines=productionOrderRows($db,'production_order_lines',$id);$byproducts=productionOrderRows($db,'production_order_byproducts',$id);
        if(!$lines)throw new InvalidArgumentException('La orden no tiene componentes para consumir.');
        [$produced,$consumed,$byproduced,$backorder]=productionFinishInput($order,$lines,$byproducts,$input);
        $products=productionRequireProducts($db,(int)$order['product_id'],$lines,$byproducts);
        $virtual=productionLocation($db);
        $operation=(int)($order['consume_operation_id']??0);
        if($operation){
            $q=$db->prepare('SELECT status FROM inventory_operations WHERE id=? FOR UPDATE');$q->execute([$operation]);
            if($q->fetchColumn()==='done')$operation=0;
        }
        // The reserved lots are taken first; the reservation itself is released here.
        $reservedLots=[];
        if($operation){
            $q=$db->prepare('SELECT l.product_id,a.lot_id,a.quantity FROM inventory_lot_lines a JOIN inventory_operation_lines l ON l.id=a.line_id WHERE l.operation_id=? ORDER BY a.id');$q->execute([$operation]);
            foreach($q->fetchAll() as $row)$reservedLots[(int)$row['product_id']][(int)$row['lot_id']]=bcadd($reservedLots[(int)$row['product_id']][(int)$row['lot_id']]??'0',(string)$row['quantity'],2);
            productionClearOperation($db,$operation);
        }
        $consumption=[];$cost='0.0000';$missing=[];
        foreach($lines as $line){
            $product=$products[(int)$line['product_id']];$needed=$consumed[(int)$line['id']];
            $cost=bcadd($cost,bcmul($needed,(string)$product['cost_price'],4),4);
            $db->prepare('UPDATE production_order_lines SET consumed_quantity=?,unit_cost=? WHERE id=?')->execute([$needed,$product['cost_price'],$line['id']]);
            if($product['consumable']||bccomp($needed,'0',2)===0)continue;
            if($product['tracking_mode']==='serial'&&bccomp($needed,bcadd($needed,'0',0),2)!==0)throw new InvalidArgumentException('«'.$product['name'].'» se controla por número de serie: consume cantidades enteras.');
            $db->prepare('INSERT INTO inventory_stock(product_id,location_id) VALUES(?,?) ON DUPLICATE KEY UPDATE product_id=VALUES(product_id)')->execute([$product['id'],$from]);
            $onHand=inventoryAdjustmentTheoretical($db,(int)$product['id'],null,$from,true);
            $available=bcsub($onHand,inventoryReserved($db,(int)$product['id'],$from,$operation?:null),2);
            if(bccomp($available,$needed,2)<0){$missing[]='«'.$product['name'].'»: se necesitan '.$needed.' y hay '.(bccomp($available,'0',2)>0?$available:'0.00').' disponibles';continue;}
            $lots=[];
            if($product['tracking_mode']!=='none'){
                $remaining=$needed;$candidates=[];
                foreach(trackingAvailableLots($db,$product,$from,$operation) as $lot)$candidates[(int)$lot['id']]=$lot['available'];
                $ordered=array_keys($reservedLots[(int)$product['id']]??[]);
                foreach(array_keys($candidates) as $lot)if(!in_array($lot,$ordered,true))$ordered[]=$lot;
                foreach($ordered as $lot){
                    if(bccomp($remaining,'0',2)<=0)break;
                    $free=$candidates[$lot]??'0.00';if(bccomp($free,'0',2)<=0)continue;
                    $take=bccomp($free,$remaining,2)<0?$free:$remaining;
                    $lots[]=[$lot,$take];$remaining=bcsub($remaining,$take,2);
                }
                if(bccomp($remaining,'0',2)>0){$missing[]='«'.$product['name'].'»: faltan '.$remaining.' con lote o serie identificado';continue;}
            }
            $consumption[]=['product_id'=>(int)$product['id'],'quantity'=>$needed,'demand'=>bcadd((string)$line['quantity'],'0',2),'lots'=>$lots];
        }
        if($missing)throw new InvalidArgumentException('No hay suficientes componentes en la ubicación de consumo. '.implode('; ',$missing).'.');

        // Cost split: each byproduct takes its share, the main product keeps the rest.
        $shareCost=[];$main=$cost;
        foreach($byproducts as $line){
            $quantity=$byproduced[(int)$line['id']];$part='0.0000';
            if(bccomp($quantity,'0',2)>0&&bccomp((string)$line['cost_share'],'0',2)>0)$part=bcdiv(bcmul($cost,(string)$line['cost_share'],6),'100',6);
            $shareCost[(int)$line['id']]=$part;$main=bcsub($main,$part,6);
        }
        $outputs=[['product_id'=>(int)$order['product_id'],'quantity'=>$produced,'lots'=>[]]];$lotId=null;
        $finished=$products[(int)$order['product_id']];
        if($finished['tracking_mode']!=='none'){$lot=productionOutputLot($db,$finished,$order,$produced);$lotId=(int)$lot['id'];$outputs[0]['lots'][]=[$lotId,$produced];}
        foreach($byproducts as $line){
            $quantity=$byproduced[(int)$line['id']];$product=$products[(int)$line['product_id']];
            $unit=bccomp($quantity,'0',2)>0?productionRound(bcdiv($shareCost[(int)$line['id']],$quantity,6)):null;
            $db->prepare('UPDATE production_order_byproducts SET produced_quantity=?,unit_cost=? WHERE id=?')->execute([$quantity,$unit,$line['id']]);
            if(bccomp($quantity,'0',2)===0)continue;
            $move=['product_id'=>(int)$product['id'],'quantity'=>$quantity,'demand'=>bcadd((string)$line['quantity'],'0',2),'lots'=>[]];
            if($product['tracking_mode']!=='none')$move['lots'][]=[(int)productionOutputLot($db,$product,$order,$quantity)['id'],$quantity];
            $outputs[]=$move;
            if(bccomp($shareCost[(int)$line['id']],'0',4)>0)$db->prepare('UPDATE inventory_products SET cost_price=? WHERE id=?')->execute([$unit,$product['id']]);
        }

        if($consumption){
            if(!$operation){
                $db->prepare("INSERT INTO inventory_operations(name,operation_type,scheduled_date,source_location_id,destination_location_id,source_warehouse_id,notes,status,production_order_id) VALUES(?,'production',?,?,?,?,?,'ready',?)")
                    ->execute([$order['name'].'-C',$order['scheduled_date'],$from,$virtual,$locations['component_location_id']['warehouse_id'],'Consumo de componentes de la orden de producción '.$order['name'],$id]);
                $operation=(int)$db->lastInsertId();
            }
            productionMoveLines($db,$operation,$from,$virtual,$consumption);
            $db->prepare("UPDATE inventory_operations SET status='done',version=version+1 WHERE id=?")->execute([$operation]);
            $db->prepare('UPDATE production_orders SET consume_operation_id=? WHERE id=?')->execute([$operation,$id]);
        }elseif($operation){
            $db->prepare('UPDATE production_orders SET consume_operation_id=NULL WHERE id=?')->execute([$id]);
            $db->prepare('DELETE FROM inventory_operations WHERE id=?')->execute([$operation]);
        }
        $db->prepare("INSERT INTO inventory_operations(name,operation_type,scheduled_date,source_location_id,destination_location_id,destination_warehouse_id,notes,status,production_order_id) VALUES(?,'production',?,?,?,?,?,'done',?)")
            ->execute([$order['name'].'-P',$order['scheduled_date'],$virtual,$to,$locations['finished_location_id']['warehouse_id'],'Producto terminado de la orden de producción '.$order['name'],$id]);
        productionMoveLines($db,(int)$db->lastInsertId(),$virtual,$to,$outputs);

        $total=productionRound($cost);$unit=productionRound(bcdiv($main,$produced,6));
        // The finished product keeps the last real cost, like a purchase receipt does.
        if(bccomp($main,'0',4)>0)$db->prepare('UPDATE inventory_products SET cost_price=? WHERE id=?')->execute([$unit,$finished['id']]);
        $db->prepare("UPDATE production_orders SET status='done',done_at=CURRENT_TIMESTAMP,produced_quantity=?,total_cost=?,unit_cost=?,lot_id=?,version=version+1 WHERE id=?")
            ->execute([$produced,$total,$unit,$lotId,$id]);

        $next=null;
        if($backorder){
            $rest=bcsub((string)$order['quantity'],$produced,2);
            $next=productionInsertOrder($db,[$order['bom_id'],$order['product_id'],$rest,$order['scheduled_date'],$from,$to,$order['lot_name'],$order['expiration_date'],$order['notes']],$id);
            $restLines=array_map(static fn($l)=>['product_id'=>(int)$l['product_id'],'quantity'=>max('0.01',productionScale((string)$l['quantity'],$rest,(string)$order['quantity']))],$lines);
            $restByproducts=array_map(static fn($l)=>['product_id'=>(int)$l['product_id'],'quantity'=>max('0.01',productionScale((string)$l['quantity'],$rest,(string)$order['quantity'])),'cost_share'=>(string)$l['cost_share']],$byproducts);
            productionWriteOrderLines($db,$next,$restLines,$restByproducts);
            $db->prepare("UPDATE production_orders SET status='confirmed',confirmed_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$next]);
            $q=$db->prepare('SELECT * FROM production_orders WHERE id=?');$q->execute([$next]);productionReserve($db,$q->fetch());
        }
        $db->commit();return ['total_cost'=>$total,'unit_cost'=>$unit,'produced'=>$produced,'backorder_id'=>$next];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
