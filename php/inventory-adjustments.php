<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-repository.php';
require_once __DIR__.'/storage-repository.php';
require_once __DIR__.'/inventory-stock-repository.php';
require_once __DIR__.'/inventory-tracking.php';

/*
 * Ajuste de inventario (conteo físico), al estilo del «Inventario físico» de Odoo.
 * El usuario registra la cantidad contada por producto (y por lote o serie) en una
 * ubicación interna. Al aplicar, la diferencia contra la existencia real de ese momento
 * se mueve desde o hacia la ubicación virtual «Pérdidas de inventario», mediante
 * operaciones 'adjustment' realizadas que conservan el historial y la trazabilidad.
 */

function inventoryAdjustmentStatuses(): array { return ['draft'=>'Borrador','done'=>'Aplicado','cancel'=>'Cancelado']; }

/** The virtual counterpart of every adjustment. Companies created after the migration get it on first use. */
function inventoryLossLocation(PDO $db): int
{
    $q=$db->query("SELECT id FROM inventory_locations WHERE system_key='inventory_loss' AND location_type='inventory' AND company_id=COALESCE(@nexo_company_id,1) ORDER BY id LIMIT 1");
    $id=$q->fetchColumn();if($id)return (int)$id;
    $db->prepare("INSERT INTO inventory_locations(name,location_type,system_key) VALUES('Pérdidas de inventario','inventory','inventory_loss')")->execute();
    return (int)$db->lastInsertId();
}

function inventoryAdjustmentLocations(array $storage): array
{
    $rows=[];
    foreach($storage['locations'] as $location){
        if(($location['location_type']??'')!=='internal'||!$location['warehouse_id'])continue;
        $rows[]=['id'=>(int)$location['id'],'label'=>storageLabel($storage,(int)$location['warehouse_id'],(int)$location['id']),'warehouse_id'=>(int)$location['warehouse_id']];
    }
    usort($rows,static fn($a,$b)=>strcmp($a['label'],$b['label']));return $rows;
}

function validateInventoryAdjustment(array $input,array $locations): array
{
    $errors=[];
    $location=inventoryId($input['location_id']??null);
    if(!storageRecord($locations,$location))$errors[]='Selecciona la ubicación interna que vas a contar.';
    $date=is_string($input['adjustment_date']??null)?$input['adjustment_date']:'';
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if(!$parsed||$parsed->format('Y-m-d')!==$date||$date<'1000-01-01'||$date>'9999-12-31')$errors[]='Selecciona una fecha de conteo válida.';
    $reason=is_string($input['reason']??null)?trim($input['reason']):'';
    if(mb_strlen($reason)>160)$errors[]='El motivo admite hasta 160 caracteres.';
    $notes=is_string($input['notes']??null)?trim($input['notes']):'';
    if(mb_strlen($notes)>5000)$errors[]='Las notas admiten hasta 5000 caracteres.';
    return [['location_id'=>$location,'adjustment_date'=>$date,'reason'=>$reason,'notes'=>$notes],$errors];
}

