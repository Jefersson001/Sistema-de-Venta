<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-repository.php';
require_once __DIR__.'/storage-repository.php';
require_once __DIR__.'/inventory-stock-repository.php';
require_once __DIR__.'/inventory-tracking.php';
require_once __DIR__.'/inventory-adjustments.php';

/*
 * Producción (etapa 1), al estilo de Fabricación de Odoo.
 * Una lista de materiales indica qué componentes y en qué cantidad se necesitan para
 * fabricar una cantidad del producto terminado. Una orden de producción escala esa lista,
 * y al terminarla consume los componentes y agrega el producto terminado en una sola
 * transacción, mediante dos operaciones 'production' realizadas contra la ubicación
 * virtual «Producción»: consumo (almacén → Producción) y producto (Producción → almacén).
 * El costo del producto terminado es la suma del costo de los componentes consumidos.
 */

function productionOrderStatuses(): array { return ['draft'=>'Borrador','confirmed'=>'Confirmada','done'=>'Terminada','cancel'=>'Cancelada']; }

/** The virtual counterpart of every production. Companies created after the migration get it on first use. */
function productionLocation(PDO $db): int
{
    $q=$db->query("SELECT id FROM inventory_locations WHERE system_key='production' AND location_type='inventory' AND company_id=COALESCE(@nexo_company_id,1) ORDER BY id LIMIT 1");
    $id=$q->fetchColumn();if($id)return (int)$id;
    $db->prepare("INSERT INTO inventory_locations(name,location_type,system_key) VALUES('Producción','inventory','production')")->execute();
    return (int)$db->lastInsertId();
}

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

/** Locks the products of the lines and the finished product, in id order, and checks their kind. */
function productionRequireProducts(PDO $db,int $finished,array $lines): array
{
    $products=trackingLockProducts($db,array_merge($lines,[['product_id'=>$finished]]));
    inventoryRequireConcreteProducts($db,array_merge($lines,[['product_id'=>$finished]]));
    $product=$products[$finished];
    if($product['product_type']!=='goods')throw new InvalidArgumentException('«'.$product['name'].'» es un servicio. Solo se fabrican bienes.');
    if($product['consumable'])throw new InvalidArgumentException('«'.$product['name'].'» es consumible y no lleva existencias. Cámbialo a almacenable para fabricarlo.');
    foreach($lines as $line){
        $component=$products[(int)$line['product_id']];
        if((int)$component['id']===$finished)throw new InvalidArgumentException('«'.$component['name'].'» no puede ser componente de sí mismo.');
        if($component['product_type']!=='goods')throw new InvalidArgumentException('«'.$component['name'].'» es un servicio y no puede consumirse como componente.');
    }
    return $products;
}

/* ---------- Listas de materiales ---------- */

function validateProductionBom(array $input,array $products): array
{
    $errors=[];
    $product=inventoryId($input['product_id']??null);$record=storageRecord($products,$product);
    if(!$record)$errors[]='Selecciona el producto que se fabrica.';
    elseif($record['consumable'])$errors[]='«'.$record['name'].'» es consumible. Solo se fabrican productos almacenables.';
    $quantity=productionPositive($input['quantity']??'');
    if($quantity===null)$errors[]='Indica cuánto rinde la lista: una cantidad mayor que cero, con hasta dos decimales.';
    $reference=productionText($input,'reference',64,'La referencia',$errors);
    $notes=productionText($input,'notes',5000,'Las notas',$errors);
    return [['product_id'=>$product,'quantity'=>$quantity??'','reference'=>$reference,'notes'=>$notes],$errors];
}

function productionBomLock(PDO $db,int $id,?int $version): array
{
    $q=$db->prepare('SELECT * FROM production_boms WHERE id=? FOR UPDATE');$q->execute([$id]);$current=$q->fetch();
    if(!$current)throw new InvalidArgumentException('La lista de materiales no existe.');
    if($db instanceof CompanyConnection&&(int)$current['company_id']!==$db->activeCompanyId())throw new InvalidArgumentException('Activa la empresa de la lista antes de modificarla.');
    if((int)$current['version']!==$version)throw new InvalidArgumentException('La lista cambió en otra ventana. Recarga antes de continuar.');
    return $current;
}

