<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-tracking.php';
require_once __DIR__.'/workflow-repository.php';

/*
 * Kits (listas de materiales tipo «Kit») y auxiliares compartidos de Producción.
 * Un kit es un producto consumible, por ejemplo un plato, que se arma al venderlo. Al validar
 * cualquier entrega (Ventas, Ventas Directas o Restaurante) se consumen sus ingredientes de la
 * misma ubicación con una operación 'production' realizada, enlazada a la entrega. La venta
 * nunca se bloquea: se descuenta lo disponible y lo que falta queda como faltante por revisar.
 * Las existencias nunca quedan negativas. Las devoluciones del plato no devuelven ingredientes.
 * Este archivo se carga desde la validación de entregas, así que solo depende del inventario.
 */

/** Round half up to two decimals. */
function productionRound(string $value): string
{
    return bcdiv(bcadd($value,bccomp($value,'0',6)<0?'-0.005':'0.005',6),'1',2);
}

/** $quantity × $numerator / $denominator, rounded to two decimals. */
function productionScale(string $quantity,string $numerator,string $denominator): string
{
    return bccomp($denominator,'0',2)>0?productionRound(bcdiv(bcmul($quantity,$numerator,6),$denominator,6)):'0.00';
}

/** The virtual counterpart of every production. Companies created after the migration get it on first use. */
function productionLocation(PDO $db): int
{
    $q=$db->query("SELECT id FROM inventory_locations WHERE system_key='production' AND location_type='inventory' AND company_id=COALESCE(@nexo_company_id,1) ORDER BY id LIMIT 1");
    $id=$q->fetchColumn();if($id)return (int)$id;
    $db->prepare("INSERT INTO inventory_locations(name,location_type,system_key) VALUES('Producción','inventory','production')")->execute();
    return (int)$db->lastInsertId();
}

/**
 * Inserts the stock lines of a 'production' operation (lines, balances, moves and lot
 * moves). The operation already exists. Every move: [product_id, quantity, demand?, lots[[lot,qty]]].
 */
