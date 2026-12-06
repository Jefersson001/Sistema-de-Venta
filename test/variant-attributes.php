<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/inventory-operations-repository.php';
require_once dirname(__DIR__).'/php/product-attributes.php';
function attributeAssert(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
function attributeReject(callable $fn,string $expected,string $message):void{
    try{$fn();}catch(InvalidArgumentException $e){if(!str_contains($e->getMessage(),$expected))throw new RuntimeException($message.' Mensaje: '.$e->getMessage());return;}
    throw new RuntimeException($message);
}
$s=startAuthTestServer();$cookie=null;
try{
    $db=$s['db'];
    echo "RUN migration repeated\n";
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261206175419_atributos_variantes.php';$migration($db);$migration($db);
    foreach(['inventory_attributes','inventory_attribute_values','inventory_variant_values'] as $table){$q=$db->prepare('SELECT 1 FROM company_schema_tables WHERE table_name=?');$q->execute([$table]);attributeAssert((bool)$q->fetchColumn(),$table.' is not a company table.');}
    $product=static function(string $name,string $tracking='none')use($db):int{
        [$data,$errors]=validateInventoryProduct(['name'=>$name,'sale_enabled'=>'1','purchase_enabled'=>'1','product_type'=>'goods','sale_price'=>'20','cost_price'=>'8','currency_code'=>'USD','tracking_mode'=>$tracking]);
        attributeAssert(!$errors,implode(' ',$errors));return saveInventoryProduct($db,$data,null);
    };
    $valueIds=static function(int $attribute,array $names)use($db):array{$q=$db->prepare('SELECT id,name FROM inventory_attribute_values WHERE attribute_id=?');$q->execute([$attribute]);$map=array_column($q->fetchAll(),'id','name');return array_map(static fn($n)=>(string)$map[$n],$names);};

    echo "RUN attributes and values\n";
    $size=saveInventoryAttribute($db,null,null,['name'=>'Talla QA','values'=>"S\nM\nL\nm"]);
    $color=saveInventoryAttribute($db,null,null,['name'=>'Color QA','values'=>'Rojo, Azul']);
    $attributes=array_column(loadInventoryAttributes($db),null,'id');
    attributeAssert(array_column($attributes[$size]['values'],'name')===['S','M','L'],'Duplicate or misordered values were saved.');
    attributeReject(fn()=>saveInventoryAttribute($db,null,null,['name'=>'Talla QA','values'=>'XL']),'Ya existe','A duplicate attribute name was accepted.');
    attributeReject(fn()=>saveInventoryAttribute($db,null,null,['name'=>'Vacío QA','values'=>" \n "]),'al menos un valor','An attribute without values was accepted.');
    attributeReject(fn()=>saveInventoryAttribute($db,$size,99,['name'=>'Talla QA','values'=>'S']),'otra ventana','A stale attribute version was saved.');

    echo "RUN generate combinations\n";
    $shirt=$product('Camisa QA '.bin2hex(random_bytes(3)),'serial');
    [$created,$skipped]=inventoryGenerateVariants($db,$shirt,array_merge($valueIds($size,['S','M']),$valueIds($color,['Rojo','Azul'])));
    attributeAssert($created===4&&$skipped===0,'Expected four combinations, got '.$created.'/'.$skipped);
    $q=$db->prepare('SELECT id,name,sale_price,tracking_mode FROM inventory_products WHERE parent_product_id=? ORDER BY name');$q->execute([$shirt]);$variants=$q->fetchAll();
    $q=$db->prepare('SELECT name FROM inventory_products WHERE id=?');$q->execute([$shirt]);$shirtName=$q->fetchColumn();
    attributeAssert(in_array($shirtName.' - M / Azul',array_column($variants,'name'),true),'Variant names do not combine the values: '.implode(', ',array_column($variants,'name')));
    attributeAssert(count(array_filter($variants,static fn($v)=>$v['sale_price']==='20.00'&&$v['tracking_mode']==='serial'))===4,'Variants did not copy the parent settings.');
    $labels=inventoryVariantAttributeLabels($db,array_column($variants,'id'));
    attributeAssert(count($labels)===4&&str_contains(implode('|',$labels),'Talla QA: M'),'Variant attribute labels are missing.');
    [$created,$skipped]=inventoryGenerateVariants($db,$shirt,array_merge($valueIds($size,['S','M','L']),$valueIds($color,['Rojo','Azul'])));
    attributeAssert($created===2&&$skipped===4,'Regenerating duplicated combinations ('.$created.'/'.$skipped.').');
    attributeReject(fn()=>saveInventoryAttribute($db,$size,(int)$attributes[$size]['version'],['name'=>'Talla QA','values'=>'S']),'lo usan variantes','A value in use was removed.');
    saveInventoryAttribute($db,$color,(int)$attributes[$color]['version'],['name'=>'Color QA','values'=>"Rojo\nAzul\nVerde"]);
    attributeReject(fn()=>inventoryGenerateVariants($db,$shirt,[]),'al menos un valor','Generating without values was accepted.');
    attributeReject(fn()=>inventoryGenerateVariants($db,$shirt,['999999999']),'ya no existe','An unknown value was accepted.');
    $first=(int)$variants[0]['id'];
    attributeReject(fn()=>inventoryGenerateVariants($db,$first,$valueIds($size,['S'])),'producto principal válido','Variants were generated under a variant.');
    $many=saveInventoryAttribute($db,null,null,['name'=>'Muchos QA','values'=>implode("\n",range(1,60))]);
    attributeReject(fn()=>inventoryGenerateVariants($db,$shirt,array_merge($valueIds($many,array_map('strval',range(1,60))),$valueIds($size,['S','M']))),'más de 100','The generation limit was not enforced.');
    $stocked=$product('Stocked QA '.bin2hex(random_bytes(3)));
    $db->exec("INSERT INTO inventory_warehouses(name) VALUES('Attribute warehouse QA')");$w=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO inventory_locations(name,warehouse_id,location_type) VALUES('Attribute A',?,'internal')")->execute([$w]);$loc=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO inventory_stock(product_id,location_id,quantity) VALUES(?,?,3)')->execute([$stocked,$loc]);
    attributeReject(fn()=>inventoryGenerateVariants($db,$stocked,$valueIds($size,['S'])),'inmovilizado','A parent with stock received generated variants.');
    $q=$db->prepare('SELECT COUNT(*) FROM inventory_products WHERE parent_product_id=?');$q->execute([$stocked]);attributeAssert((int)$q->fetchColumn()===0,'A failed generation left variants behind.');
    $manual=$product('Taza QA '.bin2hex(random_bytes(3)));
    $q=$db->prepare('SELECT name FROM inventory_products WHERE id=?');$q->execute([$manual]);$manualName=$q->fetchColumn();
    inventoryCreateVariant($db,['parent_product_id'=>(string)$manual,'name'=>$manualName.' - S']);
    attributeReject(fn()=>inventoryGenerateVariants($db,$manual,$valueIds($size,['S'])),'sin atributos','A manual variant with the same name was duplicated.');
    echo "PASS: attributes, values, combinations, copied settings, labels, skipped duplicates, protected values, limits, stock guard and rollback.\n";

    echo "RUN HTTP pages and permissions\n";
    $password=bin2hex(random_bytes(12));$login='attribute.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);createFirstAdministrator($db,['name'=>'Attribute QA','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $cookie=tempnam(sys_get_temp_dir(),'attribute-cookie-');[, $html]=authTestRequest($s,'/login.php',$cookie);authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password]);
    [$code,$list]=authTestRequest($s,'/modules/inventario/variantes.php?parent_id='.$shirt,$cookie);attributeAssert($code===200&&str_contains($list,'Talla QA: M')&&str_contains($list,'Generar variantes'),'The variant list does not show attributes.');
    [$code,$page]=authTestRequest($s,'/modules/inventario/variantes.php?attributes=1&new_attribute=1',$cookie);attributeAssert($code===200&&str_contains($page,'Color QA'),'The attribute page failed.');
    [$code,,$location]=authTestRequest($s,'/modules/inventario/variantes.php?attributes=1&new_attribute=1',$cookie,['csrf'=>authTestToken($page),'action'=>'save_attribute','version'=>'0','name'=>'Material QA','values'=>"Algodón\nLino"]);
    attributeAssert($code===303&&str_contains((string)$location,'attribute='),'Saving an attribute over HTTP failed ('.$code.').');
    $material=(int)$db->query("SELECT id FROM inventory_attributes WHERE name='Material QA'")->fetchColumn();
    [$code,$form]=authTestRequest($s,'/modules/inventario/variantes.php?generate=1',$cookie);attributeAssert($code===200&&str_contains($form,'data-variant-generate'),'The generation page failed.');
    $mug=$product('Bolso QA '.bin2hex(random_bytes(3)));
    [$code,,$location]=authTestRequest($s,'/modules/inventario/variantes.php?generate=1',$cookie,['csrf'=>authTestToken($form),'action'=>'generate_variants','parent_id'=>(string)$mug,'values'=>$valueIds($material,['Algodón','Lino'])]);
    $q=$db->prepare('SELECT COUNT(*) FROM inventory_products WHERE parent_product_id=?');$q->execute([$mug]);
    attributeAssert($code===303&&(int)$q->fetchColumn()===2,'Generating over HTTP failed ('.$code.').');
    [$code,$html]=authTestRequest($s,'/modules/inventario/variantes.php?generate=1',$cookie,['csrf'=>authTestToken($form),'action'=>'generate_variants','parent_id'=>(string)$mug,'values'=>[]]);
    attributeAssert($code===422&&str_contains($html,'al menos un valor'),'An invalid generation did not explain the error.');
    attributeAssert(authTestRequest($s,'/modules/inventario/variantes.php?generate=1',$cookie,['csrf'=>'invalid','action'=>'generate_variants','parent_id'=>(string)$mug,'values'=>$valueIds($material,['Lino'])])[0]===403,'CSRF accepted.');
    $db->exec("INSERT INTO access_groups(name) VALUES('Attribute read-only QA')");$group=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO access_group_permissions(group_id,permission_code,record_scope) VALUES(?,'inventario.products.read','all')")->execute([$group]);
    $limited='attribute.read.'.bin2hex(random_bytes(4));$db->prepare('INSERT INTO auth_users(name,login,password_hash,must_change_password) VALUES(?,?,?,0)')->execute(['Attribute reader',$limited,password_hash($password,PASSWORD_DEFAULT)]);$user=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO auth_user_groups(user_id,group_id) VALUES(?,?)')->execute([$user,$group]);$db->prepare('INSERT INTO company_user_access(user_id,company_id) VALUES(?,1)')->execute([$user]);
    $readCookie=tempnam(sys_get_temp_dir(),'attribute-reader-');
    try{
        [, $html]=authTestRequest($s,'/login.php',$readCookie);authTestRequest($s,'/login.php',$readCookie,['csrf'=>authTestToken($html),'login'=>$limited,'password'=>$password]);
        [$code,$html]=authTestRequest($s,'/modules/inventario/variantes.php?attributes=1&attribute='.$material,$readCookie);attributeAssert($code===200&&!str_contains($html,'Guardar atributo')&&!str_contains($html,'variantes.php?generate=1'),'Read-only user can edit attributes.');
        attributeAssert(authTestRequest($s,'/modules/inventario/variantes.php?generate=1',$readCookie,['csrf'=>authTestToken($html),'action'=>'generate_variants','parent_id'=>(string)$mug,'values'=>$valueIds($material,['Lino'])])[0]===403,'Read-only user generated variants.');
    }finally{unlink($readCookie);}
    echo "PASS: list labels, attribute form, generation form, errors, CSRF and read-only permissions over HTTP.\n";
}finally{if($cookie&&is_file($cookie))unlink($cookie);stopAuthTestServer($s);}
