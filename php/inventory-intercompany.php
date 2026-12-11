<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-stock-repository.php';
require_once __DIR__.'/inventory-tracking.php';

/**
 * Transferencias de inventario entre empresas.
 *
 * La empresa que envía usa un traslado interno («out») cuyo destino es su ubicación virtual
 * «Tránsito entre empresas». Al validarlo, en la misma transacción se crea y valida en la otra
 * empresa un traslado interno («in») desde su propio tránsito hasta la ubicación elegida.
 * Cada empresa conserva sus productos: el equivalente se busca por código de barras o nombre.
 */

/** Other companies the current user may send stock to, as [id => name]. */
function intercompanyTargets(): array
{
    $context=$GLOBALS['company_context']??[];$active=(int)($context['active']??0);$targets=[];
    foreach($context['companies']??[] as $company)
        if((int)$company['id']!==$active)$targets[(int)$company['id']]=trim((string)$company['name'])!==''?$company['name']:'Empresa '.$company['id'];
    return $targets;
}

/** Unscoped connection for the two-company transaction. Every query filters by company. */
function intercompanyConnection(): PDO
{
    $raw=createDatabaseConnection(true);$raw->exec("SET time_zone='-04:00'");return $raw;
}

function intercompanyCompanyName(PDO $raw,int $company): string
{
    $q=$raw->prepare('SELECT name FROM business_company WHERE id=?');$q->execute([$company]);
    $name=trim((string)$q->fetchColumn());return $name!==''?$name:'Empresa '.$company;
}

/** Internal locations of another company, labelled «Ubicación / Almacén». */
function intercompanyLocations(PDO $raw,int $company): array
{
    $storage=[];
    $q=$raw->prepare('SELECT id,name FROM inventory_warehouses WHERE company_id=? ORDER BY name,id');$q->execute([$company]);$storage['warehouses']=$q->fetchAll();
    $q=$raw->prepare('SELECT id,name,warehouse_id,parent_id,location_type,system_key FROM inventory_locations WHERE company_id=? ORDER BY name,id');$q->execute([$company]);$storage['locations']=$q->fetchAll();
    $rows=[];
    foreach($storage['locations'] as $location){
        if($location['location_type']!=='internal'||!$location['warehouse_id'])continue;
        $rows[]=['id'=>(int)$location['id'],'warehouse_id'=>(int)$location['warehouse_id'],'label'=>storageLabel($storage,(int)$location['warehouse_id'],(int)$location['id'])];
    }
    return $rows;
}

/** The company's virtual transit location; $db must write as that company. */
function intercompanyTransitLocation(PDO $db,int $company): int
{
    $q=$db->prepare("SELECT id FROM inventory_locations WHERE company_id=? AND system_key='intercompany_transit' AND location_type='inventory' ORDER BY id LIMIT 1");
    $q->execute([$company]);$id=(int)$q->fetchColumn();if($id)return $id;
    $db->prepare("INSERT INTO inventory_locations(name,location_type,system_key) VALUES('Tránsito entre empresas','inventory','intercompany_transit')")->execute();
    return (int)$db->lastInsertId();
}

/**
 * Equivalent products in the destination company: same barcode, otherwise same name.
 * Returns [map sourceId => targetId, errors].
 */
