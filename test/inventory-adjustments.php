<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/inventory-operations-repository.php';
require_once dirname(__DIR__).'/php/operation-status-repository.php';
require_once dirname(__DIR__).'/php/inventory-adjustments.php';
require_once dirname(__DIR__).'/php/product-variants-repository.php';
function adjustAssert(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
function adjustReject(callable $fn,string $expected,string $message):void{
    try{$fn();}catch(InvalidArgumentException $e){if($expected!==''&&!str_contains($e->getMessage(),$expected))throw new RuntimeException($message.' Mensaje: '.$e->getMessage());return;}
    throw new RuntimeException($message);
}
$s=startAuthTestServer();$cookie=null;
try{
    $db=$s['db'];
    echo "RUN migration repeated over existing data\n";
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261206165518_ajustes_inventario.php';$migration($db);$migration($db);
    foreach($db->query('SELECT id FROM business_company')->fetchAll(PDO::FETCH_COLUMN) as $company){
        $q=$db->prepare("SELECT COUNT(*) FROM inventory_locations WHERE company_id=? AND system_key='inventory_loss' AND location_type='inventory'");$q->execute([$company]);
        adjustAssert((int)$q->fetchColumn()===1,'Each company needs exactly one loss location after repeated migrations.');
    }
    adjustAssert((bool)$db->query("SELECT 1 FROM company_schema_tables WHERE table_name='inventory_adjustment_lines'")->fetchColumn(),'Adjustment lines are not company tables.');
    $loss=inventoryLossLocation($db);

    $product=static function(string $mode,bool $expiry=false,string $type='goods')use($db):int{
        [$data,$errors]=validateInventoryProduct(['name'=>'Adjust QA '.bin2hex(random_bytes(5)),'sale_enabled'=>'1','purchase_enabled'=>'1','product_type'=>$type,'sale_price'=>'10','cost_price'=>'5','currency_code'=>'USD','tracking_mode'=>$mode,'expiration_enabled'=>$expiry?'1':'0']);
        adjustAssert(!$errors,implode(' ',$errors));return saveInventoryProduct($db,$data,null);
    };
    $db->exec("INSERT INTO inventory_warehouses(name) VALUES('Adjust warehouse QA')");$warehouse=(int)$db->lastInsertId();$locations=[];
    foreach(['A'=>'internal','B'=>'internal','Supplier'=>'supplier','Customer'=>'customer'] as $name=>$kind){$db->prepare('INSERT INTO inventory_locations(name,warehouse_id,location_type) VALUES(?,?,?)')->execute(['Adjust '.$name,$kind==='internal'?$warehouse:null,$kind]);$locations[$name]=(int)$db->lastInsertId();}
    $contacts=[];foreach(['Supplier'=>'supplier','Customer'=>'client'] as $name=>$type){$q=$db->prepare('SELECT id FROM contact_types WHERE system_key=?');$q->execute([$type]);$db->prepare('INSERT INTO contacts(name,type_id,partner_location_id) VALUES(?,?,?)')->execute(['Adjust '.$name,$q->fetchColumn(),$locations[$name]]);$contacts[$name]=(int)$db->lastInsertId();}
    $operation=static function(string $type,int $product,string $qty,array $tracking=[],?int $source=null,?int $destination=null)use($db,$warehouse,$locations,$contacts):int{
        $source??=$locations[$type==='receipt'?'Supplier':'A'];$destination??=$locations[$type==='delivery'?'Customer':'A'];
        return saveInventoryOperation($db,['operation_type'=>$type,'scheduled_date'=>trackingToday(),'contact_id'=>$type==='internal'?null:$contacts[$type==='receipt'?'Supplier':'Customer'],'notes'=>'Adjust QA','source_location_id'=>$source,'destination_location_id'=>$destination,
            'source_warehouse_id'=>in_array($source,[$locations['A'],$locations['B']],true)?$warehouse:null,'destination_warehouse_id'=>in_array($destination,[$locations['A'],$locations['B']],true)?$warehouse:null],null,null,[['product_id'=>$product,'demand'=>$qty,'quantity'=>$qty,'tracking'=>$tracking]]);
    };
    $ready=static function(int $id)use($db):void{transitionInventoryOperation($db,$id,1,'confirm_operation');transitionInventoryOperation($db,$id,2,'check_ready');};
    $finish=static function(int $id)use($db,$ready):void{$ready($id);validateInventoryStockOperation($db,$id,3);};
    $stock=static function(int $product,int $location)use($db):string{return inventoryAdjustmentTheoretical($db,$product,null,$location);};
    $lotId=static function(int $product,string $name)use($db):int{$q=$db->prepare('SELECT id FROM inventory_lots WHERE product_id=? AND name=?');$q->execute([$product,$name]);return (int)$q->fetchColumn();};
    $lotStock=static function(int $product,string $name,int $location)use($db,$lotId):string{$lot=$lotId($product,$name);return $lot?inventoryAdjustmentTheoretical($db,$product,$lot,$location):'0.00';};
    $catalog=static function()use($db):array{return $db->query("SELECT id,name,tracking_mode,expiration_enabled FROM inventory_products p WHERE product_type='goods' AND ".inventoryConcreteCondition('p'))->fetchAll();};
    $locationRows=inventoryAdjustmentLocations(loadStorageRelations($db));
    $save=static function(array $lines,?int $id=null,?int $version=null,?int $location=null)use($db,$locations,$catalog,$locationRows):int{
        [$data,$errors]=validateInventoryAdjustment(['location_id'=>(string)($location??$locations['A']),'adjustment_date'=>trackingToday(),'reason'=>'Conteo QA','notes'=>''],$locationRows);
        [$rows,$lineErrors]=validateInventoryAdjustmentLines($lines,$catalog());$errors=array_merge($errors,$lineErrors);
        if($errors)throw new InvalidArgumentException(implode(' ',$errors));
        return saveInventoryAdjustment($db,$data,$id,$version,$rows);
    };
    $version=static function(int $id)use($db):int{$q=$db->prepare('SELECT version FROM inventory_adjustments WHERE id=?');$q->execute([$id]);return (int)$q->fetchColumn();};

    $plain=$product('none');$lotProduct=$product('lot',true);$serial=$product('serial');$service=$product('none',false,'service');
    $date=(new DateTimeImmutable(trackingToday()))->modify('+90 days')->format('Y-m-d');
    $finish($operation('receipt',$plain,'10'));
    $finish($operation('receipt',$lotProduct,'8',[['name'=>'LOT-1','quantity'=>'5','expiration_date'=>$date],['name'=>'LOT-2','quantity'=>'3','expiration_date'=>$date]]));
    $finish($operation('receipt',$serial,'2',[['name'=>'SER-1','quantity'=>'1'],['name'=>'SER-2','quantity'=>'1']]));

    echo "RUN count validation\n";
    adjustReject(fn()=>$save([['product_id'=>(string)$service,'counted_quantity'=>'1']]),'almacenable','A service was accepted in a count.');
    adjustReject(fn()=>$save([['product_id'=>(string)$plain,'lot_name'=>'X','counted_quantity'=>'1']]),'no usa lotes','An untracked product accepted a lot.');
    adjustReject(fn()=>$save([['product_id'=>(string)$lotProduct,'counted_quantity'=>'1']]),'lote o número de serie','A tracked product was counted without its lot.');
    adjustReject(fn()=>$save([['product_id'=>(string)$serial,'lot_name'=>'SER-1','counted_quantity'=>'2']]),'0 o 1','A serial was counted twice.');
    adjustReject(fn()=>$save([['product_id'=>(string)$plain,'counted_quantity'=>'1'],['product_id'=>(string)$plain,'counted_quantity'=>'2']]),'otra línea','Duplicated count lines were accepted.');
    adjustReject(fn()=>$save([['product_id'=>(string)$plain,'counted_quantity'=>'-1']]),'no negativa','A negative count was accepted.');
    adjustReject(fn()=>$save([['product_id'=>(string)$plain,'counted_quantity'=>'1']],null,null,$locations['Supplier']),'ubicación interna','A count was accepted on an external location.');
    adjustReject(fn()=>$save([['product_id'=>(string)$lotProduct,'lot_name'=>'LOT-1','expiration_date'=>'2099-01-01','counted_quantity'=>'5']]),'vencimiento','A different expiry was accepted for an existing lot.');
    $template=$product('none');inventoryCreateVariant($db,['parent_product_id'=>(string)$template,'name'=>'Variante QA']);
    adjustReject(fn()=>saveInventoryAdjustment($db,['location_id'=>$locations['A'],'adjustment_date'=>trackingToday(),'reason'=>'','notes'=>''],null,null,[['product_id'=>$template,'lot_name'=>null,'expiration_date'=>null,'counted_quantity'=>'1.00']]),'plantilla','A variant template was counted.');

    echo "RUN count, load stock and apply with lots and serials\n";
    $adjustment=$save([
        ['product_id'=>(string)$plain,'counted_quantity'=>'7'],
        ['product_id'=>(string)$lotProduct,'lot_name'=>'LOT-1','counted_quantity'=>'6'],
        ['product_id'=>(string)$lotProduct,'lot_name'=>'LOT-2','counted_quantity'=>'0'],
        ['product_id'=>(string)$lotProduct,'lot_name'=>'LOT-NEW','expiration_date'=>$date,'counted_quantity'=>'2'],
        ['product_id'=>(string)$serial,'lot_name'=>'SER-1','counted_quantity'=>'0'],
        ['product_id'=>(string)$serial,'lot_name'=>'SER-9','counted_quantity'=>'1'],
    ]);
    $record=loadInventoryAdjustment($db,$adjustment);
    adjustAssert(str_starts_with((string)$record['name'],'AJU/')&&$record['status']==='draft'&&count($record['lines'])===6,'Saved adjustment header or lines are wrong.');
    adjustAssert(array_column($record['lines'],'theoretical_quantity')===['10.00','5.00','3.00','0.00','1.00','0.00'],'Theoretical quantities are wrong: '.implode(',',array_column($record['lines'],'theoretical_quantity')));
    adjustAssert($stock($plain,$locations['A'])==='10.00'&&!$lotId($lotProduct,'LOT-NEW'),'Saving a count changed stock or created lots.');
    $added=inventoryAdjustmentLoadStock($db,$adjustment,$version($adjustment));
    $record=loadInventoryAdjustment($db,$adjustment);
    adjustAssert($added===1&&count($record['lines'])===7&&$record['lines'][6]['lot_name']==='SER-2'&&$record['lines'][6]['counted_quantity']===null,'Loading stock did not add only the missing serial.');
    adjustAssert(inventoryAdjustmentLoadStock($db,$adjustment,$version($adjustment))===0,'Loading stock twice duplicated lines.');
    adjustReject(fn()=>applyInventoryAdjustment($db,$adjustment,$version($adjustment)-1),'otra ventana','A stale version was applied.');
    $changed=applyInventoryAdjustment($db,$adjustment,$version($adjustment));
    adjustAssert($changed===6,'Unexpected number of changed lines: '.$changed);
    adjustAssert($stock($plain,$locations['A'])==='7.00'&&$stock($plain,$loss)==='3.00','Untracked loss not applied.');
    adjustAssert($stock($lotProduct,$locations['A'])==='8.00'&&$stock($lotProduct,$loss)==='0.00','Lot product aggregate is wrong.');
    adjustAssert($lotStock($lotProduct,'LOT-1',$locations['A'])==='6.00'&&$lotStock($lotProduct,'LOT-2',$locations['A'])==='0.00'&&$lotStock($lotProduct,'LOT-NEW',$locations['A'])==='2.00','Lot balances are wrong.');
    $q=$db->prepare('SELECT expiration_date FROM inventory_lots WHERE id=?');$q->execute([$lotId($lotProduct,'LOT-NEW')]);adjustAssert($q->fetchColumn()===$date,'New lot lost its expiry.');
    adjustAssert($stock($serial,$locations['A'])==='2.00'&&$lotStock($serial,'SER-1',$locations['A'])==='0.00'&&$lotStock($serial,'SER-9',$locations['A'])==='1.00'&&$lotStock($serial,'SER-2',$locations['A'])==='1.00','Serial balances are wrong.');
    foreach([$plain,$lotProduct,$serial] as $pid){$q=$db->prepare('SELECT COALESCE(SUM(quantity),0) FROM inventory_stock_moves WHERE product_id=?');$q->execute([$pid]);adjustAssert(bccomp((string)$q->fetchColumn(),'0',2)===0,'Stock moves are unbalanced.');}
    foreach([$lotProduct,$serial] as $pid){
        $a=$db->prepare("SELECT COALESCE(SUM(s.quantity),0) FROM inventory_stock s JOIN inventory_locations l ON l.id=s.location_id WHERE s.product_id=? AND l.location_type='internal'");$a->execute([$pid]);
        $b=$db->prepare("SELECT COALESCE(SUM(s.quantity),0) FROM inventory_lot_stock s JOIN inventory_locations l ON l.id=s.location_id WHERE s.product_id=? AND l.location_type='internal'");$b->execute([$pid]);
        adjustAssert(bccomp((string)$a->fetchColumn(),(string)$b->fetchColumn(),2)===0,'Lot balances diverged from aggregate stock.');
    }
    $record=loadInventoryAdjustment($db,$adjustment);
    adjustAssert($record['status']==='done'&&array_column($record['operations'],'name')===[$record['name'].'-E',$record['name'].'-S'],'Adjustment operations are missing.');
    adjustAssert(array_column($record['lines'],'difference')===['-3.00','1.00','-3.00','2.00','-1.00','1.00',null],'Stored differences are wrong: '.json_encode(array_column($record['lines'],'difference')));
    $q=$db->prepare("SELECT COUNT(*) FROM inventory_lot_moves m JOIN inventory_operations o ON o.id=m.operation_id WHERE o.adjustment_id=? AND m.reason='adjustment'");$q->execute([$adjustment]);adjustAssert((int)$q->fetchColumn()===10,'Lot traceability moves are missing.');
    adjustReject(fn()=>applyInventoryAdjustment($db,$adjustment,$version($adjustment)),'ya fue aplicado','An adjustment was applied twice.');
    adjustReject(fn()=>$save([['product_id'=>(string)$plain,'counted_quantity'=>'1']],$adjustment,$version($adjustment)),'ya fue aplicado','An applied adjustment was edited.');

    echo "RUN differences use stock at apply time; reservations and serial location guards\n";
    $late=$save([['product_id'=>(string)$plain,'counted_quantity'=>'7']]);
    $finish($operation('receipt',$plain,'1'));
    applyInventoryAdjustment($db,$late,$version($late));
    adjustAssert($stock($plain,$locations['A'])==='7.00'&&loadInventoryAdjustment($db,$late)['lines'][0]['difference']==='-1.00','The difference was not recalculated when applying.');
    $delivery=$operation('delivery',$plain,'5');$ready($delivery);
    $reserved=$save([['product_id'=>(string)$plain,'counted_quantity'=>'2']]);
    adjustReject(fn()=>applyInventoryAdjustment($db,$reserved,$version($reserved)),'reservadas','A count below reserved quantities was applied.');
    adjustAssert($stock($plain,$locations['A'])==='7.00','A rejected adjustment changed stock.');
    $q=$db->prepare("SELECT COUNT(*) FROM inventory_operations WHERE adjustment_id=?");$q->execute([$reserved]);adjustAssert((int)$q->fetchColumn()===0,'A rejected adjustment left operations.');
    cancelStockOperation($db,$delivery,3);applyInventoryAdjustment($db,$reserved,$version($reserved));adjustAssert($stock($plain,$locations['A'])==='2.00','Count after cancelling the reservation was not applied.');
    $lotDelivery=$operation('delivery',$lotProduct,'4',[['lot_id'=>$lotId($lotProduct,'LOT-1'),'name'=>'LOT-1','quantity'=>'4']]);$ready($lotDelivery);
    $lotReserved=$save([['product_id'=>(string)$lotProduct,'lot_name'=>'LOT-1','counted_quantity'=>'3']]);
    adjustReject(fn()=>applyInventoryAdjustment($db,$lotReserved,$version($lotReserved)),'reservadas','A lot count below its reservation was applied.');
    $elsewhere=$save([['product_id'=>(string)$serial,'lot_name'=>'SER-2','counted_quantity'=>'1']],null,null,$locations['B']);
    adjustReject(fn()=>applyInventoryAdjustment($db,$elsewhere,$version($elsewhere)),'otra ubicación','A serial present elsewhere was duplicated.');
    $empty=$save([['product_id'=>(string)$plain,'counted_quantity'=>'']]);
    adjustReject(fn()=>applyInventoryAdjustment($db,$empty,$version($empty)),'al menos una cantidad','An adjustment without counts was applied.');
    cancelInventoryAdjustment($db,$empty,$version($empty));
    adjustReject(fn()=>applyInventoryAdjustment($db,$empty,$version($empty)),'cancelado','A cancelled adjustment was applied.');
    $same=$save([['product_id'=>(string)$plain,'counted_quantity'=>'2']]);adjustAssert(applyInventoryAdjustment($db,$same,$version($same))===0,'A matching count reported changes.');
    $q=$db->prepare("SELECT COUNT(*) FROM inventory_operations WHERE adjustment_id=?");$q->execute([$same]);adjustAssert((int)$q->fetchColumn()===0,'A matching count created operations.');
    require_once dirname(__DIR__).'/php/direct-sales-operations.php';
    $q=$db->query("SELECT id FROM contact_types WHERE system_key='salesperson'");$db->prepare('INSERT INTO contacts(name,type_id,warehouse_id,location_id) VALUES(?,?,?,?)')->execute(['Adjust seller QA',$q->fetchColumn(),$warehouse,$locations['A']]);$seller=(int)$db->lastInsertId();
    $sellerStock=directDaySummary($db,$seller,trackingToday())['stock'][$plain]??null;
    $q=$db->prepare("SELECT COALESCE(SUM(m.quantity),0) FROM inventory_stock_moves m JOIN inventory_operations o ON o.id=m.operation_id WHERE o.operation_type='adjustment' AND m.product_id=? AND m.location_id=?");$q->execute([$plain,$locations['A']]);
    adjustAssert($sellerStock!==null&&$sellerStock['adjusted']===bcadd((string)$q->fetchColumn(),'0',2)&&$sellerStock['returned']==='0.00'&&$sellerStock['received']==='11.00','The seller day summary mixed adjustments with transfers: '.json_encode($sellerStock));
    echo "PASS: migration, validation, load stock, lots, new lots, serials, losses and gains, apply-time differences, reservations, cancellations.\n";

    echo "RUN HTTP pages, permissions and company isolation\n";
    $password=bin2hex(random_bytes(12));$login='adjust.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);createFirstAdministrator($db,['name'=>'Adjust QA','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $cookie=tempnam(sys_get_temp_dir(),'adjust-cookie-');[, $html]=authTestRequest($s,'/login.php',$cookie);authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password]);
    [$code,$html]=authTestRequest($s,'/modules/inventario/ajustes.php',$cookie);adjustAssert($code===200&&str_contains($html,'Ajustes de inventario')&&str_contains($html,(string)$record['name']),'Adjustment list failed.');
    [$code,$form]=authTestRequest($s,'/modules/inventario/ajustes.php?new=1',$cookie);adjustAssert($code===200&&str_contains($form,'data-adjustment-form')&&str_contains($form,'Cargar existencias'),'New adjustment form failed.');
    [$code,,$location]=authTestRequest($s,'/modules/inventario/ajustes.php?new=1',$cookie,['csrf'=>authTestToken($form),'action'=>'save_adjustment','version'=>'0','location_id'=>(string)$locations['A'],'adjustment_date'=>trackingToday(),'reason'=>'HTTP QA','notes'=>'',
        'lines'=>[['product_id'=>(string)$plain,'counted_quantity'=>'4']]]);
    adjustAssert($code===303&&preg_match('/ajustes\.php\?id=(\d+)/',(string)$location,$m)===1,'Saving over HTTP failed ('.$code.').');$httpId=(int)$m[1];
    [$code,$detail]=authTestRequest($s,'/modules/inventario/ajustes.php?id='.$httpId,$cookie);adjustAssert($code===200&&str_contains($detail,'Aplicar ajuste')&&str_contains($detail,'+2.00'),'Draft detail did not show the difference.');
    [$code]=authTestRequest($s,'/modules/inventario/ajustes.php?id='.$httpId,$cookie,['csrf'=>authTestToken($detail),'action'=>'load_adjustment_stock','version'=>(string)$version($httpId),'location_id'=>(string)$locations['A'],'adjustment_date'=>trackingToday(),'reason'=>'HTTP QA','notes'=>'',
        'lines'=>[['product_id'=>(string)$plain,'counted_quantity'=>'4']]]);
    adjustAssert($code===303&&count(loadInventoryAdjustment($db,$httpId)['lines'])>1,'Loading stock over HTTP failed.');
    [, $detail]=authTestRequest($s,'/modules/inventario/ajustes.php?id='.$httpId,$cookie);
    [$code]=authTestRequest($s,'/modules/inventario/ajustes.php?id='.$httpId,$cookie,['csrf'=>authTestToken($detail),'action'=>'apply_adjustment','version'=>(string)$version($httpId)]);
    adjustAssert($code===303&&$stock($plain,$locations['A'])==='4.00','Applying over HTTP failed.');
    [$code,$detail]=authTestRequest($s,'/modules/inventario/ajustes.php?id='.$httpId,$cookie);adjustAssert($code===200&&str_contains($detail,'Aplicado')&&!str_contains($detail,'Aplicar ajuste'),'Applied detail still offers actions.');
    [$code,$report]=authTestRequest($s,'/modules/inventario/informes.php?view=movements&product_id='.$plain.'&exact=1',$cookie);adjustAssert($code===200&&str_contains($report,'ajustes.php?id='.$httpId)&&str_contains($report,'Pérdidas de inventario'),'Movement history does not link the adjustment.');
    [$code,$lotPage]=authTestRequest($s,'/modules/inventario/lotes.php?id='.$lotId($lotProduct,'LOT-NEW'),$cookie);adjustAssert($code===200&&str_contains($lotPage,'ajustes.php?id='.$adjustment),'Lot traceability does not show the adjustment.');
    [$code,$config]=authTestRequest($s,'/modules/inventario/configuracion.php?section=locations&id='.$loss,$cookie);adjustAssert($code===200&&str_contains($config,'Pérdidas de inventario (virtual)'),'The loss location cannot be opened in configuration.');
    adjustAssert(authTestRequest($s,'/modules/inventario/ajustes.php?id='.$httpId,$cookie,['csrf'=>'invalid','action'=>'cancel_adjustment','version'=>'1'])[0]===403,'CSRF accepted.');

    $db->exec("INSERT INTO access_groups(name) VALUES('Adjust read-only QA')");$group=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO access_group_permissions(group_id,permission_code,record_scope) VALUES(?,'inventario.adjustments.read','all')")->execute([$group]);
    $limited='adjust.read.'.bin2hex(random_bytes(4));$db->prepare('INSERT INTO auth_users(name,login,password_hash,must_change_password) VALUES(?,?,?,0)')->execute(['Adjust reader',$limited,password_hash($password,PASSWORD_DEFAULT)]);$user=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO auth_user_groups(user_id,group_id) VALUES(?,?)')->execute([$user,$group]);$db->prepare('INSERT INTO company_user_access(user_id,company_id) VALUES(?,1)')->execute([$user]);
    $readCookie=tempnam(sys_get_temp_dir(),'adjust-reader-');
    try{
        [, $html]=authTestRequest($s,'/login.php',$readCookie);authTestRequest($s,'/login.php',$readCookie,['csrf'=>authTestToken($html),'login'=>$limited,'password'=>$password]);
        $draft=$save([['product_id'=>(string)$plain,'counted_quantity'=>'1']]);
        [$code,$html]=authTestRequest($s,'/modules/inventario/ajustes.php?id='.$draft,$readCookie);adjustAssert($code===200&&!str_contains($html,'Aplicar ajuste')&&!str_contains($html,'>Guardar<'),'Read-only adjustment view permits changes.');
        adjustAssert(authTestRequest($s,'/modules/inventario/ajustes.php?new=1',$readCookie)[0]===403,'Read-only user can open a new adjustment.');
        adjustAssert(authTestRequest($s,'/modules/inventario/ajustes.php?id='.$draft,$readCookie,['csrf'=>authTestToken($html),'action'=>'apply_adjustment','version'=>(string)$version($draft)])[0]===403,'Read-only user applied an adjustment.');
        adjustAssert(loadInventoryAdjustment($db,$draft)['status']==='draft','A rejected request changed the adjustment.');
    }finally{unlink($readCookie);}

    $db->exec("INSERT INTO business_company(name) VALUES('Foreign adjustment company QA')");$foreign=(int)$db->lastInsertId();$db->exec('SET @nexo_company_id='.$foreign);
    try{
        $foreignLoss=inventoryLossLocation($db);$q=$db->prepare('SELECT company_id FROM inventory_locations WHERE id=?');$q->execute([$foreignLoss]);
        adjustAssert($foreignLoss!==$loss&&(int)$q->fetchColumn()===$foreign,'A new company did not get its own loss location.');
        $db->exec("INSERT INTO inventory_warehouses(name) VALUES('Foreign adjust warehouse')");$fw=(int)$db->lastInsertId();
        $db->prepare("INSERT INTO inventory_locations(name,warehouse_id,location_type) VALUES('Foreign adjust A',?,'internal')")->execute([$fw]);$fl=(int)$db->lastInsertId();
        $db->prepare("INSERT INTO inventory_adjustments(location_id,adjustment_date,notes) VALUES(?,?,'')")->execute([$fl,trackingToday()]);$foreignAdjustment=(int)$db->lastInsertId();
    }finally{$db->exec('SET @nexo_company_id=1');}
    adjustAssert(authTestRequest($s,'/modules/inventario/ajustes.php?id='.$foreignAdjustment,$cookie)[0]===404,'A foreign-company adjustment leaked over HTTP.');
    $failed=false;try{$db->prepare("INSERT INTO inventory_adjustments(location_id,adjustment_date,notes) VALUES(?,?,'')")->execute([$fl,trackingToday()]);}catch(PDOException){$failed=true;}
    adjustAssert($failed,'An adjustment referenced a location of another company.');
    echo "PASS: list, form, save, load stock and apply over HTTP; reports and lot links; read-only permissions; CSRF; company isolation.\n";
    $uiDraft=$save([['product_id'=>(string)$lotProduct,'lot_name'=>'LOT-2','counted_quantity'=>'1']]);
    $plainStock=$stock($plain,$locations['A']);$plainDiff=bcsub('1',$plainStock,2);
    $env=getenv();$env['NEXO_TEST_BASE_URL']=$s['url'];$env['NEXO_TEST_LOGIN']=$login;$env['NEXO_TEST_PASSWORD']=$password;
    $env+=['NEXO_ADJUST_DRAFT'=>(string)$uiDraft,'NEXO_ADJUST_DONE'=>(string)$adjustment,'NEXO_ADJUST_PLAIN'=>(string)$plain,'NEXO_ADJUST_LOT'=>(string)$lotProduct,
        'NEXO_ADJUST_PLAIN_STOCK'=>$plainStock,'NEXO_ADJUST_PLAIN_DIFF'=>(bccomp($plainDiff,'0',2)>0?'+':'').$plainDiff,'NEXO_ADJUST_LOT_STOCK'=>$lotStock($lotProduct,'LOT-1',$locations['A'])];
    $process=proc_open(['node',__DIR__.'/inventory-adjustments-ui.js'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes,dirname(__DIR__),$env,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);
    adjustAssert(proc_close($process)===0,'Adjustment browser tests failed.');
    adjustAssert(loadInventoryAdjustment($db,$uiDraft)['status']==='done'&&$stock($plain,$locations['A'])==='1.00'&&$lotStock($lotProduct,'LOT-2',$locations['A'])==='1.00','The browser save and apply did not reach the database.');
}finally{if($cookie&&is_file($cookie))unlink($cookie);stopAuthTestServer($s);}
