<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/inventory-operations-repository.php';
require_once dirname(__DIR__).'/php/operation-status-repository.php';
require_once dirname(__DIR__).'/php/inventory-adjustments.php';
function consumableAssert(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
function consumableReject(callable $fn,string $expected,string $message):void{
    try{$fn();}catch(InvalidArgumentException $e){if(!str_contains($e->getMessage(),$expected))throw new RuntimeException($message.' Mensaje: '.$e->getMessage());return;}
    throw new RuntimeException($message);
}
$s=startAuthTestServer();$cookie=null;
try{
    $db=$s['db'];
    echo "RUN migration repeated\n";
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261206174917_producto_consumible.php';$migration($db);$migration($db);
    consumableAssert((int)$db->query('SELECT COUNT(*) FROM inventory_products WHERE consumable<>0')->fetchColumn()===0,'Existing products became consumables.');
    $product=static function(string $type,string $tracking='none')use($db):int{
        [$data,$errors]=validateInventoryProduct(['name'=>'Consumable QA '.bin2hex(random_bytes(5)),'sale_enabled'=>'1','purchase_enabled'=>'1','product_type'=>$type,'sale_price'=>'3','cost_price'=>'1','currency_code'=>'USD','tracking_mode'=>$tracking]);
        if($errors)throw new InvalidArgumentException(implode(' ',$errors));return saveInventoryProduct($db,$data,null);
    };
    $row=static function(int $id)use($db):array{$q=$db->prepare('SELECT product_type,consumable,tracking_mode FROM inventory_products WHERE id=?');$q->execute([$id]);return $q->fetch();};
    echo "RUN product type rules\n";
    $consumable=$product('consumable');$storable=$product('goods');
    consumableAssert($row($consumable)==['product_type'=>'goods','consumable'=>1,'tracking_mode'=>'none'],'Consumable was not stored as goods without stock control.');
    consumableAssert((int)$row($storable)['consumable']===0,'Storable product became consumable.');
    consumableReject(fn()=>$product('consumable','lot'),'no lleva lotes','A consumable accepted lot tracking.');
    [$data]=validateInventoryProduct(['name'=>'Kept QA '.bin2hex(random_bytes(4)),'sale_enabled'=>'1','purchase_enabled'=>'1','sale_price'=>'3','cost_price'=>'1','currency_code'=>'USD']);unset($data['product_type'],$data['consumable']);
    $q=$db->prepare('SELECT name FROM inventory_products WHERE id=?');$q->execute([$consumable]);$data['name']=$q->fetchColumn();$data['product_type']='goods';
    saveInventoryProduct($db,$data,$consumable);consumableAssert((int)$row($consumable)['consumable']===1,'Saving without a type change lost the consumable flag.');
    [$service]=validateInventoryProduct(['name'=>'Service QA '.bin2hex(random_bytes(4)),'product_type'=>'service','sale_enabled'=>'1','purchase_enabled'=>'0','sale_price'=>'1','currency_code'=>'USD']);
    consumableAssert((int)$row(saveInventoryProduct($db,$service,null))['consumable']===0,'A service kept the consumable flag.');

    echo "RUN deliveries without availability\n";
    $db->exec("INSERT INTO inventory_warehouses(name) VALUES('Consumable warehouse QA')");$warehouse=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO inventory_locations(name,warehouse_id,location_type) VALUES('Consumable A',?,'internal')")->execute([$warehouse]);$location=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO inventory_locations(name,location_type) VALUES('Consumable customers','customer')")->execute();$customerLocation=(int)$db->lastInsertId();
    $q=$db->query("SELECT id FROM contact_types WHERE system_key='client'");$db->prepare('INSERT INTO contacts(name,type_id,partner_location_id) VALUES(?,?,?)')->execute(['Consumable customer',$q->fetchColumn(),$customerLocation]);$customer=(int)$db->lastInsertId();
    $delivery=static function(int $product,string $qty)use($db,$customer,$location,$customerLocation,$warehouse):int{
        return saveInventoryOperation($db,['operation_type'=>'delivery','scheduled_date'=>trackingToday(),'contact_id'=>$customer,'notes'=>'','source_location_id'=>$location,'destination_location_id'=>$customerLocation,'source_warehouse_id'=>$warehouse,'destination_warehouse_id'=>null],null,null,[['product_id'=>$product,'demand'=>$qty,'quantity'=>$qty,'tracking'=>[]]]);
    };
    $out=$delivery($consumable,'5');transitionInventoryOperation($db,$out,1,'confirm_operation');transitionInventoryOperation($db,$out,2,'check_ready');
    $q=$db->prepare('SELECT COUNT(*) FROM inventory_reservations WHERE operation_id=?');$q->execute([$out]);consumableAssert((int)$q->fetchColumn()===0,'A consumable reserved stock.');
    validateInventoryStockOperation($db,$out,3);
    consumableAssert(inventoryAdjustmentTheoretical($db,$consumable,null,$location)==='-5.00','A consumable delivery without stock did not post.');
    $blocked=$delivery($storable,'5');transitionInventoryOperation($db,$blocked,1,'confirm_operation');
    consumableReject(fn()=>transitionInventoryOperation($db,$blocked,2,'check_ready'),'No hay cantidad suficiente','A storable product skipped the availability check.');

    echo "RUN adjustments exclude consumables\n";
    consumableReject(fn()=>saveInventoryAdjustment($db,['location_id'=>$location,'adjustment_date'=>trackingToday(),'reason'=>'','notes'=>''],null,null,[['product_id'=>$consumable,'lot_name'=>null,'expiration_date'=>null,'counted_quantity'=>'1.00']]),'consumible','A consumable was counted in an adjustment.');
    $adjustment=saveInventoryAdjustment($db,['location_id'=>$location,'adjustment_date'=>trackingToday(),'reason'=>'','notes'=>''],null,null,[]);
    $q=$db->prepare('SELECT version FROM inventory_adjustments WHERE id=?');$q->execute([$adjustment]);inventoryAdjustmentLoadStock($db,$adjustment,(int)$q->fetchColumn());
    consumableAssert(!array_filter(loadInventoryAdjustment($db,$adjustment)['lines'],static fn($l)=>(int)$l['product_id']===$consumable),'Loading stock added a consumable.');

    echo "RUN product form over HTTP\n";
    $password=bin2hex(random_bytes(12));$login='consumable.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);createFirstAdministrator($db,['name'=>'Consumable QA','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $cookie=tempnam(sys_get_temp_dir(),'consumable-cookie-');[, $html]=authTestRequest($s,'/login.php',$cookie);authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password]);
    [$code,$form]=authTestRequest($s,'/modules/inventario/index.php?id='.$consumable,$cookie);
    consumableAssert($code===200&&str_contains($form,'<option value="consumable" selected>Consumible</option>'),'The product form does not show the consumable type.');
    [$code,$form]=authTestRequest($s,'/modules/inventario/index.php?new=1',$cookie);
    $httpName='HTTP consumable '.bin2hex(random_bytes(3));
    [$code]=authTestRequest($s,'/modules/inventario/index.php?new=1',$cookie,['csrf'=>authTestToken($form),'action'=>'save_product','name'=>$httpName,'sale_enabled'=>'1','purchase_enabled'=>'1','sale_price'=>'2','cost_price'=>'1','product_type'=>'consumable','invoice_policy'=>'delivered','currency_code'=>'USD','tracking_mode'=>'none','commission_type'=>'none']);
    $q=$db->prepare('SELECT consumable FROM inventory_products WHERE name=?');$q->execute([$httpName]);
    consumableAssert($code===303&&$q->fetchColumn()===1,'Creating a consumable over HTTP failed ('.$code.').');
    echo "PASS: consumable products: migration, type mapping, kept flag, no tracking, deliveries without stock or reservations, storable unchanged, excluded from adjustments, HTTP form.\n";
}finally{if($cookie&&is_file($cookie))unlink($cookie);stopAuthTestServer($s);}
