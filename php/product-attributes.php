<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-repository.php';
require_once __DIR__.'/product-variants-repository.php';

/*
 * Atributos de variantes, al estilo de Odoo: un atributo (Talla) tiene valores (S, M, L).
 * Al generar variantes se crea una por cada combinación elegida que el producto aún no tiene.
 */

const INVENTORY_VARIANT_GENERATION_LIMIT=100;

function loadInventoryAttributes(PDO $db): array
{
    $attributes=$db->query('SELECT id,name,version FROM inventory_attributes ORDER BY name,id')->fetchAll();
    $values=$db->query('SELECT v.id,v.attribute_id,v.name,(SELECT COUNT(*) FROM inventory_variant_values u WHERE u.value_id=v.id) AS used FROM inventory_attribute_values v ORDER BY v.attribute_id,v.position,v.id')->fetchAll();
    foreach($attributes as &$attribute){
        $attribute['values']=array_values(array_filter($values,static fn($v)=>(int)$v['attribute_id']===(int)$attribute['id']));
    }unset($attribute);
    return $attributes;
}

/** One value per line (or separated by commas). Values in use by a variant cannot be removed. */
function inventoryAttributeValueNames(mixed $input): array
{
    $text=is_string($input)?$input:'';$names=[];
    foreach(preg_split('/[\r\n,]+/u',$text) as $raw){
        $name=trim(preg_replace('/\s+/u',' ',$raw));
        if($name==='')continue;
        if(mb_strlen($name)>80||preg_match('/[\x00-\x1F\x7F]/u',$name))throw new InvalidArgumentException('Cada valor admite hasta 80 caracteres.');
        $key=mb_strtolower($name);if(isset($names[$key]))continue;$names[$key]=$name;
    }
    if(!$names)throw new InvalidArgumentException('Escribe al menos un valor, uno por línea. Por ejemplo: S, M, L.');
    if(count($names)>100)throw new InvalidArgumentException('Un atributo admite hasta 100 valores.');
    return array_values($names);
}

function saveInventoryAttribute(PDO $db,?int $id,?int $version,array $input): int
{
    $name=is_string($input['name']??null)?trim(preg_replace('/\s+/u',' ',$input['name'])):'';
    if($name===''||mb_strlen($name)>80)throw new InvalidArgumentException('Escribe el nombre del atributo, de hasta 80 caracteres. Por ejemplo: Talla o Color.');
    $values=inventoryAttributeValueNames($input['values']??'');
    $own=!$db->inTransaction();if($own)$db->beginTransaction();
    try{
        $q=$db->prepare('SELECT id FROM inventory_attributes WHERE name=? AND id<>?');$q->execute([$name,$id??0]);
        if($q->fetchColumn())throw new InvalidArgumentException('Ya existe un atributo llamado «'.$name.'».');
        if($id){
            $q=$db->prepare('SELECT * FROM inventory_attributes WHERE id=? FOR UPDATE');$q->execute([$id]);$current=$q->fetch();
            if(!$current)throw new InvalidArgumentException('El atributo no existe.');
            if($db instanceof CompanyConnection&&(int)$current['company_id']!==$db->activeCompanyId())throw new InvalidArgumentException('Activa la empresa del atributo antes de modificarlo.');
            if((int)$current['version']!==$version)throw new InvalidArgumentException('El atributo cambió en otra ventana. Recarga antes de guardar.');
            $db->prepare('UPDATE inventory_attributes SET name=?,version=version+1 WHERE id=?')->execute([$name,$id]);
        }else{
            $db->prepare('INSERT INTO inventory_attributes(name) VALUES(?)')->execute([$name]);$id=(int)$db->lastInsertId();
        }
        $q=$db->prepare('SELECT v.id,v.name,(SELECT COUNT(*) FROM inventory_variant_values u WHERE u.value_id=v.id) AS used FROM inventory_attribute_values v WHERE v.attribute_id=?');$q->execute([$id]);
        $existing=[];foreach($q->fetchAll() as $row)$existing[mb_strtolower($row['name'])]=$row;
        $wanted=[];foreach($values as $value)$wanted[mb_strtolower($value)]=$value;
        foreach($existing as $key=>$row)if(!isset($wanted[$key])){
            if((int)$row['used']>0)throw new InvalidArgumentException('El valor «'.$row['name'].'» lo usan variantes existentes y no se puede quitar.');
            $db->prepare('DELETE FROM inventory_attribute_values WHERE id=?')->execute([$row['id']]);
        }
        $position=0;
        foreach($wanted as $key=>$value){
            if(isset($existing[$key]))$db->prepare('UPDATE inventory_attribute_values SET name=?,position=? WHERE id=?')->execute([$value,$position,$existing[$key]['id']]);
            else $db->prepare('INSERT INTO inventory_attribute_values(attribute_id,name,position) VALUES(?,?,?)')->execute([$id,$value,$position]);
            $position++;
        }
        if($own)$db->commit();return $id;
    }catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
}