function intercompanyMapProducts(PDO $raw,int $company,array $productIds): array
{
    $map=[];$errors=[];$target=intercompanyCompanyName($raw,$company);
    $source=$raw->prepare('SELECT p.id,p.name,p.barcode,p.tracking_mode,u.name AS uom FROM inventory_products p LEFT JOIN inventory_uoms u ON u.id=p.uom_id WHERE p.id=?');
    $find=static function(string $column,string $value)use($raw,$company): array {
        $q=$raw->prepare("SELECT p.id,p.name,p.tracking_mode,u.name AS uom FROM inventory_products p LEFT JOIN inventory_uoms u ON u.id=p.uom_id
            WHERE p.company_id=? AND p.$column=? AND p.product_type='goods' AND ".inventoryConcreteCondition('p').' ORDER BY p.id');
        $q->execute([$company,$value]);return $q->fetchAll();
    };
    foreach(array_unique(array_map('intval',$productIds)) as $id){
        $source->execute([$id]);$product=$source->fetch();if(!$product)continue;
        $barcode=trim((string)$product['barcode']);
        $candidates=$barcode!==''?$find('barcode',$barcode):[];
        if(!$candidates)$candidates=$find('name',$product['name']);
        if(!$candidates){$errors[]='«'.$product['name'].'» no existe en «'.$target.'». Créalo allí con el mismo código de barras o el mismo nombre.';continue;}
        if(count($candidates)>1){$errors[]='En «'.$target.'» hay varios productos que coinciden con «'.$product['name'].'». Dales códigos de barras distintos.';continue;}
        $match=$candidates[0];
        if($match['tracking_mode']!==$product['tracking_mode']){$errors[]='«'.$product['name'].'» debe tener el mismo seguimiento (lotes o series) en las dos empresas.';continue;}
        if($product['uom']!==null&&$match['uom']!==null&&mb_strtolower($product['uom'])!==mb_strtolower($match['uom'])){$errors[]='«'.$product['name'].'» usa unidades de medida distintas en las dos empresas.';continue;}
        $map[$id]=(int)$match['id'];
    }
    return [$map,$errors];
}

/** Destination chosen in the form, validated against the user's authorized companies. */
function intercompanyDestination(PDO $raw,mixed $company,mixed $location): array
{
    $company=inventoryId($company);$targets=intercompanyTargets();
    if(!$company||!isset($targets[$company]))throw new InvalidArgumentException('Selecciona una empresa de destino autorizada.');
    $location=inventoryId($location);
    foreach(intercompanyLocations($raw,$company) as $row)if($row['id']===$location)return ['company'=>$company,'location'=>$location,'warehouse'=>$row['warehouse_id']];
    throw new InvalidArgumentException('Selecciona una ubicación de destino de «'.$targets[$company].'».');
}

/**
 * Validate an outgoing transfer: stock leaves this company and enters the other one in a
 * single transaction. Nothing moves if any step fails.
 */
function intercompanyValidateTransfer(PDO $db,int $id,?int $version): int
{
    $q=$db->prepare("SELECT * FROM inventory_operations WHERE id=? AND intercompany_role='out'");$q->execute([$id]);$operation=$q->fetch();
    if(!$operation)throw new InvalidArgumentException('La transferencia entre empresas no existe.');
    $origin=(int)$operation['company_id'];$target=(int)$operation['intercompany_company_id'];
    $actor=(int)($GLOBALS['company_context']['actor']??0);
    if(!isset(intercompanyTargets()[$target]))throw new InvalidArgumentException('Ya no tienes acceso a la empresa de destino. Pide acceso o cambia el destino.');
    $raw=intercompanyConnection();
    $raw->exec('SET @nexo_company_id='.$origin.', @nexo_actor_id='.($actor?:'NULL'));
    workflowBegin($raw);
    try {
        [$sent,$lines]=inventoryApplyStockOperation($raw,$id,$version);
        $q=$raw->prepare("SELECT id,warehouse_id FROM inventory_locations WHERE id=? AND company_id=? AND location_type='internal'");
        $q->execute([$sent['intercompany_location_id'],$target]);$destination=$q->fetch();
        if(!$destination)throw new InvalidArgumentException('La ubicación de destino ya no existe en la otra empresa. Elige otra antes de validar.');
        $moved=array_values(array_filter($lines,static fn($line)=>bccomp($line['quantity'],'0',2)>0));
        [$map,$errors]=intercompanyMapProducts($raw,$target,array_column($moved,'product_id'));
        if($errors)throw new InvalidArgumentException(implode(' ',$errors));
        // Everything below is written as the receiving company.
        $raw->exec('SET @nexo_company_id='.$target);
        $transit=intercompanyTransitLocation($raw,$target);
        $notes='Recibido de «'.intercompanyCompanyName($raw,$origin).'» · '.$sent['name'].'.';
        $raw->prepare("INSERT INTO inventory_operations(operation_type,scheduled_date,source_location_id,destination_warehouse_id,destination_location_id,notes,status,intercompany_role,intercompany_company_id,intercompany_operation_id)
            VALUES('internal',?,?,?,?,?,'ready','in',?,?)")->execute([commerceToday(),$transit,$destination['warehouse_id'],$destination['id'],$notes,$origin,$id]);
        $received=(int)$raw->lastInsertId();
        $raw->prepare('UPDATE inventory_operations SET name=? WHERE id=?')->execute([inventoryOperationTypes()['internal']['prefix'].'/'.str_pad((string)$received,5,'0',STR_PAD_LEFT),$received]);
        $insertLine=$raw->prepare('INSERT INTO inventory_operation_lines(operation_id,position,product_id,demand,quantity) VALUES(?,?,?,?,?)');
        $insertLot=$raw->prepare('INSERT INTO inventory_lot_lines(line_id,lot_id,quantity) VALUES(?,?,?)');
        $sourceLot=$raw->prepare('SELECT name,expiration_date FROM inventory_lots WHERE id=?');
        foreach($moved as $position=>$line){
            $product=$map[(int)$line['product_id']];
            $insertLine->execute([$received,$position,$product,$line['quantity'],$line['quantity']]);$lineId=(int)$raw->lastInsertId();
            if(!$line['tracking'])continue;
            $tracked=trackingProduct($raw,$product,true);
            foreach($line['tracking'] as $row){
                // Lots and serials keep their identifier and expiration in the receiving company.
                $sourceLot->execute([$row['lot_id']]);$lot=$sourceLot->fetch();
                $copy=trackingLot($raw,$tracked,['lot_id'=>null,'name'=>$lot['name'],'expiration_date'=>$lot['expiration_date']],true);
                $insertLot->execute([$lineId,$copy['id'],$row['quantity']]);
            }
        }
        inventoryApplyStockOperation($raw,$received,1);
        $raw->exec('SET @nexo_company_id='.$origin);
        $raw->prepare('UPDATE inventory_operations SET intercompany_operation_id=? WHERE id=?')->execute([$received,$id]);
        $raw->commit();return $received;
    } catch(Throwable $exception){if($raw->inTransaction())$raw->rollBack();throw $exception;}
}
