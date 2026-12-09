<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/production-repository.php';
require_once dirname(__DIR__).'/php/permissions.php';
require_once dirname(__DIR__).'/php/company-connection.php';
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
    productionCheck((int)$raw->query("SELECT COUNT(*) FROM access_permissions WHERE code LIKE 'produccion.%'")->fetchColumn()===10,'El catálogo de permisos de Producción no tiene 10 acciones.');
    $adminGrants=(int)$raw->query("SELECT COUNT(*) FROM access_group_permissions p JOIN access_groups g ON g.id=p.group_id WHERE g.system_key='administrator' AND p.permission_code LIKE 'produccion.%'")->fetchColumn();
    productionCheck($adminGrants===10,'El grupo Administrador no recibió los permisos de Producción ('.$adminGrants.').');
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
    productionCheck((int)$db->query('SELECT COUNT(*) FROM inventory_operations WHERE production_order_id='.$id)->fetchColumn()===0,'Un rechazo dejó operaciones de producción.');
    $stock($flour,$stockRoom,'10.00');
    $result=finishProductionOrder($db,$id,5);
    productionCheck($result===['total_cost'=>'7.40','unit_cost'=>'1.85'],'Costo real incorrecto: '.json_encode($result));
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

    echo "RUN permissions and routes\n";
    productionCheck(permissionRoute(authBasePath().'/modules/produccion/index.php',[])==='produccion.orders'&&permissionRoute(authBasePath().'/modules/produccion/listas.php',[])==='produccion.boms','Rutas de Producción sin permiso asociado.');
    productionCheck(permissionAction('produccion.orders','finish_production',1)==='validate'&&permissionAction('produccion.orders','confirm_production',1)==='confirm'&&permissionAction('produccion.orders','reset_production',1)==='edit'&&permissionAction('produccion.orders','load_bom_lines',null)==='create'&&permissionAction('produccion.boms','toggle_active',1)==='archive','Acciones de Producción mal asociadas.');
    productionCheck(permissionOperationResource('production')==='produccion.orders'&&accessActionLabel('produccion.orders','validate')==='Terminar producción','La operación de producción no usa el permiso del módulo.');

    echo "RUN HTTP views\n";
    $cookie=tempnam(sys_get_temp_dir(),'nexo-production-cookie-');$r=authTestRequest($s,'/login.php',$cookie);$r=authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($r[1]),'login'=>$login,'password'=>$password]);productionCheck($r[0]===303,'Login falló.');
    [$status,$home]=authTestRequest($s,'/index.php',$cookie);
    productionCheck($status===200&&str_contains($home,'konta-icon-produccion')&&str_contains($home,'/modules/produccion/'),'El inicio no muestra el módulo Producción.');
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
    echo "RUN browser UI\n";
    $uiDraft=saveProductionOrder($db,['bom_id'=>null,'lot_name'=>null,'product_id'=>$bread]+$order,null,null,[['product_id'=>$flour,'quantity'=>'1.00']]);
    $env=getenv();$env['NEXO_TEST_BASE_URL']=$s['url'];$env['NEXO_TEST_LOGIN']=$login;$env['NEXO_TEST_PASSWORD']=$password;
    $env['NEXO_PRODUCTION_UI']=json_encode(['bom'=>$bom,'draft'=>$uiDraft,'cake'=>$cake,'bread'=>$bread,'flour'=>$flour]);
    $process=proc_open(['node',__DIR__.'/production-ui.js'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes,dirname(__DIR__),$env,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);
    productionCheck(proc_close($process)===0,'La prueba de interfaz de Producción falló.');
    echo "PASS production: repeatable migration, bills of materials with estimated cost, scaled orders, draft → confirmed → done, FEFO lot consumption, consumables without stock, reservations, all-or-nothing stock and real cost, permissions and HTTP views linked from inventory.\n";
}finally{unset($GLOBALS['company_context']);if($cookie&&is_file($cookie))unlink($cookie);stopAuthTestServer($s);}
