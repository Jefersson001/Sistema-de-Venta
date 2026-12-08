<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/commerce-repository.php';
require_once dirname(__DIR__).'/php/inventory-stock-repository.php';
require_once dirname(__DIR__).'/php/operation-status-repository.php';
require_once dirname(__DIR__).'/php/inventory-uom.php';
function uomAssert(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
function uomReject(callable $fn,string $expected,string $message):void{
    try{$fn();}catch(InvalidArgumentException $e){if(!str_contains($e->getMessage(),$expected))throw new RuntimeException($message.' Mensaje: '.$e->getMessage());return;}
    throw new RuntimeException($message);
}
$s=startAuthTestServer();$cookie=null;
try{
    $db=$s['db'];
    echo "RUN migration repeated\n";
    $db->prepare("INSERT INTO inventory_products(name,product_type) VALUES('UoM legacy QA','goods')")->execute();$legacy=(int)$db->lastInsertId();
    $db->exec('UPDATE inventory_products SET uom_id=NULL WHERE id='.$legacy);
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261206180430_unidades_medida.php';$migration($db);$migration($db);
    $companies=(int)$db->query('SELECT COUNT(*) FROM business_company')->fetchColumn();
    uomAssert((int)$db->query('SELECT COUNT(*) FROM inventory_uoms')->fetchColumn()===10*$companies,'The default units were not seeded once per company.');
    uomAssert((int)$db->query('SELECT COUNT(*) FROM inventory_products WHERE uom_id IS NULL')->fetchColumn()===0,'Existing products were left without a unit.');
    $unit=inventoryEnsureUoms($db);
    uomAssert((int)$db->query('SELECT uom_id FROM inventory_products WHERE id='.$legacy)->fetchColumn()===$unit,'The legacy product did not get «Unidad».');
    $uom=static function(string $key)use($db):int{$q=$db->prepare('SELECT id FROM inventory_uoms WHERE system_key=? AND company_id=COALESCE(@nexo_company_id,1)');$q->execute([$key]);return (int)$q->fetchColumn();};

    echo "RUN product units\n";
    $base=['sale_enabled'=>'1','purchase_enabled'=>'1','sale_price'=>'3','cost_price'=>'1.50','currency_code'=>'USD','product_type'=>'goods'];
    $save=static function(array $input,?int $id=null)use($db,$base):int{[$data,$errors]=validateInventoryProduct($input+$base);if($errors)throw new InvalidArgumentException(implode(' ',$errors));return saveInventoryProduct($db,$data,$id);};
    $plain=$save(['name'=>'UoM default QA']);
    uomAssert((int)$db->query('SELECT uom_id FROM inventory_products WHERE id='.$plain)->fetchColumn()===$unit,'A new product did not default to «Unidad».');
    uomReject(fn()=>$save(['name'=>'UoM mixed QA','uom_id'=>(string)$unit,'purchase_uom_id'=>(string)$uom('kg')]),'misma categoría','A purchase unit of another category was accepted.');
    $eggs=$save(['name'=>'Huevos UoM QA','uom_id'=>(string)$unit,'purchase_uom_id'=>(string)$uom('dozen')]);
    uomAssert(inventoryProductPurchaseUom($db,$eggs)===[$uom('dozen'),'12.000000','Docena'],'The purchase factor of a dozen is not 12.');
    $same=$save(['name'=>'UoM same QA','uom_id'=>(string)$unit,'purchase_uom_id'=>(string)$unit]);
    uomAssert($db->query('SELECT purchase_uom_id FROM inventory_products WHERE id='.$same)->fetchColumn()===null,'Same purchase unit was stored instead of «igual».');

    echo "RUN purchase in dozens, stock in units\n";
    $db->exec("INSERT INTO inventory_warehouses(name) VALUES('UoM QA')");$warehouse=(int)$db->lastInsertId();$locations=[];
    foreach(['internal','supplier'] as $type){$db->prepare('INSERT INTO inventory_locations(name,location_type,warehouse_id) VALUES(?,?,?)')->execute(['UoM '.$type,$type,$type==='internal'?$warehouse:null]);$locations[$type]=(int)$db->lastInsertId();}
    $db->prepare("INSERT INTO contacts(name,type_id,partner_location_id) SELECT 'UoM supplier',id,? FROM contact_types WHERE system_key='supplier'")->execute([$locations['supplier']]);$supplier=(int)$db->lastInsertId();
    $header=['order_date'=>trackingToday(),'payment_term_id'=>null,'invoice_address'=>'Dirección QA','currency_code'=>'USD','currency_primary_code'=>'USD','currency_alternate_code'=>'VES','exchange_rate'=>'100','base_amount'=>'48.00','tax_amount'=>'0','total_amount'=>'48.00','supplier_id'=>$supplier,'order_type'=>'receipt','destination_location_id'=>$locations['internal']];
    $line=['product_id'=>$eggs,'product_name'=>'Huevos UoM QA','quantity'=>'2','unit_price'=>'24','tax_id'=>null,'tax_name'=>null,'tax_rate'=>'0','tax_amount'=>'0','base_amount'=>'48.00','total_amount'=>'48.00','product_type'=>'goods','invoice_policy'=>'delivered','unit_cost'=>'2'];
    $order=savePurchaseOrder($db,$header,[$line],null,null);
    $saved=loadPurchaseOrder($db,$order)['lines'][0];
    uomAssert((int)$saved['uom_id']===$uom('dozen')&&$saved['uom_factor']==='12.000000'&&$saved['uom_name']==='Docena','The purchase line did not freeze its unit and factor.');
    uomReject(fn()=>$save(['name'=>'Huevos UoM QA','uom_id'=>(string)$unit,'purchase_uom_id'=>''],$eggs),'borrador','The purchase unit changed with a draft order.');
    transitionPurchaseOrder($db,$order,1,'purchase');
    $receipt=createPurchaseReceipt($db,$order);
    $opLine=loadInventoryOperationLines($db,$receipt)[0];
    uomAssert(bccomp($opLine['demand'],'24',2)===0,'The receipt demand was not converted to units ('.$opLine['demand'].').');
    $db->prepare('UPDATE inventory_operation_lines SET quantity=12 WHERE id=?')->execute([$opLine['id']]);
    $version=static function(int $id)use($db):int{$q=$db->prepare('SELECT version FROM inventory_operations WHERE id=?');$q->execute([$id]);return (int)$q->fetchColumn();};
    transitionInventoryOperation($db,$receipt,$version($receipt),'confirm_operation');transitionInventoryOperation($db,$receipt,$version($receipt),'check_ready');
    validateInventoryStockOperation($db,$receipt,$version($receipt));
    uomAssert(bccomp((string)$db->query('SELECT quantity FROM inventory_stock WHERE product_id='.$eggs.' AND location_id='.$locations['internal'])->fetchColumn(),'12',2)===0,'Receiving a dozen did not add 12 units.');
    uomAssert((string)$db->query('SELECT cost_price FROM inventory_products WHERE id='.$eggs)->fetchColumn()==='2.00','The unit cost was not the dozen price divided by 12.');
    $progress=commerceLineProgress($db,'purchase',$order)[0];
    uomAssert($progress['moved']==='1.000'&&$progress['pending']==='1.000'&&$progress['pending_base']==='12.00'&&$progress['to_invoice']==='1.00','Progress is not reported in dozens: '.json_encode($progress));
    uomReject(fn()=>$save(['name'=>'Huevos UoM QA','uom_id'=>(string)$uom('kg')],$eggs),'no se puede cambiar su unidad','The stock unit changed after moves.');
    $links=commerceLinks($db,'purchase',$order);uomAssert($links['can_stock']&&$links['can_invoice'],'The order does not offer the remaining receipt and invoice.');
    $backorder=createPurchaseReceipt($db,$order);
    uomAssert($backorder!==$receipt&&bccomp(loadInventoryOperationLines($db,$backorder)[0]['demand'],'12',2)===0,'The remaining receipt is not 12 units.');
    $bill=createCommerceInvoice($db,'purchase',$order);
    $q=$db->prepare('SELECT quantity,unit_price FROM accounting_invoice_lines WHERE invoice_id=?');$q->execute([$bill]);$billLine=$q->fetch();
    uomAssert(bccomp($billLine['quantity'],'1',2)===0&&bccomp($billLine['unit_price'],'24',2)===0,'The bill is not one dozen at 24: '.json_encode($billLine));
    uomAssert(loadInventoryProductIndicators($db,$eggs)['purchased']==='24.00','The purchased indicator is not shown in units.');

    echo "RUN direct purchases keep the product unit\n";
    uomAssert(inventoryProductPurchaseUom($db,$eggs,false)[1]==='1.000000','Direct purchases used the purchase unit.');

    echo "RUN unit catalog rules\n";
    $dozen=$uom('dozen');$q=$db->prepare('SELECT version FROM inventory_uoms WHERE id=?');$q->execute([$dozen]);$dozenVersion=(int)$q->fetchColumn();
    uomReject(fn()=>saveInventoryUom($db,$dozen,$dozenVersion,['name'=>'Docena','category'=>'Unidades','factor'=>'10','active'=>'1']),'no se puede cambiar','The factor of a unit in use changed.');
    uomReject(fn()=>saveInventoryUom($db,$unit,1,['name'=>'Unidad','category'=>'Unidades','factor'=>'1','active'=>'0']),'no se puede archivar','«Unidad» was archived.');
    uomReject(fn()=>saveInventoryUom($db,null,null,['name'=>'Caja','category'=>'Unidades','factor'=>'0','active'=>'1']),'mayor que 0','A zero factor was accepted.');

    echo "RUN HTTP pages\n";
    $password=bin2hex(random_bytes(12));$login='uom.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);createFirstAdministrator($db,['name'=>'UoM QA','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $cookie=tempnam(sys_get_temp_dir(),'uom-cookie-');[, $html]=authTestRequest($s,'/login.php',$cookie);authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password]);
    [$code,$html]=authTestRequest($s,'/modules/inventario/index.php?id='.$eggs,$cookie);
    uomAssert($code===200&&str_contains($html,'name="purchase_uom_id"')&&preg_match('/<option value="'.$dozen.'" selected>Docena<\/option>/',$html)===1,'The product form does not show the purchase unit.');
    [$code,$html]=authTestRequest($s,'/modules/inventario/unidades.php',$cookie);
    uomAssert($code===200&&str_contains($html,'Kilogramo')&&str_contains($html,'Unidades de medida'),'The units page is not available ('.$code.').');
    [$code,$html]=authTestRequest($s,'/modules/inventario/unidades.php?new=1',$cookie);
    [$code,,$location]=authTestRequest($s,'/modules/inventario/unidades.php?new=1',$cookie,['csrf'=>authTestToken($html),'action'=>'save_uom','name'=>'Caja x24','category'=>'Unidades','factor'=>'24','active'=>'1']);
    uomAssert($code===303&&(int)$db->query("SELECT COUNT(*) FROM inventory_uoms WHERE name='Caja x24'")->fetchColumn()===1,'Creating a unit over HTTP failed ('.$code.').');
    [$code,$html]=authTestRequest($s,'/modules/inventario/configuracion.php',$cookie);uomAssert($code===200&&str_contains($html,'unidades.php'),'Configuration does not link the units page.');
    [$code,$html]=authTestRequest($s,'/modules/compras/index.php?id='.$order,$cookie);uomAssert($code===200&&str_contains($html,'data-order-uom>Docena<'),'The purchase order does not show the purchase unit.');
    foreach(['&progress=receipt','&progress=invoice','&pending=1'] as $filter){[$code]=authTestRequest($s,'/modules/compras/index.php?status=all'.$filter,$cookie);uomAssert($code===200,'Purchase filter failed: '.$filter);}
    [$code,$html]=authTestRequest($s,'/modules/inventario/informes.php?view=purchased&product_id='.$eggs,$cookie);uomAssert($code===200&&str_contains($html,'24.00'),'The purchased report is not in units.');
    echo "PASS: units of measure: repeated migration, defaults, same-category purchase unit, frozen line factor, receipt and cost conversion, progress and bill in purchase unit, locked unit after moves, catalog rules, HTTP pages and filters.\n";
}finally{if($cookie&&is_file($cookie))unlink($cookie);stopAuthTestServer($s);}