function productionMoveLines(PDO $db,int $operation,int $source,int $destination,array $moves): void
{
    foreach(array_values($moves) as $position=>$move){
        $pid=(int)$move['product_id'];$quantity=$move['quantity'];
        $db->prepare('INSERT INTO inventory_operation_lines(operation_id,position,product_id,demand,quantity) VALUES(?,?,?,?,?)')->execute([$operation,$position,$pid,$move['demand']??$quantity,$quantity]);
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
}

/** Active kit of a product, if any. */
function productionKitFor(PDO $db,int $product): ?int
{
    $q=$db->prepare("SELECT id FROM production_boms WHERE product_id=? AND bom_type='kit' AND active=1 ORDER BY id LIMIT 1");$q->execute([$product]);
    $id=$q->fetchColumn();return $id===false?null:(int)$id;
}

/** A kit is sold, not stocked: its cost is the current cost of its ingredients. */
function productionKitRefreshCost(PDO $db,int $bom): void
{
    $q=$db->prepare('SELECT product_id,quantity FROM production_boms WHERE id=?');$q->execute([$bom]);$kit=$q->fetch();if(!$kit)return;
    $q=$db->prepare('SELECT l.quantity,p.cost_price FROM production_bom_lines l JOIN inventory_products p ON p.id=l.product_id WHERE l.bom_id=?');$q->execute([$bom]);
    $cost='0.000000';foreach($q->fetchAll() as $line)$cost=bcadd($cost,bcmul((string)$line['quantity'],(string)$line['cost_price'],6),6);
    if(bccomp($cost,'0',6)<=0||bccomp((string)$kit['quantity'],'0',2)<=0)return;
    $db->prepare('UPDATE inventory_products SET cost_price=? WHERE id=?')->execute([productionRound(bcdiv($cost,(string)$kit['quantity'],6)),$kit['product_id']]);
}

/**
 * Consumes the ingredients of the kits in a delivery being validated. Runs inside the
 * validation transaction, after the delivery moved its own lines. Ingredients come from the
 * delivery source, never below what other operations reserved; what is missing is recorded.
 */
function productionApplyKits(PDO $db,array $operation,array $lines,int $source): void
{
    $sold=[];
    foreach($lines as $line)if(bccomp((string)$line['quantity'],'0',2)>0)$sold[(int)$line['product_id']]=bcadd($sold[(int)$line['product_id']]??'0',(string)$line['quantity'],2);
    if(!$sold)return;
    try{
        $kits=$db->query("SELECT id,product_id,quantity FROM production_boms WHERE bom_type='kit' AND active=1 AND product_id IN (".implode(',',array_keys($sold)).') ORDER BY id')->fetchAll();
    }catch(PDOException $e){
        // Databases without the Production module installed keep validating deliveries as before.
        if(in_array((int)($e->errorInfo[1]??0),[1146,1054],true))return;
        throw $e;
    }
    if(!$kits)return;
    $needs=[];$used=[];
    foreach($kits as $kit){
        if(isset($used[(int)$kit['product_id']]))continue;$used[(int)$kit['product_id']]=(int)$kit['id'];
        $q=$db->prepare('SELECT product_id,quantity FROM production_bom_lines WHERE bom_id=? ORDER BY position,id');$q->execute([$kit['id']]);
        foreach($q->fetchAll() as $line)
            $needs[(int)$line['product_id']][]=['kit'=>(int)$kit['product_id'],'quantity'=>productionScale((string)$line['quantity'],$sold[(int)$kit['product_id']],(string)$kit['quantity'])];
    }
    ksort($needs,SORT_NUMERIC);
    $moves=[];$shortages=[];$today=trackingToday();
    foreach($needs as $component=>$parts){
        $product=trackingProduct($db,$component,true);
        $needed='0.00';foreach($parts as $part)$needed=bcadd($needed,$part['quantity'],2);
        if($product['product_type']!=='goods'||$product['consumable']||bccomp($needed,'0',2)<=0)continue;
        $db->prepare('INSERT INTO inventory_stock(product_id,location_id) VALUES(?,?) ON DUPLICATE KEY UPDATE product_id=VALUES(product_id)')->execute([$component,$source]);
        $q=$db->prepare('SELECT quantity FROM inventory_stock WHERE product_id=? AND location_id=? FOR UPDATE');$q->execute([$component,$source]);
        $available=bcsub(bcadd((string)$q->fetchColumn(),'0',2),inventoryReserved($db,$component,$source,(int)$operation['id']),2);
        $take=bccomp($available,'0',2)<=0?'0.00':(bccomp($available,$needed,2)<0?$available:$needed);
        $lots=[];
        if($product['tracking_mode']!=='none'&&bccomp($take,'0',2)>0){
            if($product['tracking_mode']==='serial')$take=bcadd($take,'0',0).'.00';
            $left=$take;
            foreach(trackingAvailableLots($db,$product,$source,(int)$operation['id']) as $lot){
                if(bccomp($left,'0',2)<=0)break;
                // Expired ingredients are not served.
                if(($lot['expiration_date']&&$lot['expiration_date']<$today)||($lot['removal_date']&&$lot['removal_date']<$today))continue;
                if(bccomp($lot['available'],'0',2)<=0)continue;
                $part=bccomp($lot['available'],$left,2)<0?$lot['available']:$left;
                $lots[]=[(int)$lot['id'],$part];$left=bcsub($left,$part,2);
            }
            $take=bcsub($take,$left,2);
        }
        if(bccomp($take,'0',2)>0)$moves[]=['product_id'=>$component,'quantity'=>$take,'demand'=>$needed,'lots'=>$lots];
        // What could not be taken is assigned to the dishes in order.
        $left=$take;
        foreach($parts as $part){
            $covered=bccomp($left,$part['quantity'],2)<0?$left:$part['quantity'];$left=bcsub($left,$covered,2);
            $short=bcsub($part['quantity'],$covered,2);
            if(bccomp($short,'0',2)>0)$shortages[]=[$part['kit'],$component,$short];
        }
    }
    if($moves){
        $db->prepare("INSERT INTO inventory_operations(name,operation_type,scheduled_date,source_location_id,destination_location_id,source_warehouse_id,notes,status,kit_origin_id) VALUES(?,'production',?,?,?,?,?,'done',?)")
            ->execute([mb_substr((string)$operation['name'],0,30).'-K',commerceToday(),$source,productionLocation($db),$operation['source_warehouse_id'],'Ingredientes de los kits entregados en '.$operation['name'],$operation['id']]);
        productionMoveLines($db,(int)$db->lastInsertId(),$source,productionLocation($db),$moves);
    }
    $insert=$db->prepare('INSERT INTO production_kit_shortages(operation_id,kit_product_id,product_id,location_id,quantity) VALUES(?,?,?,?,?)');
    foreach($shortages as [$kit,$component,$short])$insert->execute([$operation['id'],$kit,$component,$source,$short]);
    foreach($used as $bom)productionKitRefreshCost($db,$bom);
}

/* ---------- Faltantes de ingredientes ---------- */

function productionOpenShortages(PDO $db): int
{
    try{return (int)$db->query('SELECT COUNT(*) FROM production_kit_shortages WHERE resolved_at IS NULL')->fetchColumn();}
    catch(PDOException $e){if(in_array((int)($e->errorInfo[1]??0),[1146,1054],true))return 0;throw $e;}
}

function productionShortages(PDO $db,bool $resolved,int $limit,int $offset): array
{
    $q=$db->prepare("SELECT s.*,o.name AS operation_name,o.operation_type,k.name AS kit_name,p.name AS product_name,COALESCE(u.name,'Unidades') AS uom_name,l.name AS location_name,a.name AS resolved_name
        FROM production_kit_shortages s JOIN inventory_operations o ON o.id=s.operation_id JOIN inventory_products k ON k.id=s.kit_product_id JOIN inventory_products p ON p.id=s.product_id
        LEFT JOIN inventory_uoms u ON u.id=p.uom_id JOIN inventory_locations l ON l.id=s.location_id LEFT JOIN auth_users a ON a.id=s.resolved_by
        WHERE s.resolved_at IS ".($resolved?'NOT NULL':'NULL').' ORDER BY s.id DESC LIMIT '.$limit.' OFFSET '.$offset);
    $q->execute();return $q->fetchAll();
}

/** Marks shortages as reviewed, once corrected with an adjustment or a receipt. */
function resolveProductionShortages(PDO $db,array $ids,int $user): int
{
    $ids=array_values(array_unique(array_filter(array_map('intval',$ids))));
    if(!$ids)throw new InvalidArgumentException('Selecciona al menos un faltante.');
    if(count($ids)>200)throw new InvalidArgumentException('Revisa hasta 200 faltantes a la vez.');
    $q=$db->prepare('UPDATE production_kit_shortages SET resolved_at=CURRENT_TIMESTAMP,resolved_by=? WHERE resolved_at IS NULL AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
    $q->execute([$user,...$ids]);return $q->rowCount();
}
