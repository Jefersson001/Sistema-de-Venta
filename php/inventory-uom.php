<?php
declare(strict_types=1);

/*
 * Unidades de medida. Cada unidad tiene una categoría y un factor respecto de la unidad
 * de referencia de esa categoría (Kilogramo=1, Gramo=0.001). Solo se convierte dentro
 * de una categoría. El inventario se lleva siempre en la unidad del producto.
 */

const INVENTORY_UOM_SEED=[
    ['unit','Unidad','Unidades','1'],['dozen','Docena','Unidades','12'],
    ['kg','Kilogramo','Peso','1'],['g','Gramo','Peso','0.001'],['lb','Libra','Peso','0.453592'],
    ['l','Litro','Volumen','1'],['ml','Mililitro','Volumen','0.001'],['gal','Galón','Volumen','3.785411'],
    ['m','Metro','Longitud','1'],['cm','Centímetro','Longitud','0.01'],
];

/** Creates the default units for the active company when missing; returns the id of «Unidad». */
function inventoryEnsureUoms(PDO $db): int
{
    $company=$db instanceof CompanyConnection?$db->activeCompanyId():(int)($db->query('SELECT COALESCE(@nexo_company_id,1)')->fetchColumn());
    $find=$db->prepare('SELECT id FROM inventory_uoms WHERE company_id=? AND (system_key=? OR name=?) ORDER BY system_key IS NULL,id LIMIT 1');
    $insert=$db->prepare('INSERT INTO inventory_uoms(name,category,factor,system_key) VALUES(?,?,?,?)');
    $unit=0;
    foreach(INVENTORY_UOM_SEED as [$key,$name,$category,$factor]){
        $find->execute([$company,$key,$name]);$id=(int)$find->fetchColumn();
        if(!$id){
            try{$insert->execute([$name,$category,$factor,$key]);$id=(int)$db->lastInsertId();}
            catch(PDOException $e){if(($e->errorInfo[1]??null)!==1062)throw $e;$find->execute([$company,$key,$name]);$id=(int)$find->fetchColumn();}
        }
        if($key==='unit')$unit=$id;
    }
    return $unit;
}

function loadInventoryUoms(PDO $db,bool $activeOnly=false): array
{
    inventoryEnsureUoms($db);
    return $db->query('SELECT id,name,category,factor,active,system_key,version FROM inventory_uoms'.($activeOnly?' WHERE active=1':'').' ORDER BY category,factor,name,id')->fetchAll();
}

function inventoryUom(PDO $db,?int $id): ?array
{
    if(!$id)return null;
    $q=$db->prepare('SELECT id,name,category,factor,active FROM inventory_uoms WHERE id=?');$q->execute([$id]);
    return $q->fetch()?:null;
}

/** Quantity of product units contained in one purchase unit. */
function inventoryUomFactor(?array $productUom,?array $purchaseUom): string
{
    if(!$productUom||!$purchaseUom||(int)$productUom['id']===(int)$purchaseUom['id'])return '1.000000';
    return bcdiv((string)$purchaseUom['factor'],(string)$productUom['factor'],6);
}

/** Validates the product units. Returns [uom_id, purchase_uom_id|null]. */
function inventoryValidateProductUoms(PDO $db,?int $uomId,?int $purchaseUomId): array
{
    $uom=inventoryUom($db,$uomId);
    if(!$uom)throw new InvalidArgumentException('Selecciona una unidad de medida válida.');
    if(!$purchaseUomId||$purchaseUomId===(int)$uom['id'])return [(int)$uom['id'],null];
    $purchase=inventoryUom($db,$purchaseUomId);
    if(!$purchase)throw new InvalidArgumentException('Selecciona una unidad de compra válida.');
    if($purchase['category']!==$uom['category'])throw new InvalidArgumentException('La unidad de compra debe ser de la misma categoría que la unidad de medida ('.$uom['category'].').');
    return [(int)$uom['id'],(int)$purchase['id']];
}

