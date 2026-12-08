<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/restaurant-schema.php';
require_once dirname(__DIR__).'/php/restaurant-controller.php';
require_once dirname(__DIR__).'/php/company-connection.php';
require_once dirname(__DIR__).'/php/bcv-sync.php';
function waiterCheck(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function waiterReject(callable $work,int $code=0):void{try{$work();}catch(InvalidArgumentException $e){if($code&&$e->getCode()!==$code)throw new RuntimeException('Rechazo con código '.$e->getCode().': '.$e->getMessage());return;}throw new RuntimeException('Se aceptó una operación inválida.');}
$key=static fn():string=>bin2hex(random_bytes(32));
echo "RUN waiter migration\n";
$s=startAuthTestServer();$cookie=null;
try{
    $raw=$s['db'];$password=bin2hex(random_bytes(12));$login='mesero.'.bin2hex(random_bytes(5));$token=prepareFirstAdministrator($raw);
    $actor=createFirstAdministrator($raw,['name'=>'Caja meseros','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$token));
    installRestaurant($raw);bcvApplyPublication($raw,['rate'=>'100.00','effective_date'=>commerceToday(),'source'=>'bcv']);
    // Repeating the migration keeps one type and one column.
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261208150249_mesero_restaurante.php';$migration($raw);$migration($raw);
    waiterCheck((int)$raw->query("SELECT COUNT(*) FROM contact_types WHERE system_key='waiter'")->fetchColumn()===1,'El tipo Mesero falta o se duplicó.');
    waiterCheck($raw->query("SHOW COLUMNS FROM restaurant_accounts LIKE 'waiter_contact_id'")->fetch()!==false,'Falta la columna del mesero.');
    $c=require dirname(__DIR__).'/php/config/database.php';
    $db=new CompanyConnection('mysql:host='.$c['host'].';port='.$c['port'].';dbname='.$s['database'].';charset=utf8mb4',$c['username'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false],[1],1,$actor,$raw->query('SELECT table_name FROM company_schema_tables')->fetchAll(PDO::FETCH_COLUMN));
    $prefix='Meseros '.bin2hex(random_bytes(4));$area=restaurantSaveArea($db,['name'=>$prefix,'active'=>1]);
    $tables=[];foreach([1,2,3] as $x)$tables[$x]=restaurantSaveTable($db,['area_id'=>$area,'name'=>'Mesa '.$x,'capacity'=>4,'position_x'=>$x,'position_y'=>1,'active'=>1]);
    $db->prepare('INSERT INTO inventory_categories(name,restaurant_enabled) VALUES(?,1)')->execute([$prefix]);$category=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO inventory_products(name,sale_enabled,sale_price,currency_code,product_type,category_id) VALUES(?,1,5,'USD','goods',?)")->execute([$prefix,$category]);$product=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO inventory_warehouses(name) VALUES(?)')->execute([$prefix]);$warehouse=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO inventory_locations(name,warehouse_id,location_type) VALUES(?,?,'internal')")->execute([$prefix,$warehouse]);$location=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO inventory_stock(product_id,location_id,quantity) VALUES(?,?,10)')->execute([$product,$location]);
    $type=static fn(string $k):int=>(int)$raw->query("SELECT id FROM contact_types WHERE system_key='$k'")->fetchColumn();
    $contact=static function(string $name,int $typeId,int $active=1)use($db):int{$db->prepare('INSERT INTO contacts(name,type_id,active) VALUES(?,?,?)')->execute([$name,$typeId,$active]);return (int)$db->lastInsertId();};
    $customer=$contact($prefix.' cliente',$type('client'));
    $juan=$contact($prefix.' Juan',$type('waiter'));$ana=$contact($prefix.' Ana',$type('waiter'));$retired=$contact($prefix.' Retirado',$type('waiter'),0);

    echo "RUN waiter contacts and assignment\n";
    $names=array_column(restaurantWaiterContacts($db),'name');
    waiterCheck(in_array($prefix.' Juan',$names,true)&&in_array($prefix.' Ana',$names,true)&&!in_array($prefix.' Retirado',$names,true),'La lista de meseros no muestra solo los activos.');
    foreach([$customer,$retired] as $invalid)waiterReject(fn()=>restaurantOpenAccount($db,['table_id'=>$tables[1],'table_version'=>1,'waiter_id'=>$actor,'waiter_contact_id'=>$invalid,'guests'=>1,'request_key'=>$key()]));
    $account=restaurantOpenAccount($db,['table_id'=>$tables[1],'table_version'=>1,'waiter_id'=>$actor,'waiter_contact_id'=>$juan,'guests'=>1,'request_key'=>$key()]);
    waiterCheck((int)restaurantRecord($db,'restaurant_accounts',$account)['waiter_contact_id']===$juan,'La cuenta no guardó el mesero.');
    $noWaiter=restaurantOpenAccount($db,['table_id'=>$tables[2],'table_version'=>1,'waiter_id'=>$actor,'guests'=>1,'request_key'=>$key()]);
    waiterCheck(restaurantRecord($db,'restaurant_accounts',$noWaiter)['waiter_contact_id']===null,'Una cuenta sin mesero recibió uno.');
    $change=['waiter_contact_id'=>$ana,'version'=>1,'reason'=>'Cambio de turno','request_key'=>$key()];
    restaurantChangeWaiter($db,$account,$change);restaurantChangeWaiter($db,$account,$change);
    $record=restaurantRecord($db,'restaurant_accounts',$account);
    waiterCheck((int)$record['waiter_contact_id']===$ana&&(int)$record['version']===2,'El cambio de mesero no se aplicó una sola vez.');
    $events=$db->prepare("SELECT reason,details FROM restaurant_audit_events WHERE account_id=? AND action='change_waiter'");$events->execute([$account]);$events=$events->fetchAll();
    waiterCheck(count($events)===1&&$events[0]['reason']==='Cambio de turno'&&json_decode($events[0]['details'],true)['previous_waiter_contact_id']===$juan,'El historial del cambio de mesero es incorrecto.');
    waiterReject(fn()=>restaurantChangeWaiter($db,$account,['waiter_contact_id'=>$ana,'version'=>2,'request_key'=>$key()]));
    waiterReject(fn()=>restaurantChangeWaiter($db,$account,['waiter_contact_id'=>$juan,'version'=>1,'request_key'=>$key()]),409);

    echo "RUN waiter on sale and invoice\n";
    restaurantCartCommand($db,$account,['action'=>'pos_add','product_id'=>$product,'version'=>2,'request_key'=>$key()]);
    $cash=(int)$db->query("SELECT id FROM accounting_payment_accounts WHERE account_type='cash' AND (currency_code IS NULL OR currency_code='USD') LIMIT 1")->fetchColumn();
    $method=(int)$db->query('SELECT id FROM accounting_payment_methods LIMIT 1')->fetchColumn();
    $invoice=restaurantCheckout($db,$account,['customer_id'=>$customer,'location_id'=>$location,'account_id'=>$cash,'method_id'=>$method,'version'=>3,'request_key'=>$key()]);
    $q=$db->prepare('SELECT i.salesperson_id AS invoice_seller,s.salesperson_id AS sale_seller FROM restaurant_account_carts c JOIN accounting_invoices i ON i.id=c.invoice_id JOIN sales_quotations s ON s.id=c.sale_id WHERE c.account_id=? AND c.invoice_id=?');$q->execute([$account,$invoice]);$sellers=$q->fetch();
    waiterCheck($sellers&&(int)$sellers['invoice_seller']===$ana&&(int)$sellers['sale_seller']===$ana,'La venta o la factura no quedaron a nombre del mesero: '.json_encode($sellers));
    waiterReject(fn()=>restaurantChangeWaiter($db,$account,['waiter_contact_id'=>$juan,'version'=>4,'request_key'=>$key()]),409);

    echo "RUN own scope through the waiter contact\n";
    $assigned=restaurantOpenAccount($db,['table_id'=>$tables[3],'table_version'=>1,'waiter_id'=>$actor,'waiter_contact_id'=>$juan,'guests'=>1,'request_key'=>$key()]);
    $GLOBALS['permission_runtime']=true;$GLOBALS['permission_user']=['id'=>$actor+100000,'contact_id'=>$juan,'company_contacts'=>[$juan],'administrator'=>false,'group_ids'=>[]];
    $GLOBALS['permission_map']=['restaurante.accounts.read'=>'own','restaurante.accounts.create'=>'own','restaurante.accounts.edit'=>'own'];
    try{
        $visible=array_map('intval',$db->query('SELECT a.id FROM restaurant_accounts a WHERE '.permissionWhere('restaurante.accounts','a'))->fetchAll(PDO::FETCH_COLUMN));
        waiterCheck(in_array($assigned,$visible,true)&&!in_array($noWaiter,$visible,true),'Un mesero con alcance Propios no ve las mesas asignadas a su contacto.');
        waiterCheck(restaurantOwnWaiterContact($db)===$juan&&restaurantWaiterContact($db,'','create')===$juan,'No se propone el mesero del usuario.');
        waiterReject(fn()=>restaurantWaiterContact($db,(string)$ana,'edit'),403);
    }finally{unset($GLOBALS['permission_runtime'],$GLOBALS['permission_user'],$GLOBALS['permission_map']);}

    echo "RUN HTTP views\n";
    $cookie=tempnam(sys_get_temp_dir(),'nexo-waiter-cookie-');$r=authTestRequest($s,'/login.php',$cookie);$r=authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($r[1]),'login'=>$login,'password'=>$password]);waiterCheck($r[0]===303,'Login falló.');
    [$status,$map]=authTestRequest($s,'/modules/restaurante/index.php',$cookie);
    waiterCheck($status===200&&str_contains($map,$prefix.' Juan'),'El mapa no muestra el mesero de la mesa.');
    [$status,$page]=authTestRequest($s,'/modules/restaurante/cuenta.php?id='.$assigned,$cookie);
    waiterCheck($status===200&&str_contains($page,'data-table-option="change_waiter"')&&str_contains($page,'name="waiter_contact_id"'),'La cuenta no ofrece cambiar el mesero.');
    [$status,$changeBody,$location2]=authTestRequest($s,'/modules/restaurante/cuenta.php?id='.$assigned,$cookie,['csrf'=>authTestToken($page),'company_scope'=>authTestToken($page,'company_scope'),'action'=>'change_waiter','version'=>'1','waiter_contact_id'=>(string)$ana,'reason'=>'','request_key'=>$key()]);
    waiterCheck($status===303&&(int)restaurantRecord($db,'restaurant_accounts',$assigned)['waiter_contact_id']===$ana,'Cambiar el mesero por HTTP falló ('.$status.'): '.mb_substr(trim(preg_replace('/s+/',' ',strip_tags($changeBody))),0,600));
    foreach($tables as $tableId)$db->prepare("UPDATE restaurant_tables SET service_state='free',version=version+1 WHERE id=? AND NOT EXISTS(SELECT 1 FROM restaurant_active_tables x WHERE x.table_id=restaurant_tables.id)")->execute([$tableId]);
    $free=restaurantSaveTable($db,['area_id'=>$area,'name'=>'Mesa 4','capacity'=>4,'position_x'=>4,'position_y'=>1,'active'=>1]);
    $route='/modules/restaurante/cuenta.php?new=1&preview=1&table_id='.$free;
    [$status,$preview]=authTestRequest($s,$route,$cookie);
    waiterCheck($status===200&&str_contains($preview,'data-pos-waiter')&&str_contains($preview,$prefix.' Juan'),'La carta de una mesa libre no permite elegir mesero.');
    [$status]=authTestRequest($s,$route,$cookie,['csrf'=>authTestToken($preview),'company_scope'=>authTestToken($preview,'company_scope'),'action'=>'save_first_product','table_id'=>$free,'table_version'=>1,'product_id'=>$product,'waiter_contact_id'=>(string)$juan,'request_key'=>$key()]);
    $q=$db->prepare('SELECT a.waiter_contact_id FROM restaurant_active_tables x JOIN restaurant_accounts a ON a.id=x.account_id WHERE x.table_id=?');$q->execute([$free]);
    waiterCheck($status===303&&(int)$q->fetchColumn()===$juan,'El primer producto no abrió la mesa con el mesero elegido ('.$status.').');
    echo "PASS restaurant waiters: Mesero contact type, repeatable migration, assignment and change with history, sale/invoice salesperson, own scope by waiter contact and HTTP views.\n";
}finally{unset($GLOBALS['company_context']);if($cookie&&is_file($cookie))unlink($cookie);stopAuthTestServer($s);}