function validateInventoryAdjustmentLines(mixed $input,array $products): array
{
    if($input===null||$input==='')$input=[];
    if(!is_array($input)||count($input)>500)return [[],['El ajuste admite hasta 500 líneas.']];
    $lines=[];$errors=[];
    foreach(array_values($input) as $index=>$raw){
        if(!is_array($raw)){$errors[]='Línea no válida.';continue;}
        if(($raw['product_id']??'')==='')continue;
        $number='Línea '.($index+1).': ';
        $product=inventoryId($raw['product_id']);$record=storageRecord($products,$product);
        if(!$record)$errors[]=$number.'selecciona un producto almacenable.';
        $countedRaw=is_string($raw['counted_quantity']??null)?trim($raw['counted_quantity']):'';
        $counted=$countedRaw===''?null:inventoryQuantity($countedRaw);
        if($countedRaw!==''&&$counted===null)$errors[]=$number.'la cantidad contada debe ser no negativa, con hasta dos decimales.';
        $lotName=is_string($raw['lot_name']??null)?trim($raw['lot_name']):'';
        $expiration=is_string($raw['expiration_date']??null)?trim($raw['expiration_date']):'';
        try{$expiration=trackingDate($expiration);}catch(InvalidArgumentException $e){$errors[]=$number.$e->getMessage();$expiration=null;}
        $mode=$record['tracking_mode']??'none';
        if($record&&$mode==='none'&&$lotName!=='')$errors[]=$number.'«'.$record['name'].'» no usa lotes ni series.';
        if($record&&$mode!=='none'&&$lotName==='')$errors[]=$number.'indica el lote o número de serie contado de «'.$record['name'].'».';
        if($lotName!==''&&(mb_strlen($lotName)>100||preg_match('/[\x00-\x1F\x7F]/u',$lotName)))$errors[]=$number.'el lote o serie admite hasta 100 caracteres, sin saltos de línea.';
        if($record&&$mode==='serial'&&$counted!==null&&!in_array($counted,['0.00','1.00'],true))$errors[]=$number.'un número de serie solo puede contarse como 0 o 1.';
        $lines[]=['product_id'=>$product,'lot_name'=>$mode==='none'?null:$lotName,'expiration_date'=>$mode==='none'?null:$expiration,
            'counted_quantity'=>$counted,'counted_input'=>$countedRaw];
    }
    $seen=[];
    foreach($lines as $index=>$line){
        $key=$line['product_id'].'|'.($line['lot_name']??'');
        if(isset($seen[$key])){$errors[]='Línea '.($index+1).': el producto'.($line['lot_name']!==null?' y lote':'').' ya está en otra línea del ajuste.';continue;}
        $seen[$key]=true;
    }
    return [$lines,$errors];
}

/** Stock the system expects at the location, for a product or for one of its lots. */
function inventoryAdjustmentTheoretical(PDO $db,int $product,?int $lot,int $location,bool $lock=false): string
{
    if($lot){$q=$db->prepare('SELECT quantity FROM inventory_lot_stock WHERE lot_id=? AND location_id=?'.($lock?' FOR UPDATE':''));$q->execute([$lot,$location]);}
    else{$q=$db->prepare('SELECT quantity FROM inventory_stock WHERE product_id=? AND location_id=?'.($lock?' FOR UPDATE':''));$q->execute([$product,$location]);}
    $value=$q->fetchColumn();return $value===false?'0.00':bcadd((string)$value,'0',2);
}

function inventoryAdjustmentFindLot(PDO $db,int $product,?string $name): ?array
{
    if($name===null||$name==='')return null;
    $q=$db->prepare('SELECT * FROM inventory_lots WHERE product_id=? AND name=?');$q->execute([$product,$name]);return $q->fetch()?:null;
}

function inventoryAdjustmentLock(PDO $db,int $id,?int $version,bool $draft=true): array
{
    $q=$db->prepare('SELECT * FROM inventory_adjustments WHERE id=? FOR UPDATE');$q->execute([$id]);$current=$q->fetch();
    if(!$current)throw new InvalidArgumentException('El ajuste no existe.');
    if($db instanceof CompanyConnection&&(int)$current['company_id']!==$db->activeCompanyId())throw new InvalidArgumentException('Activa la empresa del ajuste antes de modificarlo.');
    if((int)$current['version']!==$version)throw new InvalidArgumentException('El ajuste cambió en otra ventana. Recarga antes de continuar.');
    if($draft&&$current['status']!=='draft')throw new InvalidArgumentException($current['status']==='done'?'El ajuste ya fue aplicado y no admite cambios.':'El ajuste está cancelado.');
    return $current;
}

function inventoryAdjustmentRequireProducts(PDO $db,array $lines): array
{
    if(!$lines)return [];
    $products=trackingLockProducts($db,$lines);
    inventoryRequireConcreteProducts($db,$lines);
    foreach($products as $product){
        if($product['product_type']!=='goods')throw new InvalidArgumentException('«'.$product['name'].'» es un servicio y no tiene existencias.');
        if($product['consumable'])throw new InvalidArgumentException('«'.$product['name'].'» es consumible y no lleva control de existencias.');
    }
    return $products;
}