/** Value ids grouped by attribute, in attribute name order; unknown ids are rejected. */
function inventoryAttributeSelection(PDO $db,mixed $valueIds): array
{
    if(!is_array($valueIds))$valueIds=[];
    $ids=array_values(array_unique(array_filter(array_map('inventoryId',$valueIds))));
    if(!$ids)throw new InvalidArgumentException('Marca al menos un valor de atributo para generar variantes.');
    $q=$db->prepare('SELECT v.id,v.name,v.attribute_id,a.name AS attribute_name FROM inventory_attribute_values v JOIN inventory_attributes a ON a.id=v.attribute_id WHERE v.id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY a.id,v.position,v.id');
    $q->execute($ids);$rows=$q->fetchAll();
    if(count($rows)!==count($ids))throw new InvalidArgumentException('Uno de los valores elegidos ya no existe. Recarga la página.');
    $groups=[];foreach($rows as $row)$groups[(int)$row['attribute_id']][]=$row;
    return array_values($groups);
}

function inventoryAttributeCombinations(array $groups): array
{
    $combinations=[[]];
    foreach($groups as $values){
        $next=[];
        foreach($combinations as $combination)foreach($values as $value){
            $next[]=array_merge($combination,[$value]);
            if(count($next)>INVENTORY_VARIANT_GENERATION_LIMIT)throw new InvalidArgumentException('La selección produce más de '.INVENTORY_VARIANT_GENERATION_LIMIT.' variantes. Genera por partes, eligiendo menos valores.');
        }
        $combinations=$next;
    }
    return $combinations;
}

/** Creates the missing variants of the parent for every selected combination. Returns [created, skipped]. */
function inventoryGenerateVariants(PDO $db,int $parentId,mixed $valueIds,array $overrides=[]): array
{
    $own=!$db->inTransaction();if($own)$db->beginTransaction();
    try{
        $parent=inventoryProductParent($db,$parentId,true);
        $combinations=inventoryAttributeCombinations(inventoryAttributeSelection($db,$valueIds));
        $q=$db->prepare('SELECT u.product_id,u.attribute_id,u.value_id FROM inventory_variant_values u JOIN inventory_products p ON p.id=u.product_id WHERE p.parent_product_id=?');$q->execute([$parentId]);
        $known=[];foreach($q->fetchAll() as $row)$known[(int)$row['product_id']][(int)$row['attribute_id']]=(int)$row['value_id'];
        $existing=array_map(static function(array $values){ksort($values);return json_encode($values);},$known);
        $created=0;$skipped=0;
        foreach($combinations as $combination){
            $values=[];foreach($combination as $value)$values[(int)$value['attribute_id']]=(int)$value['id'];ksort($values);
            if(in_array(json_encode($values),$existing,true)){$skipped++;continue;}
            $name=$parent['name'].' - '.implode(' / ',array_column($combination,'name'));
            if(mb_strlen($name)>160)throw new InvalidArgumentException('El nombre «'.mb_substr($name,0,60).'…» supera 160 caracteres. Acorta el nombre del producto o de los valores.');
            $q=$db->prepare('SELECT id FROM inventory_products WHERE parent_product_id=? AND name=?');$q->execute([$parentId,$name]);
            if($q->fetchColumn())throw new InvalidArgumentException('Ya existe la variante «'.$name.'» sin atributos. Renómbrala antes de generar esa combinación.');
            $id=inventoryCreateVariant($db,['parent_product_id'=>(string)$parentId,'name'=>$name]+$overrides);
            $insert=$db->prepare('INSERT INTO inventory_variant_values(product_id,attribute_id,value_id) VALUES(?,?,?)');
            foreach($values as $attribute=>$value)$insert->execute([$id,$attribute,$value]);
            $existing[]=json_encode($values);$created++;
        }
        if($own)$db->commit();return [$created,$skipped];
    }catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
}

/** «Talla: M · Color: Rojo» labels, keyed by variant id. */
function inventoryVariantAttributeLabels(PDO $db,array $productIds): array
{
    $ids=array_values(array_filter(array_map('intval',$productIds)));if(!$ids)return [];
    $q=$db->query('SELECT u.product_id,a.name AS attribute_name,v.name FROM inventory_variant_values u JOIN inventory_attributes a ON a.id=u.attribute_id JOIN inventory_attribute_values v ON v.id=u.value_id WHERE u.product_id IN ('.implode(',',$ids).') ORDER BY a.id');
    $labels=[];foreach($q->fetchAll() as $row)$labels[(int)$row['product_id']][]=$row['attribute_name'].': '.$row['name'];
    return array_map(static fn($parts)=>implode(' · ',$parts),$labels);
}