function saveProductionBom(PDO $db,array $data,?int $id,?int $version,array $lines): int
{
    if(!$lines)throw new InvalidArgumentException('Agrega al menos un componente a la lista de materiales.');
    workflowBegin($db);
    try{
        if($id)productionBomLock($db,$id,$version);
        productionRequireProducts($db,(int)$data['product_id'],$lines);
        if($id){
            $db->prepare('UPDATE production_boms SET product_id=?,reference=?,quantity=?,notes=?,version=version+1 WHERE id=?')
                ->execute([$data['product_id'],$data['reference'],$data['quantity'],$data['notes'],$id]);
        }else{
            $db->prepare('INSERT INTO production_boms(product_id,reference,quantity,notes) VALUES(?,?,?,?)')
                ->execute([$data['product_id'],$data['reference'],$data['quantity'],$data['notes']]);
            $id=(int)$db->lastInsertId();
        }
        $db->prepare('DELETE FROM production_bom_lines WHERE bom_id=?')->execute([$id]);
        $insert=$db->prepare('INSERT INTO production_bom_lines(bom_id,position,product_id,quantity) VALUES(?,?,?,?)');
        foreach(array_values($lines) as $position=>$line)$insert->execute([$id,$position,$line['product_id'],$line['quantity']]);
        $db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function toggleProductionBom(PDO $db,int $id,?int $version): bool
{
    workflowBegin($db);
    try{
        $current=productionBomLock($db,$id,$version);$active=!(int)$current['active'];
        $db->prepare('UPDATE production_boms SET active=?,version=version+1 WHERE id=?')->execute([(int)$active,$id]);
        $db->commit();return $active;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function loadProductionBom(PDO $db,int $id): ?array
{
    $q=$db->prepare("SELECT b.*,p.name AS product_name,COALESCE(u.name,'Unidades') AS uom_name FROM production_boms b JOIN inventory_products p ON p.id=b.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id WHERE b.id=?");
    $q->execute([$id]);$record=$q->fetch();if(!$record)return null;
    $q=$db->prepare("SELECT l.*,p.name AS product_name,p.cost_price,p.consumable,COALESCE(u.name,'Unidades') AS uom_name FROM production_bom_lines l JOIN inventory_products p ON p.id=l.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id WHERE l.bom_id=? ORDER BY l.position,l.id");
    $q->execute([$id]);$record['lines']=$q->fetchAll();
    $cost='0.0000';foreach($record['lines'] as $line)$cost=bcadd($cost,bcmul((string)$line['quantity'],(string)$line['cost_price'],4),4);
    $record['estimated_cost']=productionRound($cost);
    $record['estimated_unit_cost']=bccomp((string)$record['quantity'],'0',2)>0?productionRound(bcdiv($cost,(string)$record['quantity'],4)):'0.00';
    $q=$db->prepare('SELECT COUNT(*) FROM production_orders WHERE bom_id=?');$q->execute([$id]);$record['order_count']=(int)$q->fetchColumn();
    return $record;
}

/** Active lists of the company, for the order form. */
function productionActiveBoms(PDO $db,?int $include=null): array
{
    $q=$db->prepare("SELECT b.id,b.product_id,b.reference,b.quantity,b.active,p.name AS product_name FROM production_boms b JOIN inventory_products p ON p.id=b.product_id WHERE b.active=1 OR b.id=? ORDER BY p.name,b.reference,b.id");
    $q->execute([$include??0]);return $q->fetchAll();
}

function productionBomLabel(array $bom): string
{
    return $bom['product_name'].($bom['reference']!==''?' · '.$bom['reference']:'').' (rinde '.$bom['quantity'].')';
}

/** Round half up to two decimals. */
function productionRound(string $value): string
{
    return bcdiv(bcadd($value,bccomp($value,'0',6)<0?'-0.005':'0.005',6),'1',2);
}

/** Components of a list scaled to the quantity to produce. */
function productionScaleBom(PDO $db,int $bom,string $quantity): array
{
    $q=$db->prepare('SELECT quantity FROM production_boms WHERE id=?');$q->execute([$bom]);$yield=$q->fetchColumn();
    if($yield===false)throw new InvalidArgumentException('La lista de materiales no está disponible.');
    $q=$db->prepare('SELECT product_id,quantity FROM production_bom_lines WHERE bom_id=? ORDER BY position,id');$q->execute([$bom]);$lines=[];
    foreach($q->fetchAll() as $line){
        $scaled=productionRound(bcdiv(bcmul((string)$line['quantity'],$quantity,6),(string)$yield,6));
        if(bccomp($scaled,'0',2)<=0)$scaled='0.01';
        $lines[]=['product_id'=>(int)$line['product_id'],'quantity'=>$scaled];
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

/**
 * Saves a draft order. With $fromBom the components are taken again from the list,
 * scaled to the quantity; otherwise the submitted lines are kept (they may be edited).
 */
function saveProductionOrder(PDO $db,array $data,?int $id,?int $version,array $lines,bool $fromBom=false): int
{
    workflowBegin($db);
    try{
        if($id)productionOrderLock($db,$id,$version);
        productionRequireLocations($db,$data);
        if($data['bom_id']){
            $q=$db->prepare('SELECT product_id,active FROM production_boms WHERE id=?');$q->execute([$data['bom_id']]);$bom=$q->fetch();
            if(!$bom||(int)$bom['product_id']!==(int)$data['product_id'])throw new InvalidArgumentException('La lista de materiales corresponde a otro producto.');
            if($fromBom||!$lines)$lines=productionScaleBom($db,(int)$data['bom_id'],(string)$data['quantity']);
        }
        if(!$lines)throw new InvalidArgumentException('Selecciona una lista de materiales o agrega los componentes a consumir.');
        productionRequireProducts($db,(int)$data['product_id'],$lines);
        $values=[$data['bom_id'],$data['product_id'],$data['quantity'],$data['scheduled_date'],$data['component_location_id'],$data['finished_location_id'],$data['lot_name'],$data['expiration_date'],$data['notes']];
        if($id){
            $db->prepare('UPDATE production_orders SET bom_id=?,product_id=?,quantity=?,scheduled_date=?,component_location_id=?,finished_location_id=?,lot_name=?,expiration_date=?,notes=?,version=version+1 WHERE id=?')
                ->execute([...$values,$id]);
        }else{
            $db->prepare('INSERT INTO production_orders(bom_id,product_id,quantity,scheduled_date,component_location_id,finished_location_id,lot_name,expiration_date,notes) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute($values);
            $id=(int)$db->lastInsertId();
            $db->prepare('UPDATE production_orders SET name=? WHERE id=?')->execute(['PRD/'.str_pad((string)$id,5,'0',STR_PAD_LEFT),$id]);
        }
        $db->prepare('DELETE FROM production_order_lines WHERE order_id=?')->execute([$id]);
        $insert=$db->prepare('INSERT INTO production_order_lines(order_id,position,product_id,quantity) VALUES(?,?,?,?)');
        foreach(array_values($lines) as $position=>$line)$insert->execute([$id,$position,$line['product_id'],$line['quantity']]);
        $db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

/** Free quantity of a product at an internal location: on hand minus reservations of ready operations. */
function productionAvailable(PDO $db,int $product,int $location): string
{
    $q=$db->prepare('SELECT quantity FROM inventory_stock WHERE product_id=? AND location_id=?');$q->execute([$product,$location]);
    $onHand=bcadd((string)($q->fetchColumn()?:'0'),'0',2);
    $q=$db->prepare('SELECT COALESCE(SUM(quantity),0) FROM inventory_reservations WHERE product_id=? AND location_id=?');$q->execute([$product,$location]);
    return bcsub($onHand,bcadd((string)$q->fetchColumn(),'0',2),2);
}

function loadProductionOrder(PDO $db,int $id): ?array
{
    $q=$db->prepare("SELECT o.*,p.name AS product_name,p.tracking_mode,p.expiration_enabled,COALESCE(u.name,'Unidades') AS uom_name,t.name AS produced_lot
        FROM production_orders o JOIN inventory_products p ON p.id=o.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id LEFT JOIN inventory_lots t ON t.id=o.lot_id WHERE o.id=?");
    $q->execute([$id]);$record=$q->fetch();if(!$record)return null;
    $q=$db->prepare("SELECT l.*,p.name AS product_name,p.consumable,p.tracking_mode,p.cost_price,COALESCE(u.name,'Unidades') AS uom_name FROM production_order_lines l JOIN inventory_products p ON p.id=l.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id WHERE l.order_id=? ORDER BY l.position,l.id");
    $q->execute([$id]);$record['lines']=$q->fetchAll();
    $open=in_array($record['status'],['draft','confirmed'],true);$cost='0.0000';$record['missing']=0;
    foreach($record['lines'] as &$line){
        $unit=$open?(string)$line['cost_price']:(string)($line['unit_cost']??'0');
        $cost=bcadd($cost,bcmul((string)($open?$line['quantity']:($line['consumed_quantity']??$line['quantity'])),$unit,4),4);
        $line['available']=$open&&!$line['consumable']?productionAvailable($db,(int)$line['product_id'],(int)$record['component_location_id']):null;
        if($line['available']!==null&&bccomp($line['available'],(string)$line['quantity'],2)<0)$record['missing']++;
    }unset($line);
    $record['estimated_cost']=productionRound($cost);
    $q=$db->prepare('SELECT id,name FROM inventory_operations WHERE production_order_id=? ORDER BY id');$q->execute([$id]);$record['operations']=$q->fetchAll();
    return $record;
}

function confirmProductionOrder(PDO $db,int $id,?int $version): void
{
    workflowBegin($db);
    try{
        $order=productionOrderLock($db,$id,$version);
        productionRequireLocations($db,$order);
        $q=$db->prepare('SELECT product_id,quantity FROM production_order_lines WHERE order_id=?');$q->execute([$id]);$lines=$q->fetchAll();
        if(!$lines)throw new InvalidArgumentException('Agrega al menos un componente antes de confirmar la orden.');
        productionRequireProducts($db,(int)$order['product_id'],$lines);
        $db->prepare("UPDATE production_orders SET status='confirmed',confirmed_at=CURRENT_TIMESTAMP,version=version+1 WHERE id=?")->execute([$id]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

/** A confirmed order goes back to draft to correct it. Nothing was moved yet. */
function resetProductionOrder(PDO $db,int $id,?int $version): void
{
    workflowBegin($db);
    try{
        $order=productionOrderLock($db,$id,$version,['draft','confirmed']);
        if($order['status']==='draft')throw new InvalidArgumentException('La orden ya está en borrador.');
        $db->prepare("UPDATE production_orders SET status='draft',confirmed_at=NULL,version=version+1 WHERE id=?")->execute([$id]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function cancelProductionOrder(PDO $db,int $id,?int $version): void
{
    workflowBegin($db);
    try{
        productionOrderLock($db,$id,$version,['draft','confirmed']);
        $db->prepare("UPDATE production_orders SET status='cancel',version=version+1 WHERE id=?")->execute([$id]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

/** Inserts one done 'production' operation with its lines, stock, moves and lot moves. */
function productionInsertOperation(PDO $db,array $order,string $suffix,int $source,int $destination,?int $sourceWarehouse,?int $destinationWarehouse,string $notes,array $moves): int
{
    $db->prepare("INSERT INTO inventory_operations(name,operation_type,scheduled_date,source_location_id,destination_location_id,source_warehouse_id,destination_warehouse_id,notes,status,production_order_id) VALUES(?,'production',?,?,?,?,?,?,'done',?)")
        ->execute([$order['name'].$suffix,$order['scheduled_date'],$source,$destination,$sourceWarehouse,$destinationWarehouse,$notes,$order['id']]);
    $operation=(int)$db->lastInsertId();
    foreach(array_values($moves) as $position=>$move){
        $pid=(int)$move['product_id'];$quantity=$move['quantity'];
        $db->prepare('INSERT INTO inventory_operation_lines(operation_id,position,product_id,demand,quantity) VALUES(?,?,?,?,?)')->execute([$operation,$position,$pid,$quantity,$quantity]);
        $lineId=(int)$db->lastInsertId();
        foreach([$source=>bcsub('0',$quantity,2),$destination=>$quantity] as $where=>$change){
            $db->prepare('INSERT INTO inventory_stock(product_id,location_id) VALUES(?,?) ON DUPLICATE KEY UPDATE product_id=VALUES(product_id)')->execute([$pid,$where]);
            $db->prepare('UPDATE inventory_stock SET quantity=quantity+? WHERE product_id=? AND location_id=?')->execute([$change,$pid,$where]);
            $db->prepare('INSERT INTO inventory_stock_moves(operation_id,line_id,product_id,location_id,quantity) VALUES(?,?,?,?,?)')->execute([$operation,$lineId,$pid,$where,$change]);
        }
        foreach($move['lots'] as [$lot,$amount]){
            $db->prepare('INSERT INTO inventory_lot_lines(line_id,lot_id,quantity) VALUES(?,?,?)')->execute([$lineId,$lot,$amount]);
            trackingMove($db,$lot,$pid,$source,bcsub('0',$amount,2),$operation,$lineId,'movement');
            trackingMove($db,$lot,$pid,$destination,$amount,$operation,$lineId,'movement');
        }
    }
    return $operation;
}

/**
 * Consumes the components and adds the finished product, all or nothing.
 * Components with lots or serials are taken by expiration order (FEFO).
 * Consumable components add their cost but do not move stock.
 */
function finishProductionOrder(PDO $db,int $id,?int $version): array
{
    workflowBegin($db);
    try{
        $order=productionOrderLock($db,$id,$version,['confirmed']);
        $locations=productionRequireLocations($db,$order);$from=(int)$order['component_location_id'];$to=(int)$order['finished_location_id'];
        $q=$db->prepare('SELECT * FROM production_order_lines WHERE order_id=? ORDER BY position,id');$q->execute([$id]);$lines=$q->fetchAll();
        if(!$lines)throw new InvalidArgumentException('La orden no tiene componentes para consumir.');
        $products=productionRequireProducts($db,(int)$order['product_id'],$lines);
        $virtual=productionLocation($db);
        $consumption=[];$cost='0.0000';$missing=[];
        foreach($lines as $line){
            $product=$products[(int)$line['product_id']];$needed=bcadd((string)$line['quantity'],'0',2);
            $cost=bcadd($cost,bcmul($needed,(string)$product['cost_price'],4),4);
            $db->prepare('UPDATE production_order_lines SET consumed_quantity=?,unit_cost=? WHERE id=?')->execute([$needed,$product['cost_price'],$line['id']]);
            if($product['consumable'])continue;
            if($product['tracking_mode']==='serial'&&bccomp($needed,bcadd($needed,'0',0),2)!==0)throw new InvalidArgumentException('«'.$product['name'].'» se controla por número de serie: consume cantidades enteras.');
            $db->prepare('INSERT INTO inventory_stock(product_id,location_id) VALUES(?,?) ON DUPLICATE KEY UPDATE product_id=VALUES(product_id)')->execute([$product['id'],$from]);
            $onHand=inventoryAdjustmentTheoretical($db,(int)$product['id'],null,$from,true);
            $available=bcsub($onHand,inventoryReserved($db,(int)$product['id'],$from),2);
            if(bccomp($available,$needed,2)<0){$missing[]='«'.$product['name'].'»: se necesitan '.$needed.' y hay '.(bccomp($available,'0',2)>0?$available:'0.00').' disponibles';continue;}
            $lots=[];
            if($product['tracking_mode']!=='none'){
                $remaining=$needed;
                foreach(trackingAvailableLots($db,$product,$from,0) as $lot){
                    if(bccomp($remaining,'0',2)<=0)break;
                    if(bccomp($lot['available'],'0',2)<=0)continue;
                    $take=bccomp($lot['available'],$remaining,2)<0?$lot['available']:$remaining;
                    $lots[]=[(int)$lot['id'],$take];$remaining=bcsub($remaining,$take,2);
                }
                if(bccomp($remaining,'0',2)>0){$missing[]='«'.$product['name'].'»: faltan '.$remaining.' con lote o serie identificado';continue;}
            }
            $consumption[]=['product_id'=>(int)$product['id'],'quantity'=>$needed,'lots'=>$lots];
        }
        if($missing)throw new InvalidArgumentException('No hay suficientes componentes en la ubicación de consumo. '.implode('; ',$missing).'.');

        $finished=$products[(int)$order['product_id']];$quantity=bcadd((string)$order['quantity'],'0',2);$lots=[];$lot=null;
        if($finished['tracking_mode']!=='none'){
            if($finished['tracking_mode']==='serial'&&$quantity!=='1.00')throw new InvalidArgumentException('«'.$finished['name'].'» se controla por número de serie: produce una unidad por orden.');
            $name=$order['lot_name']!==null&&$order['lot_name']!==''?$order['lot_name']:$order['name'];
            $lot=trackingLot($db,$finished,['name'=>$name,'expiration_date'=>$order['expiration_date']],true);
            if($finished['expiration_enabled']&&!$lot['expiration_date'])throw new InvalidArgumentException('Indica el vencimiento del lote producido.');
            if($finished['tracking_mode']==='serial'){
                $q=$db->prepare("SELECT COALESCE(SUM(s.quantity),0) FROM inventory_lot_stock s JOIN inventory_locations l ON l.id=s.location_id WHERE s.lot_id=? AND l.location_type='internal'");
                $q->execute([$lot['id']]);
                if(bccomp((string)$q->fetchColumn(),'0',2)>0)throw new InvalidArgumentException('La serie «'.$lot['name'].'» ya está en existencias. Indica otro número de serie.');
            }
            $lots[]=[(int)$lot['id'],$quantity];
        }

        if($consumption)productionInsertOperation($db,$order,'-C',$from,$virtual,(int)$locations['component_location_id']['warehouse_id'],null,'Consumo de componentes de la orden de producción '.$order['name'],$consumption);
        productionInsertOperation($db,$order,'-P',$virtual,$to,null,(int)$locations['finished_location_id']['warehouse_id'],'Producto terminado de la orden de producción '.$order['name'],
            [['product_id'=>(int)$finished['id'],'quantity'=>$quantity,'lots'=>$lots]]);

        $total=productionRound($cost);$unit=productionRound(bcdiv($cost,$quantity,4));
        // The finished product keeps the last real cost, like a purchase receipt does.
        if(bccomp($total,'0',2)>0)$db->prepare('UPDATE inventory_products SET cost_price=? WHERE id=?')->execute([$unit,$finished['id']]);
        $db->prepare("UPDATE production_orders SET status='done',done_at=CURRENT_TIMESTAMP,total_cost=?,unit_cost=?,lot_id=?,version=version+1 WHERE id=?")
            ->execute([$total,$unit,$lot['id']??null,$id]);
        $db->commit();return ['total_cost'=>$total,'unit_cost'=>$unit];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