function saveInventoryAdjustment(PDO $db,array $data,?int $id,?int $version,array $lines): int
{
    workflowBegin($db);
    try{
        $location=$db->prepare("SELECT id FROM inventory_locations WHERE id=? AND location_type='internal'");$location->execute([$data['location_id']]);
        if(!$location->fetchColumn())throw new InvalidArgumentException('Selecciona una ubicación interna de la empresa activa.');
        if($id){
            inventoryAdjustmentLock($db,$id,$version);
            $db->prepare('UPDATE inventory_adjustments SET location_id=?,adjustment_date=?,reason=?,notes=?,version=version+1 WHERE id=?')
                ->execute([$data['location_id'],$data['adjustment_date'],$data['reason'],$data['notes'],$id]);
        }else{
            $db->prepare('INSERT INTO inventory_adjustments(location_id,adjustment_date,reason,notes) VALUES(?,?,?,?)')
                ->execute([$data['location_id'],$data['adjustment_date'],$data['reason'],$data['notes']]);
            $id=(int)$db->lastInsertId();
            $db->prepare('UPDATE inventory_adjustments SET name=? WHERE id=?')->execute(['AJU/'.str_pad((string)$id,5,'0',STR_PAD_LEFT),$id]);
        }
        $products=inventoryAdjustmentRequireProducts($db,$lines);
        $db->prepare('DELETE FROM inventory_adjustment_lines WHERE adjustment_id=?')->execute([$id]);
        $insert=$db->prepare('INSERT INTO inventory_adjustment_lines(adjustment_id,position,product_id,lot_id,lot_name,expiration_date,theoretical_quantity,counted_quantity) VALUES(?,?,?,?,?,?,?,?)');
        foreach(array_values($lines) as $position=>$line){
            $product=$products[(int)$line['product_id']];
            if($product['tracking_mode']==='none'&&!empty($line['lot_name']))throw new InvalidArgumentException('«'.$product['name'].'» no usa lotes ni series.');
            if($product['tracking_mode']!=='none'&&empty($line['lot_name']))throw new InvalidArgumentException('Indica el lote o número de serie contado de «'.$product['name'].'».');
            $lot=inventoryAdjustmentFindLot($db,(int)$product['id'],$line['lot_name']??null);
            if($lot&&$line['expiration_date']!==null&&$line['expiration_date']!==$lot['expiration_date'])throw new InvalidArgumentException('El vencimiento de «'.$lot['name'].'» debe coincidir con el lote o serie existente.');
            $theoretical=$product['tracking_mode']==='none'
                ?inventoryAdjustmentTheoretical($db,(int)$product['id'],null,(int)$data['location_id'])
                :($lot?inventoryAdjustmentTheoretical($db,(int)$product['id'],(int)$lot['id'],(int)$data['location_id']):'0.00');
            $insert->execute([$id,$position,$product['id'],$lot['id']??null,$line['lot_name']??null,$lot?null:($line['expiration_date']??null),$theoretical,$line['counted_quantity']]);
        }
        $db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function loadInventoryAdjustment(PDO $db,int $id): ?array
{
    $q=$db->prepare('SELECT * FROM inventory_adjustments WHERE id=?');$q->execute([$id]);$record=$q->fetch();if(!$record)return null;
    $q=$db->prepare('SELECT l.*,p.name AS product_name,p.tracking_mode,t.name AS current_lot_name,t.expiration_date AS lot_expiration FROM inventory_adjustment_lines l JOIN inventory_products p ON p.id=l.product_id LEFT JOIN inventory_lots t ON t.id=l.lot_id WHERE l.adjustment_id=? ORDER BY l.position,l.id');
    $q->execute([$id]);$record['lines']=$q->fetchAll();
    foreach($record['lines'] as &$line){
        $line['lot_name']=$line['current_lot_name']??$line['lot_name'];
        $line['expiration_date']=$line['lot_expiration']??$line['expiration_date'];
        // A lot named in the count but not created yet has nothing on hand.
        if($record['status']==='draft')$line['theoretical_quantity']=$line['tracking_mode']!=='none'&&!$line['lot_id']?'0.00'
            :inventoryAdjustmentTheoretical($db,(int)$line['product_id'],$line['lot_id']?(int)$line['lot_id']:null,(int)$record['location_id']);
    }unset($line);
    $q=$db->prepare('SELECT id,name FROM inventory_operations WHERE adjustment_id=? ORDER BY id');$q->execute([$id]);$record['operations']=$q->fetchAll();
    return $record;
}

/** Adds every product (and identified lot) with stock at the location that the count does not list yet. */
function inventoryAdjustmentLoadStock(PDO $db,int $id,?int $version): int
{
    workflowBegin($db);
    try{
        $current=inventoryAdjustmentLock($db,$id,$version);$location=(int)$current['location_id'];
        $q=$db->prepare('SELECT product_id,lot_id,lot_name FROM inventory_adjustment_lines WHERE adjustment_id=?');$q->execute([$id]);
        $present=[];foreach($q->fetchAll() as $row)$present[$row['product_id'].'|'.($row['lot_id']?'#'.$row['lot_id']:($row['lot_name']??''))]=true;
        $q=$db->prepare('SELECT COALESCE(MAX(position)+1,0) FROM inventory_adjustment_lines WHERE adjustment_id=?');$q->execute([$id]);$position=(int)$q->fetchColumn();
        $concrete=inventoryConcreteCondition('p');
        $untracked=$db->prepare("SELECT s.product_id,NULL AS lot_id,NULL AS lot_name,s.quantity FROM inventory_stock s JOIN inventory_products p ON p.id=s.product_id
            WHERE s.location_id=? AND s.quantity<>0 AND p.product_type='goods' AND p.consumable=0 AND p.tracking_mode='none' AND $concrete ORDER BY p.name,p.id");
        $untracked->execute([$location]);
        $tracked=$db->prepare("SELECT s.product_id,s.lot_id,t.name AS lot_name,s.quantity FROM inventory_lot_stock s JOIN inventory_lots t ON t.id=s.lot_id JOIN inventory_products p ON p.id=s.product_id
            WHERE s.location_id=? AND s.quantity>0 AND p.product_type='goods' AND p.tracking_mode<>'none' AND $concrete ORDER BY p.name,p.id,t.name");
        $tracked->execute([$location]);
        $insert=$db->prepare('INSERT INTO inventory_adjustment_lines(adjustment_id,position,product_id,lot_id,lot_name,theoretical_quantity) VALUES(?,?,?,?,?,?)');$added=0;
        foreach(array_merge($untracked->fetchAll(),$tracked->fetchAll()) as $row){
            $key=$row['product_id'].'|'.($row['lot_id']?'#'.$row['lot_id']:'');$byName=$row['product_id'].'|'.($row['lot_name']??'');
            if(isset($present[$key])||($row['lot_id']&&isset($present[$byName])))continue;
            if($position>=500)throw new InvalidArgumentException('La ubicación tiene más productos de los que admite un ajuste (500). Divide el conteo por ubicaciones.');
            $insert->execute([$id,$position++,$row['product_id'],$row['lot_id'],$row['lot_name'],bcadd((string)$row['quantity'],'0',2)]);$added++;$present[$key]=true;
        }
        $db->prepare('UPDATE inventory_adjustments SET version=version+1 WHERE id=?')->execute([$id]);
        $db->commit();return $added;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function cancelInventoryAdjustment(PDO $db,int $id,?int $version): void
{
    workflowBegin($db);
    try{
        inventoryAdjustmentLock($db,$id,$version);
        $db->prepare("UPDATE inventory_adjustments SET status='cancel',version=version+1 WHERE id=?")->execute([$id]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

/**
 * Applies the counted quantities. Differences are computed against the stock at this
 * moment, not against the theoretical snapshot shown while counting.
 * Returns the number of lines that changed stock.
 */
function applyInventoryAdjustment(PDO $db,int $id,?int $version): int
{
    workflowBegin($db);
    try{
        $adjustment=inventoryAdjustmentLock($db,$id,$version);$location=(int)$adjustment['location_id'];
        $q=$db->prepare("SELECT id,warehouse_id FROM inventory_locations WHERE id=? AND location_type='internal'");$q->execute([$location]);$internal=$q->fetch();
        if(!$internal)throw new InvalidArgumentException('La ubicación del ajuste ya no es interna. Selecciona otra ubicación.');
        $q=$db->prepare('SELECT * FROM inventory_adjustment_lines WHERE adjustment_id=? AND counted_quantity IS NOT NULL ORDER BY position,id');$q->execute([$id]);$lines=$q->fetchAll();
        if(!$lines)throw new InvalidArgumentException('Registra al menos una cantidad contada antes de aplicar el ajuste. Las líneas sin cantidad no se ajustan.');
        $products=inventoryAdjustmentRequireProducts($db,$lines);
        $loss=inventoryLossLocation($db);
        $changes=[];$net=[];$seen=[];
        foreach($lines as $line){
            $product=$products[(int)$line['product_id']];$counted=bcadd((string)$line['counted_quantity'],'0',2);$lot=null;
            if($product['tracking_mode']==='none'){
                if($line['lot_id']||$line['lot_name'])throw new InvalidArgumentException('«'.$product['name'].'» no usa lotes ni series.');
                $key=$product['id'].'|';
            }else{
                $lot=$line['lot_id']?inventoryAdjustmentFindLotById($db,(int)$line['lot_id'],(int)$product['id']):inventoryAdjustmentFindLot($db,(int)$product['id'],$line['lot_name']);
                if(!$lot){
                    if(bccomp($counted,'0',2)===0){$db->prepare('UPDATE inventory_adjustment_lines SET difference=0 WHERE id=?')->execute([$line['id']]);continue;}
                    $lot=trackingLot($db,$product,['name'=>(string)$line['lot_name'],'expiration_date'=>$line['expiration_date']],true);
                }
                if($product['tracking_mode']==='serial'&&!in_array($counted,['0.00','1.00'],true))throw new InvalidArgumentException('Un número de serie solo puede contarse como 0 o 1.');
                if($product['expiration_enabled']&&!$lot['expiration_date'])throw new InvalidArgumentException('Indica el vencimiento de «'.$lot['name'].'».');
                $key=$product['id'].'|#'.$lot['id'];
            }
            if(isset($seen[$key]))throw new InvalidArgumentException('«'.$product['name'].'» aparece repetido en el ajuste.');$seen[$key]=true;
            $productKey=(int)$product['id'];
            if(!isset($net[$productKey])){
                $db->prepare('INSERT INTO inventory_stock(product_id,location_id) VALUES(?,?) ON DUPLICATE KEY UPDATE product_id=VALUES(product_id)')->execute([$productKey,$location]);
                $net[$productKey]=['current'=>inventoryAdjustmentTheoretical($db,$productKey,null,$location,true),'delta'=>'0.00'];
            }
            if($lot){
                $db->prepare('INSERT INTO inventory_lot_stock(lot_id,product_id,location_id,quantity) VALUES(?,?,?,0) ON DUPLICATE KEY UPDATE lot_id=VALUES(lot_id)')->execute([$lot['id'],$productKey,$location]);
                $current=inventoryAdjustmentTheoretical($db,$productKey,(int)$lot['id'],$location,true);
            }else $current=$net[$productKey]['current'];
            $difference=bcsub($counted,$current,2);
            $db->prepare('UPDATE inventory_adjustment_lines SET lot_id=?,theoretical_quantity=?,difference=? WHERE id=?')->execute([$lot['id']??null,$current,$difference,$line['id']]);
            if(bccomp($difference,'0',2)===0)continue;
            if($lot){
                if(bccomp($difference,'0',2)<0&&bccomp($counted,trackingReserved($db,(int)$lot['id'],$location),2)<0)
                    throw new InvalidArgumentException('«'.$lot['name'].'» tiene cantidades reservadas por operaciones listas. Valida o devuelve a espera esas operaciones antes de contar menos.');
                if($product['tracking_mode']==='serial'&&bccomp($difference,'0',2)>0){
                    $q=$db->prepare("SELECT COALESCE(SUM(s.quantity),0) FROM inventory_lot_stock s JOIN inventory_locations l ON l.id=s.location_id WHERE s.lot_id=? AND l.location_type='internal' AND s.location_id<>?");
                    $q->execute([$lot['id'],$location]);
                    if(bccomp((string)$q->fetchColumn(),'0',2)>0)throw new InvalidArgumentException('La serie «'.$lot['name'].'» ya está en existencias en otra ubicación. Trasládala en lugar de ajustarla.');
                }
            }
            $net[$productKey]['delta']=bcadd($net[$productKey]['delta'],$difference,2);
            $changes[]=['product'=>$product,'lot'=>$lot,'difference'=>$difference];
        }
        foreach($net as $productId=>$balance){
            $next=bcadd($balance['current'],$balance['delta'],2);
            if(bccomp($balance['delta'],'0',2)<0&&bccomp($next,inventoryReserved($db,$productId,$location),2)<0)
                throw new InvalidArgumentException('«'.$products[$productId]['name'].'» tiene cantidades reservadas en esta ubicación por encima de lo contado. Valida o devuelve a espera esas operaciones antes de aplicar el ajuste.');
            if(bccomp($next,'0',2)<0)throw new InvalidArgumentException('La existencia de «'.$products[$productId]['name'].'» no puede quedar negativa.');
        }
        foreach(['in'=>1,'out'=>-1] as $direction=>$sign){
            $group=array_values(array_filter($changes,static fn($c)=>bccomp($c['difference'],'0',2)===$sign));
            if(!$group)continue;
            [$source,$destination]=$direction==='in'?[$loss,$location]:[$location,$loss];
            $db->prepare("INSERT INTO inventory_operations(name,operation_type,scheduled_date,source_location_id,destination_location_id,source_warehouse_id,destination_warehouse_id,notes,status,adjustment_id) VALUES(?,?,?,?,?,?,?,?,'done',?)")
                ->execute([$adjustment['name'].($direction==='in'?'-E':'-S'),'adjustment',$adjustment['adjustment_date'],$source,$destination,
                    $direction==='out'?$internal['warehouse_id']:null,$direction==='in'?$internal['warehouse_id']:null,
                    trim(($adjustment['reason']!==''?$adjustment['reason'].'. ':'').'Ajuste de inventario '.$adjustment['name']),$id]);
            $operation=(int)$db->lastInsertId();
            $byProduct=[];foreach($group as $change){$pid=(int)$change['product']['id'];$byProduct[$pid][]=$change;}
            ksort($byProduct);$position=0;
            foreach($byProduct as $pid=>$items){
                $quantity='0.00';foreach($items as $item)$quantity=bcadd($quantity,ltrim($item['difference'],'-'),2);
                $db->prepare('INSERT INTO inventory_operation_lines(operation_id,position,product_id,demand,quantity) VALUES(?,?,?,?,?)')->execute([$operation,$position++,$pid,$quantity,$quantity]);
                $lineId=(int)$db->lastInsertId();
                foreach([$source=>bcsub('0',$quantity,2),$destination=>$quantity] as $where=>$change){
                    $db->prepare('INSERT INTO inventory_stock(product_id,location_id) VALUES(?,?) ON DUPLICATE KEY UPDATE product_id=VALUES(product_id)')->execute([$pid,$where]);
                    $db->prepare('UPDATE inventory_stock SET quantity=quantity+? WHERE product_id=? AND location_id=?')->execute([$change,$pid,$where]);
                    $db->prepare('INSERT INTO inventory_stock_moves(operation_id,line_id,product_id,location_id,quantity) VALUES(?,?,?,?,?)')->execute([$operation,$lineId,$pid,$where,$change]);
                }
                foreach($items as $item){
                    if(!$item['lot'])continue;$amount=ltrim($item['difference'],'-');
                    $db->prepare('INSERT INTO inventory_lot_lines(line_id,lot_id,quantity) VALUES(?,?,?)')->execute([$lineId,$item['lot']['id'],$amount]);
                    trackingMove($db,(int)$item['lot']['id'],$pid,$source,bcsub('0',$amount,2),$operation,$lineId,'adjustment');
                    trackingMove($db,(int)$item['lot']['id'],$pid,$destination,$amount,$operation,$lineId,'adjustment');
                }
            }
        }
        $db->prepare("UPDATE inventory_adjustments SET status='done',applied_at=CURRENT_TIMESTAMP,version=version+1 WHERE id=?")->execute([$id]);
        $db->commit();return count($changes);
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function inventoryAdjustmentFindLotById(PDO $db,int $lot,int $product): array
{
    $q=$db->prepare('SELECT * FROM inventory_lots WHERE id=? AND product_id=?');$q->execute([$lot,$product]);$row=$q->fetch();
    if(!$row)throw new InvalidArgumentException('El lote o serie del ajuste ya no corresponde al producto.');return $row;
}
