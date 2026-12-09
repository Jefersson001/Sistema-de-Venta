<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/production-repository.php';
require_once dirname(__DIR__).'/php/permissions.php';
require_once dirname(__DIR__).'/php/company-connection.php';
require_once dirname(__DIR__).'/php/inventory-operations-repository.php';
require_once dirname(__DIR__).'/php/operation-status-repository.php';
require_once dirname(__DIR__).'/php/inventory-stock-repository.php';
function productionCheck(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function productionReject(callable $work,string $contains=''):void{
    try{$work();}catch(InvalidArgumentException $e){if($contains!==''&&!str_contains($e->getMessage(),$contains))throw new RuntimeException('Rechazo inesperado: '.$e->getMessage());return;}
    throw new RuntimeException('Se esperaba un rechazo'.($contains!==''?' con «'.$contains.'»':'').'.');
}
echo "RUN production migration\n";
$s=startAuthTestServer();$cookie=null;
try{
    $raw=$s['db'];$password=bin2hex(random_bytes(12));$login='produccion.'.bin2hex(random_bytes(5));$token=prepareFirstAdministrator($raw);
    $actor=createFirstAdministrator($raw,['name'=>'Jefe de planta','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$token));
    // Repeating the migration keeps one virtual location per company and one set of permissions.
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261208185949_produccion.php';$migration($raw);$migration($raw);
    $type=(string)$raw->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_operations' AND COLUMN_NAME='operation_type'")->fetchColumn();
    productionCheck(str_contains($type,"'production'")&&str_contains($type,"'adjustment'"),'El tipo de operación production no quedó disponible: '.$type);
    productionCheck((int)$raw->query("SELECT COUNT(*) FROM inventory_locations WHERE system_key='production' GROUP BY company_id ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn()===1,'La ubicación Producción falta o se duplicó.');
    productionCheck((int)$raw->query("SELECT COUNT(*) FROM business_company")->fetchColumn()===(int)$raw->query("SELECT COUNT(*) FROM inventory_locations WHERE system_key='production'")->fetchColumn(),'Alguna empresa quedó sin ubicación Producción.');
    foreach(['production_boms','production_bom_lines','production_orders','production_order_lines'] as $table)
        productionCheck((bool)$raw->query("SELECT 1 FROM company_schema_tables WHERE table_name='$table'")->fetchColumn(),$table.' no quedó registrada como tabla de empresa.');
    productionCheck((int)$raw->query("SELECT COUNT(*) FROM access_permissions WHERE code LIKE 'produccion.%'")->fetchColumn()===11,'El catálogo de permisos de Producción no tiene 11 acciones.');
    $adminGrants=(int)$raw->query("SELECT COUNT(*) FROM access_group_permissions p JOIN access_groups g ON g.id=p.group_id WHERE g.system_key='administrator' AND p.permission_code LIKE 'produccion.%'")->fetchColumn();
    productionCheck($adminGrants===11,'El grupo Administrador no recibió los permisos de Producción ('.$adminGrants.').');
    foreach($raw->query("SELECT modules_json FROM platform_licenses WHERE license_type='internal'")->fetchAll(PDO::FETCH_COLUMN) as $modules){
        $list=json_decode($modules,true);productionCheck(in_array('produccion',$list,true)&&count($list)===count(array_unique($list)),'La licencia interna no habilita Producción una sola vez.');
    }
    // Every license with Inventario receives Producción once; licenses without Inventario are untouched.
    $raw->exec("INSERT INTO platform_organizations(name) VALUES('Licencias QA con inventario'),('Licencias QA sin inventario')");$withInventory=(int)$raw->lastInsertId();$withoutInventory=$withInventory+1;
    $license=$raw->prepare("INSERT INTO platform_licenses(organization_id,license_type,state,modules_json,company_limit,user_limit) VALUES(?,'commercial','active',?,1,1)");
    $license->execute([$withInventory,'["dashboard","inventario","ajustes"]']);$license->execute([$withoutInventory,'["dashboard","contactos","ajustes"]']);
    $licenseMigration=require dirname(__DIR__).'/php/migrations/versioned/20261209125546_produccion_licencias_con_inventario.php';$licenseMigration($raw);$licenseMigration($raw);
    $modulesOf=static fn(int $org):array=>json_decode((string)$raw->query('SELECT modules_json FROM platform_licenses WHERE organization_id='.$org)->fetchColumn(),true);
    productionCheck($modulesOf($withInventory)===['dashboard','inventario','ajustes','produccion']&&$modulesOf($withoutInventory)===['dashboard','contactos','ajustes'],'La migración de licencias no agrega Producción solo donde hay Inventario.');

    $c=require dirname(__DIR__).'/php/config/database.php';
    $db=new CompanyConnection('mysql:host='.$c['host'].';port='.$c['port'].';dbname='.$s['database'].';charset=utf8mb4',$c['username'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false],[1],1,$actor,$raw->query('SELECT table_name FROM company_schema_tables')->fetchAll(PDO::FETCH_COLUMN));
    $prefix='Planta '.bin2hex(random_bytes(4));
    $db->prepare('INSERT INTO inventory_warehouses(name) VALUES(?)')->execute([$prefix]);$warehouse=(int)$db->lastInsertId();
    $location=static function(string $name)use($db,$warehouse):int{$db->prepare("INSERT INTO inventory_locations(name,warehouse_id,location_type) VALUES(?,?,'internal')")->execute([$name,$warehouse]);return (int)$db->lastInsertId();};
    $stockRoom=$location($prefix.' insumos');$finishedRoom=$location($prefix.' terminados');
    $product=static function(string $name,string $cost,array $extra=[])use($db,$prefix):int{
        $row=$extra+['name'=>$prefix.' '.$name,'sale_enabled'=>1,'sale_price'=>'10.00','currency_code'=>'USD','product_type'=>'goods','consumable'=>0,'cost_price'=>$cost,'tracking_mode'=>'none'];
        $db->prepare('INSERT INTO inventory_products('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));return (int)$db->lastInsertId();
    };
    $flour=$product('harina','2.00');$egg=$product('huevo','0.50',['tracking_mode'=>'lot']);$bag=$product('bolsa','0.10',['consumable'=>1]);
    $cake=$product('torta','0.00',['tracking_mode'=>'lot']);$bread=$product('pan','0.00');$service=$product('mano de obra','5.00',['product_type'=>'service']);
    $stock=static function(int $product,int $location,string $quantity)use($db):void{$db->prepare('INSERT INTO inventory_stock(product_id,location_id,quantity) VALUES(?,?,?) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity)')->execute([$product,$location,$quantity]);};
    $quantity=static function(int $product,int $location)use($db):string{$q=$db->prepare('SELECT quantity FROM inventory_stock WHERE product_id=? AND location_id=?');$q->execute([$product,$location]);return bcadd((string)($q->fetchColumn()?:'0'),'0',2);};
    $stock($flour,$stockRoom,'1.00');$stock($egg,$stockRoom,'8.00');
    $lot=static function(string $name,string $expiration,string $quantity)use($db,$egg,$stockRoom):int{
        $db->prepare("INSERT INTO inventory_lots(product_id,name,tracking_mode,expiration_date) VALUES(?,?,'lot',?)")->execute([$egg,$name,$expiration]);$id=(int)$db->lastInsertId();
        $db->prepare('INSERT INTO inventory_lot_stock(lot_id,product_id,location_id,quantity) VALUES(?,?,?,?)')->execute([$id,$egg,$stockRoom,$quantity]);return $id;
    };
    $lateLot=$lot($prefix.'-L1','2099-12-31','4.00');$earlyLot=$lot($prefix.'-L2','2098-01-31','4.00');
    $lotQuantity=static function(int $lot,int $location)use($db):string{$q=$db->prepare('SELECT quantity FROM inventory_lot_stock WHERE lot_id=? AND location_id=?');$q->execute([$lot,$location]);return bcadd((string)($q->fetchColumn()?:'0'),'0',2);};

    echo "RUN bills of materials\n";
    $products=productionProducts($db);
    productionCheck(!in_array($service,array_map('intval',array_column($products,'id')),true),'Los servicios aparecen como productos fabricables.');
    [$data,$errors]=validateProductionBom(['product_id'=>(string)$bag,'quantity'=>'0'],$products);
    productionCheck(count($errors)===2,'La lista acepta un producto consumible o una cantidad cero.');
    [,$errors]=validateProductionLines([['product_id'=>(string)$flour,'quantity'=>'1'],['product_id'=>(string)$flour,'quantity'=>'2'],['product_id'=>'','quantity'=>'']],$products,'lista');
    productionCheck(count($errors)===1,'No se rechazó el componente repetido.');
    $bomData=['product_id'=>$cake,'quantity'=>'2.00','reference'=>'Receta base','notes'=>''];
    productionReject(fn()=>saveProductionBom($db,$bomData,null,null,[]),'al menos un componente');
    productionReject(fn()=>saveProductionBom($db,$bomData,null,null,[['product_id'=>$cake,'quantity'=>'1.00']]),'sí mismo');
    productionReject(fn()=>saveProductionBom($db,$bomData,null,null,[['product_id'=>$service,'quantity'=>'1.00']]),'servicio');
    $bom=saveProductionBom($db,$bomData,null,null,[['product_id'=>$flour,'quantity'=>'1.00'],['product_id'=>$egg,'quantity'=>'3.00'],['product_id'=>$bag,'quantity'=>'2.00']]);
    $record=loadProductionBom($db,$bom);
    // Deleting a component of a list is stopped by the relation; the generic delete shows its friendly 1451 message.
    $blocked=0;try{$db->exec('DELETE FROM inventory_products WHERE id='.$egg);}catch(PDOException $e){$blocked=(int)($e->errorInfo[1]??0);}
    productionCheck($blocked===1451,'Se pudo eliminar un producto usado en una lista de materiales.');
    productionCheck(count($record['lines'])===3&&$record['estimated_cost']==='3.70'&&$record['estimated_unit_cost']==='1.85','Costo estimado de la lista incorrecto: '.$record['estimated_cost'].' / '.$record['estimated_unit_cost']);
    productionReject(fn()=>saveProductionBom($db,$bomData,$bom,99,[['product_id'=>$flour,'quantity'=>'1.00']]),'otra ventana');
    productionCheck(toggleProductionBom($db,$bom,1)===false&&!in_array($bom,array_map('intval',array_column(productionActiveBoms($db),'id')),true),'Archivar no oculta la lista.');
    productionCheck(toggleProductionBom($db,$bom,2)===true,'Restaurar la lista falló.');
    $scaled=productionScaleBom($db,$bom,'4.00');
    productionCheck(array_column($scaled,'quantity')===['2.00','6.00','4.00'],'Escalado incorrecto: '.json_encode($scaled));
    productionCheck(array_column(productionScaleBom($db,$bom,'1.00'),'quantity')===['0.50','1.50','1.00'],'Escalado a la mitad incorrecto.');

    echo "RUN production orders\n";
    $order=['bom_id'=>$bom,'product_id'=>$cake,'quantity'=>'4.00','scheduled_date'=>commerceToday(),'component_location_id'=>$stockRoom,'finished_location_id'=>$finishedRoom,'lot_name'=>$prefix.'-T1','expiration_date'=>null,'notes'=>''];
    $locations=inventoryAdjustmentLocations(loadStorageRelations($db));
    [$validated,$errors]=validateProductionOrder(['bom_id'=>(string)$bom,'product_id'=>(string)$bread,'quantity'=>'4','scheduled_date'=>commerceToday(),'component_location_id'=>(string)$stockRoom,'finished_location_id'=>(string)$finishedRoom],$products,$locations,productionActiveBoms($db));
    productionCheck(in_array('La lista de materiales corresponde a otro producto.',$errors,true),'Se aceptó una lista de otro producto.');
    [$validated,$errors]=validateProductionOrder(['product_id'=>(string)$bread,'quantity'=>'1','scheduled_date'=>commerceToday(),'component_location_id'=>(string)$stockRoom,'finished_location_id'=>(string)$finishedRoom,'lot_name'=>'X'],$products,$locations,[]);
    productionCheck(count($errors)===1&&str_contains($errors[0],'no usa lotes'),'Se aceptó un lote para un producto sin seguimiento.');
    $id=saveProductionOrder($db,$order,null,null,[]);
    $loaded=loadProductionOrder($db,$id);
    productionCheck(preg_match('#^PRD/\d{5}$#',$loaded['name'])===1&&array_column($loaded['lines'],'quantity')===['2.00','6.00','4.00'],'La orden no tomó los componentes escalados de la lista.');
    productionCheck($loaded['missing']===1&&$loaded['lines'][0]['available']==='1.00'&&$loaded['lines'][2]['available']===null,'La disponibilidad por componente es incorrecta.');
    productionCheck($loaded['estimated_cost']==='7.40','Costo estimado de la orden incorrecto: '.$loaded['estimated_cost']);
    // Edited lines are kept when the list and quantity do not change.
    $id=saveProductionOrder($db,$order,$id,1,[['product_id'=>$flour,'quantity'=>'2.00'],['product_id'=>$egg,'quantity'=>'6.00'],['product_id'=>$bag,'quantity'=>'4.00']]);
    productionReject(fn()=>finishProductionOrder($db,$id,2),'Confirma la orden');
    confirmProductionOrder($db,$id,2);
    productionReject(fn()=>saveProductionOrder($db,$order,$id,3,[]),'ya está confirmada');
    // Back to draft to correct it, then confirm again; nothing moves meanwhile.
    resetProductionOrder($db,$id,3);
    productionCheck(loadProductionOrder($db,$id)['status']==='draft'&&loadProductionOrder($db,$id)['confirmed_at']===null,'La orden no volvió a borrador.');
    productionReject(fn()=>resetProductionOrder($db,$id,4),'ya está en borrador');
    confirmProductionOrder($db,$id,4);
    $before=[$quantity($flour,$stockRoom),$quantity($egg,$stockRoom),$lotQuantity($earlyLot,$stockRoom)];
    productionReject(fn()=>finishProductionOrder($db,$id,5),'harina»: se necesitan 2.00 y hay 1.00');
    productionCheck([$quantity($flour,$stockRoom),$quantity($egg,$stockRoom),$lotQuantity($earlyLot,$stockRoom)]===$before,'Un rechazo por falta de componentes modificó existencias.');
    productionCheck((int)$db->query("SELECT COUNT(*) FROM inventory_operations WHERE status='done' AND production_order_id=".$id)->fetchColumn()===0,'Un rechazo dejó operaciones de producción terminadas.');
    // The confirmed order reserved what was available: all the eggs (FEFO lot first) and the only kilo of flour.
    $pending=loadProductionOrder($db,$id);
    productionCheck(array_column($pending['lines'],'reserved')===['1.00','6.00',null]&&inventoryReserved($db,$egg,$stockRoom)==='6.00','La orden confirmada no reservó lo disponible: '.json_encode(array_column($pending['lines'],'reserved')));
    productionCheck((string)$db->query("SELECT SUM(a.quantity) FROM inventory_lot_lines a JOIN inventory_operation_lines l ON l.id=a.line_id WHERE l.operation_id=".(int)$pending['consume_operation_id']." AND a.lot_id=$earlyLot")->fetchColumn()==='4.00','La reserva no toma primero el lote que vence antes.');
    $stock($flour,$stockRoom,'10.00');
    $result=finishProductionOrder($db,$id,5);
    productionCheck($result===['total_cost'=>'7.40','unit_cost'=>'1.85','produced'=>'4.00','backorder_id'=>null],'Costo real incorrecto: '.json_encode($result));
    productionCheck($quantity($flour,$stockRoom)==='8.00'&&$quantity($egg,$stockRoom)==='2.00'&&$quantity($cake,$finishedRoom)==='4.00','Existencias después de producir incorrectas.');
    productionCheck($lotQuantity($earlyLot,$stockRoom)==='0.00'&&$lotQuantity($lateLot,$stockRoom)==='2.00','No se consumieron primero los lotes que vencen antes.');
    $virtual=productionLocation($db);
    productionCheck($quantity($flour,$virtual)==='2.00'&&$quantity($cake,$virtual)==='-4.00','La ubicación Producción no refleja el consumo y la salida.');
    $done=loadProductionOrder($db,$id);
    productionCheck($done['status']==='done'&&$done['unit_cost']==='1.85'&&$done['produced_lot']===$prefix.'-T1'&&count($done['operations'])===2,'La orden terminada no conserva su resultado.');
    $q=$db->prepare('SELECT quantity FROM inventory_lot_stock WHERE lot_id=? AND location_id=?');$q->execute([$done['lot_id'],$finishedRoom]);
    productionCheck(bcadd((string)$q->fetchColumn(),'0',2)==='4.00','El lote producido no quedó en la ubicación de terminados.');
    productionCheck((string)$db->query('SELECT cost_price FROM inventory_products WHERE id='.$cake)->fetchColumn()==='1.85','El producto terminado no tomó el costo real.');
    $ops=$db->query("SELECT name,operation_type,status,source_location_id,destination_location_id FROM inventory_operations WHERE production_order_id=$id ORDER BY id")->fetchAll();
    productionCheck($ops[0]['name']===$done['name'].'-C'&&(int)$ops[0]['source_location_id']===$stockRoom&&(int)$ops[0]['destination_location_id']===$virtual
        &&$ops[1]['name']===$done['name'].'-P'&&(int)$ops[1]['destination_location_id']===$finishedRoom&&$ops[0]['operation_type']==='production'&&$ops[1]['status']==='done','Operaciones de producción incorrectas: '.json_encode($ops));
    productionCheck((int)$db->query("SELECT COUNT(*) FROM inventory_operation_lines l JOIN inventory_operations o ON o.id=l.operation_id WHERE o.production_order_id=$id AND l.product_id=$bag")->fetchColumn()===0,'El consumible generó movimiento de existencias.');
    productionCheck((int)$db->query("SELECT COUNT(*) FROM inventory_lot_moves m JOIN inventory_operations o ON o.id=m.operation_id WHERE o.production_order_id=$id")->fetchColumn()===6,'Faltan movimientos de lote del consumo o del producto.');
    productionReject(fn()=>finishProductionOrder($db,$id,6),'ya fue terminada');
    productionReject(fn()=>cancelProductionOrder($db,$id,6),'ya fue terminada');

    // A manual order without list, a cancelled draft and a serial product.
    $manual=saveProductionOrder($db,['bom_id'=>null,'lot_name'=>null]+['product_id'=>$bread]+$order,null,null,[['product_id'=>$flour,'quantity'=>'1.00']]);
    productionCheck(loadProductionOrder($db,$manual)['lines'][0]['quantity']==='1.00','La orden manual no guardó sus componentes.');
    cancelProductionOrder($db,$manual,1);productionCheck(loadProductionOrder($db,$manual)['status']==='cancel','La orden no se canceló.');
    productionReject(fn()=>saveProductionOrder($db,['bom_id'=>null,'product_id'=>$bread]+$order,null,null,[]),'agrega los componentes');
    productionReject(fn()=>saveProductionOrder($db,['bom_id'=>null,'product_id'=>$bag]+$order,null,null,[['product_id'=>$flour,'quantity'=>'1.00']]),'consumible');
    $reserved=saveProductionOrder($db,['bom_id'=>null,'lot_name'=>null,'product_id'=>$bread]+$order,null,null,[['product_id'=>$flour,'quantity'=>'8.00']]);
    confirmProductionOrder($db,$reserved,1);
    $db->prepare("INSERT INTO inventory_operations(name,operation_type,scheduled_date,source_location_id,destination_location_id,source_warehouse_id,status) VALUES(?,'internal',?,?,?,?,'ready')")->execute([$prefix.'-R',commerceToday(),$stockRoom,$finishedRoom,$warehouse]);
    $operation=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO inventory_reservations(operation_id,product_id,location_id,quantity) VALUES(?,?,?,?)')->execute([$operation,$flour,$stockRoom,'1.00']);
    productionReject(fn()=>finishProductionOrder($db,$reserved,2),'hay 7.00 disponibles');
    // Cancelling releases its reservation and removes the pending consumption.
    $consume=(int)loadProductionOrder($db,$reserved)['consume_operation_id'];
    cancelProductionOrder($db,$reserved,2);
    productionCheck(inventoryReserved($db,$flour,$stockRoom)==='1.00'&&!$db->query('SELECT id FROM inventory_operations WHERE id='.$consume)->fetchColumn(),'Cancelar no liberó la reserva de la orden.');

    echo "RUN byproducts, waste, reservations and partial production\n";
    $milk=$product('leche','1.00');$cheese=$product('queso','0.00');$whey=$product('suero','0.00');$products=productionProducts($db);
    [,$errors]=validateProductionByproducts([['product_id'=>(string)$whey,'quantity'=>'1','cost_share'=>'60'],['product_id'=>(string)$flour,'quantity'=>'1','cost_share'=>'40']],$products);
    productionCheck(count($errors)===1&&str_contains($errors[0],'menor que 100'),'Se aceptó que los subproductos se lleven todo el costo.');
    [,$errors]=validateProductionByproducts([['product_id'=>(string)$bag,'quantity'=>'1','cost_share'=>'']],$products);
    productionCheck(count($errors)===1&&str_contains($errors[0],'consumible'),'Se aceptó un subproducto consumible.');
    [$byproducts]=validateProductionByproducts([['product_id'=>(string)$whey,'quantity'=>'5','cost_share'=>'20']],$products);
    $cheeseBom=saveProductionBom($db,['bom_type'=>'normal','product_id'=>$cheese,'quantity'=>'1.00','reference'=>'Queso fresco','notes'=>''],null,null,[['product_id'=>$milk,'quantity'=>'10.00']],$byproducts);
    $record=loadProductionBom($db,$cheeseBom);
    productionCheck(count($record['byproducts'])===1&&$record['estimated_cost']==='10.00'&&$record['estimated_unit_cost']==='8.00','El costo de la lista no descuenta la parte de los subproductos: '.$record['estimated_unit_cost']);
    $stock($milk,$stockRoom,'30.00');
    $cheeseOrder=saveProductionOrder($db,['bom_id'=>$cheeseBom,'product_id'=>$cheese,'lot_name'=>null]+$order,null,null,[]);
    $loaded=loadProductionOrder($db,$cheeseOrder);
    productionCheck(array_column($loaded['lines'],'quantity')===['40.00']&&array_column($loaded['byproducts'],'quantity')===['20.00'],'La orden no escaló componentes y subproductos.');
    $short=confirmProductionOrder($db,$cheeseOrder,1);
    productionCheck(count($short)===1&&inventoryReserved($db,$milk,$stockRoom)==='30.00'&&loadProductionOrder($db,$cheeseOrder)['missing']===1,'Confirmar no reservó lo disponible ni avisó lo que falta.');
    $stock($milk,$stockRoom,'50.00');
    productionCheck(reserveProductionOrder($db,$cheeseOrder,2)===[]&&inventoryReserved($db,$milk,$stockRoom)==='40.00','Comprobar disponibilidad no completó la reserva.');
    productionReject(fn()=>reserveProductionOrder($db,$cheeseOrder,2),'otra ventana');
    productionReject(fn()=>finishProductionOrder($db,$cheeseOrder,3,['produced_quantity'=>'0']),'cantidad producida');
    // Three of four cheeses, with two extra liters of milk wasted; the rest goes to a new order.
    $result=finishProductionOrder($db,$cheeseOrder,3,['produced_quantity'=>'3','consumed'=>[(string)$loaded['lines'][0]['id']=>'32'],'create_backorder'=>'1']);
    productionCheck($result['total_cost']==='32.00'&&$result['unit_cost']==='8.53'&&$result['produced']==='3.00'&&$result['backorder_id'],'Resultado de la producción parcial incorrecto: '.json_encode($result));
    productionCheck($quantity($milk,$stockRoom)==='18.00'&&$quantity($cheese,$finishedRoom)==='3.00'&&$quantity($whey,$finishedRoom)==='15.00','Existencias de la producción parcial incorrectas.');
    productionCheck((string)$db->query('SELECT cost_price FROM inventory_products WHERE id='.$whey)->fetchColumn()==='0.43','El subproducto no tomó su parte del costo.');
    $cheeseDone=loadProductionOrder($db,$cheeseOrder);
    productionCheck($cheeseDone['lines'][0]['expected']==='30.00'&&$cheeseDone['lines'][0]['difference']==='2.00'&&$cheeseDone['byproducts'][0]['produced_quantity']==='15.00'&&count($cheeseDone['backorders'])===1,'La orden terminada no muestra merma, subproductos o el resto pendiente.');
    $rest=loadProductionOrder($db,(int)$result['backorder_id']);
    productionCheck($rest['status']==='confirmed'&&$rest['quantity']==='1.00'&&(int)$rest['backorder_of_id']===$cheeseOrder&&array_column($rest['lines'],'reserved')===['10.00']&&array_column($rest['byproducts'],'quantity')===['5.00'],'La orden por el resto no quedó confirmada y reservada.');
    resetProductionOrder($db,(int)$rest['id'],(int)$rest['version']);
    productionCheck(inventoryReserved($db,$milk,$stockRoom)==='0.00'&&!$db->query('SELECT id FROM inventory_operations WHERE id='.(int)$rest['consume_operation_id'])->fetchColumn(),'Volver a borrador no liberó la reserva.');

    echo "RUN kits\n";
    $rice=$product('arroz','3.00',['tracking_mode'=>'lot']);$oil=$product('aceite','10.00');$dish=$product('plato','0.00',['consumable'=>1]);
    $kitData=['bom_type'=>'kit','product_id'=>$dish,'quantity'=>'1.00','reference'=>'Plato del día','notes'=>''];
    productionReject(fn()=>saveProductionBom($db,['product_id'=>$bread]+$kitData,null,null,[['product_id'=>$flour,'quantity'=>'1.00']]),'almacenable');
    productionReject(fn()=>saveProductionBom($db,['bom_type'=>'normal']+$kitData,null,null,[['product_id'=>$rice,'quantity'=>'1.00']]),'consumible');
    $kit=saveProductionBom($db,$kitData,null,null,[['product_id'=>$rice,'quantity'=>'0.20'],['product_id'=>$oil,'quantity'=>'0.05'],['product_id'=>$bag,'quantity'=>'1.00']]);
    productionCheck((string)$db->query('SELECT cost_price FROM inventory_products WHERE id='.$dish)->fetchColumn()==='1.20','El kit no tomó el costo de sus ingredientes.');
    productionCheck(!in_array($kit,array_map('intval',array_column(productionActiveBoms($db),'id')),true),'Un kit aparece en las órdenes de producción.');
    productionReject(fn()=>saveProductionBom($db,$kitData,null,null,[['product_id'=>$oil,'quantity'=>'1.00']]),'ya tiene un kit activo');
    productionReject(fn()=>saveProductionBom($db,['product_id'=>$bag]+$kitData,null,null,[['product_id'=>$dish,'quantity'=>'1.00']]),'también es un kit');
    $kitRoom=$location($prefix.' cocina');
    $db->prepare("INSERT INTO inventory_locations(name,location_type) VALUES(?,'customer')")->execute([$prefix.' clientes']);$customerLocation=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO contacts(name,type_id,partner_location_id) VALUES(?,?,?)')->execute([$prefix.' cliente',$raw->query("SELECT id FROM contact_types WHERE system_key='client'")->fetchColumn(),$customerLocation]);$customer=(int)$db->lastInsertId();
    $stock($rice,$kitRoom,'1.50');$stock($oil,$kitRoom,'1.00');
    $riceLot=static function(string $name,string $expiration,string $quantity)use($db,$rice,$kitRoom):int{
        $db->prepare("INSERT INTO inventory_lots(product_id,name,tracking_mode,expiration_date) VALUES(?,?,'lot',?)")->execute([$rice,$name,$expiration]);$id=(int)$db->lastInsertId();
        $db->prepare('INSERT INTO inventory_lot_stock(lot_id,product_id,location_id,quantity) VALUES(?,?,?,?)')->execute([$id,$rice,$kitRoom,$quantity]);return $id;
    };
    $expiredRice=$riceLot($prefix.'-A1','2020-01-31','1.00');$freshRice=$riceLot($prefix.'-A2','2099-01-31','0.50');
    $sell=static function(string $qty)use($db,$customer,$kitRoom,$customerLocation,$warehouse,$dish):int{
        $out=saveInventoryOperation($db,['operation_type'=>'delivery','scheduled_date'=>trackingToday(),'contact_id'=>$customer,'notes'=>'','source_location_id'=>$kitRoom,'destination_location_id'=>$customerLocation,'source_warehouse_id'=>$warehouse,'destination_warehouse_id'=>null],null,null,[['product_id'=>$dish,'demand'=>$qty,'quantity'=>$qty,'tracking'=>[]]]);
        transitionInventoryOperation($db,$out,1,'confirm_operation');transitionInventoryOperation($db,$out,2,'check_ready');validateInventoryStockOperation($db,$out,3);return $out;
    };
    $sale=$sell('2');
    productionCheck($lotQuantity($freshRice,$kitRoom)==='0.10'&&$lotQuantity($expiredRice,$kitRoom)==='1.00'&&$quantity($rice,$kitRoom)==='1.10'&&$quantity($oil,$kitRoom)==='0.90','La venta del kit no descontó sus ingredientes (sin lotes vencidos).');
    $kitOps=$db->query("SELECT o.name,o.status,o.operation_type,d.name AS delivery FROM inventory_operations o JOIN inventory_operations d ON d.id=o.kit_origin_id WHERE o.kit_origin_id=$sale")->fetchAll();
    productionCheck(count($kitOps)===1&&$kitOps[0]['name']===$kitOps[0]['delivery'].'-K'&&$kitOps[0]['status']==='done'&&$kitOps[0]['operation_type']==='production','La operación de ingredientes del kit es incorrecta: '.json_encode($kitOps));
    productionCheck(productionOpenShortages($db)===0,'Una venta con ingredientes suficientes registró faltantes.');
    // Another operation holds 0.80 of oil; only fresh rice is served. The sale continues and records what was missing.
    $db->prepare("INSERT INTO inventory_operations(name,operation_type,scheduled_date,source_location_id,destination_location_id,source_warehouse_id,status) VALUES(?,'internal',?,?,?,?,'ready')")->execute([$prefix.'-RK',commerceToday(),$kitRoom,$stockRoom,$warehouse]);
    $db->prepare('INSERT INTO inventory_reservations(operation_id,product_id,location_id,quantity) VALUES(?,?,?,?)')->execute([(int)$db->lastInsertId(),$oil,$kitRoom,'0.80']);
    $sale=$sell('3');
    productionCheck((string)$db->query('SELECT status FROM inventory_operations WHERE id='.$sale)->fetchColumn()==='done','La venta del kit se bloqueó por falta de ingredientes.');
    productionCheck($lotQuantity($freshRice,$kitRoom)==='0.00'&&$lotQuantity($expiredRice,$kitRoom)==='1.00'&&$quantity($oil,$kitRoom)==='0.80','El kit tomó ingredientes vencidos o reservados: '.json_encode([$lotQuantity($freshRice,$kitRoom),$lotQuantity($expiredRice,$kitRoom),$quantity($oil,$kitRoom),$quantity($rice,$kitRoom)]));
    $shortages=productionShortages($db,false,50,0);
    $missing=[];foreach($shortages as $row)$missing[(int)$row['product_id']]=$row['quantity'];ksort($missing);
    productionCheck(productionOpenShortages($db)===2&&$missing===[$rice=>'0.50',$oil=>'0.05']&&(int)$shortages[0]['operation_id']===$sale&&(int)$shortages[0]['kit_product_id']===$dish,'Faltantes del kit incorrectos: '.json_encode($missing));
    productionCheck(resolveProductionShortages($db,[(int)$shortages[0]['id']],$actor)===1&&resolveProductionShortages($db,[(int)$shortages[0]['id']],$actor)===0&&productionOpenShortages($db)===1,'Marcar faltantes como revisados falló.');
    productionReject(fn()=>resolveProductionShortages($db,[],$actor),'al menos un faltante');
    // An archived kit stops consuming ingredients.
    toggleProductionBom($db,$kit,1);$sell('1');
    productionCheck($quantity($oil,$kitRoom)==='0.80'&&productionOpenShortages($db)===1,'Un kit archivado siguió descontando ingredientes.');
    toggleProductionBom($db,$kit,2);

    echo "RUN permissions and routes\n";
    productionCheck(permissionRoute(authBasePath().'/modules/produccion/index.php',[])==='produccion.orders'&&permissionRoute(authBasePath().'/modules/produccion/listas.php',[])==='produccion.boms'&&permissionRoute(authBasePath().'/modules/produccion/faltantes.php',[])==='produccion.orders','Rutas de Producción sin permiso asociado.');
    productionCheck(permissionAction('produccion.orders','finish_production',1)==='validate'&&permissionAction('produccion.orders','confirm_production',1)==='confirm'&&permissionAction('produccion.orders','reset_production',1)==='edit'&&permissionAction('produccion.orders','reserve_production',1)==='reserve'&&permissionAction('produccion.orders','resolve_shortage',null)==='edit'&&permissionAction('produccion.orders','load_bom_lines',null)==='create'&&permissionAction('produccion.boms','toggle_active',1)==='archive','Acciones de Producción mal asociadas.');
    productionCheck(permissionOperationResource('production')==='produccion.orders'&&accessActionLabel('produccion.orders','validate')==='Terminar producción','La operación de producción no usa el permiso del módulo.');

    echo "RUN HTTP views\n";
    $cookie=tempnam(sys_get_temp_dir(),'nexo-production-cookie-');$r=authTestRequest($s,'/login.php',$cookie);$r=authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($r[1]),'login'=>$login,'password'=>$password]);productionCheck($r[0]===303,'Login falló.');
    [$status,$home]=authTestRequest($s,'/index.php',$cookie);
    productionCheck($status===200&&str_contains($home,'konta-icon-produccion')&&str_contains($home,'/modules/produccion/'),'El inicio no muestra el módulo Producción.');
    productionCheck(str_contains($home,'1 faltante de kits'),'El inicio no avisa los faltantes de kits pendientes.');
    [$status,$list]=authTestRequest($s,'/modules/produccion/listas.php',$cookie);
    productionCheck($status===200&&str_contains($list,'Receta base')&&str_contains($list,'index.php?new=1&amp;bom_id='.$bom),'El listado de listas de materiales falló ('.$status.').');
    [$status,$form]=authTestRequest($s,'/modules/produccion/listas.php?new=1',$cookie);
    productionCheck($status===200&&str_contains($form,'data-production-template'),'El formulario de lista de materiales falló ('.$status.').');
    $post=static fn(string $html,array $fields):array=>['csrf'=>authTestToken($html),'company_scope'=>authTestToken($html,'company_scope')]+$fields;
    [$status,,$location]=authTestRequest($s,'/modules/produccion/listas.php?new=1',$cookie,$post($form,['action'=>'save_bom','version'=>'0','product_id'=>(string)$bread,'quantity'=>'10','reference'=>'Pan HTTP','lines'=>[['product_id'=>(string)$flour,'quantity'=>'1,5']]]));
    productionCheck($status===303&&preg_match('/listas\.php\?id=(\d+)$/',(string)$location,$m)===1,'Guardar la lista por HTTP falló ('.$status.').');
    $httpBom=(int)$m[1];
    productionCheck((string)$db->query('SELECT quantity FROM production_bom_lines WHERE bom_id='.$httpBom)->fetchColumn()==='1.50','La cantidad con coma decimal no se guardó.');
    [$status,$new]=authTestRequest($s,'/modules/produccion/index.php?new=1&bom_id='.$httpBom,$cookie);
    productionCheck($status===200&&str_contains($new,'value="10.00"'),'La orden nueva no toma la lista seleccionada ('.$status.').');
    [$status,,$location]=authTestRequest($s,'/modules/produccion/index.php?new=1',$cookie,$post($new,['action'=>'save_production','version'=>'0','bom_id'=>(string)$httpBom,'product_id'=>(string)$bread,'quantity'=>'20','scheduled_date'=>commerceToday(),'component_location_id'=>(string)$stockRoom,'finished_location_id'=>(string)$finishedRoom,'notes'=>'']));
    productionCheck($status===303&&preg_match('/index\.php\?id=(\d+)$/',(string)$location,$m)===1,'Guardar la orden por HTTP falló ('.$status.').');
    $httpOrder=(int)$m[1];
    productionCheck(loadProductionOrder($db,$httpOrder)['lines'][0]['quantity']==='3.00','La orden HTTP no escaló la lista.');
    $db->exec("DELETE FROM inventory_reservations WHERE operation_id=$operation");$stock($flour,$stockRoom,'10.00');
    foreach(['confirm_production'=>1,'finish_production'=>2] as $action=>$version){
        [$status,$view]=authTestRequest($s,'/modules/produccion/index.php?id='.$httpOrder,$cookie);
        productionCheck($status===200,'La orden no abre por HTTP.');
        [$status]=authTestRequest($s,'/modules/produccion/index.php?id='.$httpOrder,$cookie,$post($view,['action'=>$action,'version'=>(string)$version]));
        productionCheck($status===303,$action.' por HTTP falló ('.$status.').');
    }
    [$status,$view]=authTestRequest($s,'/modules/produccion/index.php?id='.$httpOrder,$cookie);
    productionCheck($status===200&&str_contains($view,'Producción terminada')&&str_contains($view,'aria-current="step">Terminada')&&$quantity($bread,$finishedRoom)==='20.00','La orden terminada por HTTP no muestra su resultado.');
    [$status,$orders]=authTestRequest($s,'/modules/produccion/index.php?status=done',$cookie);
    productionCheck($status===200&&str_contains($orders,$done['name'])&&str_contains($orders,'production-status-done'),'El listado de órdenes no muestra las terminadas.');
    [$status,$movements]=authTestRequest($s,'/modules/inventario/informes.php?view=movements&q='.rawurlencode($done['name']),$cookie);
    productionCheck($status===200&&str_contains($movements,'../produccion/index.php?id='.$id),'El historial de movimientos no enlaza la orden de producción.');
    [$status,$lotView]=authTestRequest($s,'/modules/inventario/lotes.php?id='.$earlyLot,$cookie);
    productionCheck($status===200&&str_contains($lotView,'../produccion/index.php?id='.$id),'La trazabilidad del lote no muestra el consumo de producción.');
    [$status,$bad]=authTestRequest($s,'/modules/produccion/index.php?id='.$httpOrder,$cookie,$post($view,['action'=>'finish_production','version'=>'3']));
    productionCheck($status===200&&str_contains($bad,'ya fue terminada'),'Terminar dos veces por HTTP no muestra el rechazo.');

    // Kits, byproducts and shortages over HTTP.
    [$status,$orders]=authTestRequest($s,'/modules/produccion/index.php',$cookie);
    productionCheck($status===200&&str_contains($orders,'Revisar faltantes')&&str_contains($orders,'href="faltantes.php"'),'El listado de órdenes no avisa los faltantes de kits.');
    [$status,$shortagePage]=authTestRequest($s,'/modules/produccion/faltantes.php',$cookie);
    productionCheck($status===200&&str_contains($shortagePage,'Marcar como revisados')&&str_contains($shortagePage,'operaciones.php?type=delivery&amp;id='.$sale)&&str_contains($shortagePage,'aria-current="page">Faltantes de kits'),'La página de faltantes falló ('.$status.').');
    $openIds=array_column(productionShortages($db,false,50,0),'id');
    [$status]=authTestRequest($s,'/modules/produccion/faltantes.php',$cookie,$post($shortagePage,['action'=>'resolve_shortage','ids'=>array_map('strval',$openIds)]));
    productionCheck($status===303&&productionOpenShortages($db)===0,'Marcar faltantes por HTTP falló ('.$status.').');
    [$status,$reviewed]=authTestRequest($s,'/modules/produccion/faltantes.php?resolved=1',$cookie);
    productionCheck($status===200&&str_contains($reviewed,'Jefe de planta')&&!str_contains($reviewed,'Marcar como revisados'),'Los faltantes revisados no muestran quién los revisó.');
    [$status,$kitForm]=authTestRequest($s,'/modules/produccion/listas.php?new=1&type=kit',$cookie);
    productionCheck($status===200&&str_contains($kitForm,'<option value="kit" selected>')&&str_contains($kitForm,'data-production-byproducts-section hidden')&&str_contains($kitForm,'Nuevo kit'),'El formulario de kit falló ('.$status.').');
    [$status,$list]=authTestRequest($s,'/modules/produccion/listas.php',$cookie);
    productionCheck($status===200&&str_contains($list,'Plato del día')&&!str_contains($list,'index.php?new=1&amp;bom_id='.$kit)&&str_contains($list,'listas.php?new=1&amp;type=kit'),'El listado no distingue los kits.');
    [$status,,$location]=authTestRequest($s,'/modules/produccion/listas.php?new=1',$cookie,$post($form,['action'=>'save_bom','version'=>'0','bom_type'=>'normal','product_id'=>(string)$cheese,'quantity'=>'2','reference'=>'Queso HTTP','lines'=>[['product_id'=>(string)$milk,'quantity'=>'20']],'byproducts'=>[['product_id'=>(string)$whey,'quantity'=>'8','cost_share'=>'12,5']]]));
    productionCheck($status===303&&preg_match('/listas\.php\?id=(\d+)$/',(string)$location,$m)===1,'Guardar subproductos por HTTP falló ('.$status.').');
    productionCheck($db->query('SELECT CONCAT(quantity,"/",cost_share) FROM production_bom_byproducts WHERE bom_id='.(int)$m[1])->fetchColumn()==='8.00/12.50','Los subproductos HTTP no se guardaron.');
    [$status,$cheeseView]=authTestRequest($s,'/modules/produccion/index.php?id='.$cheeseOrder,$cookie);
    productionCheck($status===200&&str_contains($cheeseView,'+2.00')&&str_contains($cheeseView,'Previsto')&&str_contains($cheeseView,'index.php?id='.$rest['id'])&&str_contains($cheeseView,'de 4.00 planificadas'),'La orden terminada no muestra merma, subproductos o el resto.');
    $restVersion=(int)$db->query('SELECT version FROM production_orders WHERE id='.(int)$rest['id'])->fetchColumn();
    confirmProductionOrder($db,(int)$rest['id'],$restVersion);
    [$status,$restView]=authTestRequest($s,'/modules/produccion/index.php?id='.$rest['id'],$cookie);
    productionCheck($status===200&&str_contains($restView,'Comprobar disponibilidad')&&str_contains($restView,'Registrar producción')&&str_contains($restView,'name="consumed[')&&str_contains($restView,'name="byproduct[')&&str_contains($restView,'Reservado'),'La orden confirmada no muestra reserva ni el registro de producción.');
    [$status]=authTestRequest($s,'/modules/produccion/index.php?id='.$rest['id'],$cookie,$post($restView,['action'=>'reserve_production','version'=>(string)($restVersion+1)]));
    productionCheck($status===303,'Comprobar disponibilidad por HTTP falló ('.$status.').');
    [$status,$restView]=authTestRequest($s,'/modules/produccion/index.php?id='.$rest['id'],$cookie);
    productionCheck(str_contains($restView,'Todos los componentes quedaron reservados'),'Comprobar disponibilidad no informó el resultado.');
    [$status]=authTestRequest($s,'/modules/produccion/index.php?id='.$rest['id'],$cookie,$post($restView,['action'=>'finish_production','version'=>(string)($restVersion+2),'produced_quantity'=>'1','consumed'=>[],'byproduct'=>[]]));
    productionCheck($status===303&&loadProductionOrder($db,(int)$rest['id'])['status']==='done'&&$quantity($cheese,$finishedRoom)==='4.00','Registrar producción por HTTP falló ('.$status.').');
    $saleName=(string)$db->query('SELECT name FROM inventory_operations WHERE id='.$sale)->fetchColumn();
    [$status,$movements]=authTestRequest($s,'/modules/inventario/informes.php?view=movements&q='.rawurlencode($saleName.'-K'),$cookie);
    productionCheck($status===200&&str_contains($movements,'operaciones.php?type=delivery&amp;id='.$sale),'El historial no enlaza los ingredientes del kit con su entrega.');
    echo "RUN browser UI\n";
    $uiDraft=saveProductionOrder($db,['bom_id'=>null,'lot_name'=>null,'product_id'=>$bread]+$order,null,null,[['product_id'=>$flour,'quantity'=>'1.00']]);
    $env=getenv();$env['NEXO_TEST_BASE_URL']=$s['url'];$env['NEXO_TEST_LOGIN']=$login;$env['NEXO_TEST_PASSWORD']=$password;
    $uiConfirmed=saveProductionOrder($db,['bom_id'=>$cheeseBom,'product_id'=>$cheese,'lot_name'=>null,'quantity'=>'2.00']+$order,null,null,[]);confirmProductionOrder($db,$uiConfirmed,1);
    $env['NEXO_PRODUCTION_UI']=json_encode(['bom'=>$bom,'draft'=>$uiDraft,'cake'=>$cake,'bread'=>$bread,'flour'=>$flour,'cheese'=>$cheese,'dish'=>$dish,'confirmed'=>$uiConfirmed]);
    $process=proc_open(['node',__DIR__.'/production-ui.js'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes,dirname(__DIR__),$env,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);
    productionCheck(proc_close($process)===0,'La prueba de interfaz de Producción falló.');
    echo "PASS production: repeatable migration, bills of materials with estimated cost, scaled orders, draft → confirmed → done, FEFO lot consumption, consumables without stock, reservations, all-or-nothing stock and real cost, permissions and HTTP views linked from inventory; kits consumed on delivery with shortages, byproducts with cost share, waste, reservations on confirm and partial production with backorder.\n";
}finally{unset($GLOBALS['company_context']);if($cookie&&is_file($cookie))unlink($cookie);stopAuthTestServer($s);}
