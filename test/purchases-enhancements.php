<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/commerce-repository.php';
require_once dirname(__DIR__).'/php/company.php';
function purchaseCheck(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$s=startAuthTestServer();$cookie=tempnam(sys_get_temp_dir(),'purchase-review-');
try{
    $db=$s['db'];$password=bin2hex(random_bytes(14));$token=prepareFirstAdministrator($db);
    $actor=createFirstAdministrator($db,['name'=>'Compras QA','login'=>'purchase.qa','password'=>$password,'password_confirmation'=>$password],hash('sha256',$token));
    [, $html]=authTestRequest($s,'/login.php',$cookie);purchaseCheck(authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>'purchase.qa','password'=>$password])[0]===303,'Login failed');
    $insert=static function(string $table,array $data)use($db):int{$db->prepare('INSERT INTO '.$table.'('.implode(',',array_keys($data)).') VALUES('.implode(',',array_fill(0,count($data),'?')).')')->execute(array_values($data));return (int)$db->lastInsertId();};
    $type=(int)$db->query("SELECT id FROM contact_types WHERE system_key='supplier'")->fetchColumn();$supplier=$insert('contacts',['name'=>'Proveedor mejoras QA','type_id'=>$type]);
    $product=$insert('inventory_products',['name'=>'Producto compras QA','product_type'=>'service','purchase_enabled'=>1,'invoice_policy'=>'ordered']);
    $tax=$insert('business_taxes',['name'=>'IVA Compras QA','rate'=>'16','module_key'=>'compras']);
    $catalogs=loadPurchaseCatalogs($db,null);
    $input=['supplier_id'=>(string)$supplier,'order_date'=>commerceToday(),'order_type'=>'invoice','currency_code'=>'USD','exchange_rate'=>'100','supplier_reference'=>'COT-QA-001','expected_date'=>commerceToday(),'buyer_id'=>(string)$actor,'notes'=>'Entregar al responsable','lines'=>[['product_id'=>(string)$product,'quantity'=>'2','unit_price'=>'10','tax_id'=>(string)$tax]]];
    [$data,$lines,$errors]=validatePurchaseOrder($input,$catalogs,null);purchaseCheck(!$errors,'Validation failed: '.implode(' ',$errors));$order=savePurchaseOrder($db,$data,$lines,null,null);
    $saved=loadPurchaseOrder($db,$order);purchaseCheck($saved['supplier_reference']==='COT-QA-001'&&$saved['notes']===$input['notes']&&(int)$saved['buyer_id']===$actor,'Tracking fields lost');
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261205141846_completar_gestion_compras.php';$migration($db);$migration($db);purchaseCheck(loadPurchaseOrder($db,$order)===$saved,'Repeated migration changed the order');
    [$code,$html]=authTestRequest($s,'/modules/compras/index.php?id='.$order,$cookie);purchaseCheck($code===200&&str_contains($html,'data-open-invoice-email')&&str_contains($html,'data-create-sales-customer'),'Purchase form or actions missing');
    foreach(['','&supplier_id='.$supplier.'&date_from='.commerceToday().'&date_to='.commerceToday(),'&progress=receipt','&progress=invoice'] as $filter){[$code,$html]=authTestRequest($s,'/modules/compras/index.php?status=all'.$filter,$cookie);purchaseCheck($code===200,'Filters fail: '.$filter);}
    [$code,$html]=authTestRequest($s,'/modules/compras/index.php?date_from=2026-02-31',$cookie);purchaseCheck($code===422,'Invalid date accepted');
    [$code,$json]=authTestRequest($s,'/productos-documento.php?kind=purchase&id='.$order,$cookie);purchaseCheck($code===200&&count(json_decode($json,true)['products'])===1,'Purchase detail endpoint fails');
    [$code,$html]=authTestRequest($s,'/modules/compras/enviar.php?id='.$order,$cookie);purchaseCheck($code===200&&str_contains($html,'message:purchase'),'Email wizard unavailable');
    [$code,$json]=authTestRequest($s,'/modules/compras/enviar.php?id='.$order.'&preview_messages=1&'.http_build_query(['documents'=>['message:purchase']]),$cookie);
    purchaseCheck($code===200&&str_contains(json_decode($json,true)['message'],'Producto compras QA'),'Purchase message preview fails: '.$json);
    $warehouse=$insert('inventory_warehouses',['name'=>'Compras QA']);$location=$insert('inventory_locations',['name'=>'Compras QA','warehouse_id'=>$warehouse,'location_type'=>'internal']);
    $receipt=$insert('inventory_operations',['name'=>'RECEPCION-QA','purchase_order_id'=>$order,'contact_id'=>$supplier,'operation_type'=>'receipt','status'=>'done','source_location_id'=>$location,'destination_location_id'=>$location,'scheduled_date'=>commerceToday()]);
    $insert('inventory_operation_lines',['operation_id'=>$receipt,'product_id'=>$product,'demand'=>'2','quantity'=>'2','position'=>0]);
    foreach(['enviar','compartir'] as $route){
        [$code,$html]=authTestRequest($s,'/modules/inventario/'.$route.'.php?type=receipt&id='.$receipt,$cookie);
        purchaseCheck($code===200&&str_contains($html,'message:receipt'),'Receipt wizard unavailable');
        [$code,$json]=authTestRequest($s,'/modules/inventario/'.$route.'.php?type=receipt&id='.$receipt.'&preview_messages=1&'.http_build_query(['documents'=>['message:receipt']]),$cookie);
        purchaseCheck($code===200&&str_contains(json_decode($json,true)['message'],'Producto compras QA'),'Receipt preview fails: '.$json);
    }
    [$code,$html]=authTestRequest($s,'/modules/compras/compartir.php?id='.$order,$cookie);purchaseCheck($code===200&&str_contains($html,'message:purchase'),'WhatsApp wizard unavailable');
    [$code,$html]=authTestRequest($s,'/modules/contactos/index.php?new=1&sales_wizard=1&wizard_role=supplier&wizard_scope='.urlencode(authTestToken($html,'company_scope')),$cookie);
    purchaseCheck($code===200,'Supplier wizard unavailable');
    if(in_array('--browser',$argv,true)){
        $env=getenv();foreach(['NEXO_TEST_BASE_URL'=>$s['url'],'NEXO_TEST_LOGIN'=>'purchase.qa','NEXO_TEST_PASSWORD'=>$password,'NEXO_PURCHASE_ID'=>$order,'NEXO_PURCHASE_RECEIPT'=>$receipt] as $key=>$value)$env[$key]=(string)$value;
        $process=proc_open(['node',__DIR__.'/purchases-ui.js'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes,dirname(__DIR__),$env,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);purchaseCheck(proc_close($process)===0,'Purchase browser checks failed');
    }
    echo "PASS: purchase tracking fields, responsible user, supplier/date/progress filters, products dialog endpoint, mail/WhatsApp wizards, supplier creation view and repeated additive migration.\n";
}finally{if(is_file($cookie))unlink($cookie);stopAuthTestServer($s);}