/** Unit and conversion factor used when the product is bought: [uom_id, factor, label]. */
function inventoryProductPurchaseUom(PDO $db,int $productId,bool $purchaseUnits=true): array
{
    $q=$db->prepare('SELECT u.id AS uom_id,u.name AS uom_name,u.category AS uom_category,u.factor AS uom_factor,pu.id AS purchase_id,pu.name AS purchase_name,pu.category AS purchase_category,pu.factor AS purchase_factor
        FROM inventory_products p LEFT JOIN inventory_uoms u ON u.id=p.uom_id LEFT JOIN inventory_uoms pu ON pu.id=p.purchase_uom_id WHERE p.id=?');
    $q->execute([$productId]);$row=$q->fetch();
    if(!$row||!$row['uom_id'])return [null,'1.000000','Unidad'];
    $uom=['id'=>$row['uom_id'],'factor'=>$row['uom_factor']];
    if(!$purchaseUnits||!$row['purchase_id']||$row['purchase_category']!==$row['uom_category'])return [(int)$row['uom_id'],'1.000000',$row['uom_name']];
    return [(int)$row['purchase_id'],inventoryUomFactor($uom,['id'=>$row['purchase_id'],'factor'=>$row['purchase_factor']]),$row['purchase_name']];
}

function saveInventoryUom(PDO $db,?int $id,?int $version,array $input): int
{
    $name=is_string($input['name']??null)?trim(preg_replace('/\s+/u',' ',$input['name'])):'';
    if($name===''||mb_strlen($name)>60)throw new InvalidArgumentException('Escribe el nombre de la unidad, de hasta 60 caracteres.');
    $category=is_string($input['category']??null)?trim(preg_replace('/\s+/u',' ',$input['category'])):'';
    if($category===''||mb_strlen($category)>40)throw new InvalidArgumentException('Escribe la categoría, de hasta 40 caracteres. Por ejemplo: Peso.');
    $factor=is_string($input['factor']??null)?str_replace(',','.',trim($input['factor'])):'';
    if(!preg_match('/^[0-9]{1,9}(\.[0-9]{1,6})?$/',$factor)||bccomp($factor,'0',6)<=0)throw new InvalidArgumentException('El factor debe ser mayor que 0, con hasta seis decimales.');
    $active=($input['active']??'0')==='1'?1:0;
    $own=!$db->inTransaction();if($own)$db->beginTransaction();
    try{
        $q=$db->prepare('SELECT id FROM inventory_uoms WHERE name=? AND id<>?');$q->execute([$name,$id??0]);
        if($q->fetchColumn())throw new InvalidArgumentException('Ya existe una unidad llamada «'.$name.'».');
        if($id){
            $q=$db->prepare('SELECT * FROM inventory_uoms WHERE id=? FOR UPDATE');$q->execute([$id]);$current=$q->fetch();
            if(!$current)throw new InvalidArgumentException('La unidad no existe.');
            if($db instanceof CompanyConnection&&(int)$current['company_id']!==$db->activeCompanyId())throw new InvalidArgumentException('Activa la empresa de la unidad antes de modificarla.');
            if((int)$current['version']!==$version)throw new InvalidArgumentException('La unidad cambió en otra ventana. Recarga antes de guardar.');
            $q=$db->prepare('SELECT (SELECT COUNT(*) FROM inventory_products WHERE uom_id=? OR purchase_uom_id=?)+(SELECT COUNT(*) FROM purchase_order_lines WHERE uom_id=?)');$q->execute([$id,$id,$id]);
            $used=(int)$q->fetchColumn()>0;
            if($used&&($current['category']!==$category||bccomp((string)$current['factor'],$factor,6)!==0))throw new InvalidArgumentException('La unidad ya se usa en productos o compras: no se puede cambiar su categoría ni su factor. Crea una unidad nueva.');
            if($current['system_key']==='unit'&&!$active)throw new InvalidArgumentException('La unidad «Unidad» no se puede archivar.');
            $db->prepare('UPDATE inventory_uoms SET name=?,category=?,factor=?,active=?,version=version+1 WHERE id=?')->execute([$name,$category,$factor,$active,$id]);
        }else{
            $db->prepare('INSERT INTO inventory_uoms(name,category,factor,active) VALUES(?,?,?,?)')->execute([$name,$category,$factor,$active]);$id=(int)$db->lastInsertId();
        }
        if($own)$db->commit();return $id;
    }catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
}
