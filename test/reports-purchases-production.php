<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/company-repository.php';

function rpCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function rpText(string $html): string {return html_entity_decode(preg_replace('/\s+/u',' ',strip_tags(preg_replace('/<(script|style)\b.*?<\/\1>/is','',$html)??''))??'',ENT_QUOTES|ENT_HTML5,'UTF-8');}
function rpRow(string $html,string $needle): string
{
    if(!preg_match_all('/<tr>(.*?)<\/tr>/s',$html,$rows))return '';
    foreach($rows[1] as $row){$text=rpText(str_replace(['</td>','</th>'],['</td> | ','</th> | '],$row));if(str_contains($text,$needle))return $text;}
    return '';
}
function rpSummary(string $html,string $label,string $value): bool { return (bool)preg_match('/'.preg_quote($label,'/').'\s*'.preg_quote($value,'/').'/u',rpText($html)); }

$s=startAuthTestServer();$cookies=[];
try {
    $db=$s['db'];
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261212021052_datos_fiscales_facturas.php';$migration($db);
    if(!$db->query('SELECT id FROM business_company WHERE id=1')->fetchColumn()){$db->exec("INSERT INTO business_company(id,name) VALUES(1,'Empresa inicial de prueba')");companySeedDefaults($db,1);}
    $password=bin2hex(random_bytes(12));$login='compras.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);
    $actor=createFirstAdministrator($db,['name'=>'Compras','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$actor]);
    $tag=bin2hex(random_bytes(3));$today=new DateTimeImmutable('now',new DateTimeZone('America/Caracas'));
    $day=static fn(int $offset): string=>$today->modify(($offset>=0?'+':'').$offset.' days')->format('Y-m-d');
    $display=static fn(string $date): string=>implode('/',array_reverse(explode('-',$date)));

    $db->exec('SET @nexo_company_id=1');
    $types=array_flip($db->query('SELECT id,system_key FROM contact_types WHERE system_key IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR));
    $contact=static function(string $name)use($db,$types): int {$db->prepare('INSERT INTO contacts(name,type_id) VALUES(?,?)')->execute([$name,$types['supplier']]);return (int)$db->lastInsertId();};
    $s1=$contact('Proveedor Uno '.$tag);$s2=$contact('Proveedor Dos '.$tag);
    $db->prepare('INSERT INTO inventory_categories(name) VALUES(?)')->execute(['Insumos '.$tag]);$category=(int)$db->lastInsertId();
    $product=static function(string $name,?int $category,string $type='goods')use($db): int {$db->prepare('INSERT INTO inventory_products(name,sale_price,product_type,category_id) VALUES(?,1,?,?)')->execute([$name,$type,$category]);return (int)$db->lastInsertId();};
    $flour=$product('Harina '.$tag,$category);$sugar=$product('Azúcar '.$tag,null);$bread=$product('Pan '.$tag,null);$combo=$product('Combo '.$tag,null);$freight=$product('Flete '.$tag,null,'service');
    $invoice=static function(int $contact,string $date,string $currency,array $lines,array $extra=[])use($db): int {
        $base='0.00';$tax='0.00';$rows=[];
        foreach($lines as [$p,$n,$qty,$price,$rate]){$b=bcmul($qty,$price,2);$t=bcdiv(bcmul($b,$rate,4),'100',2);$base=bcadd($base,$b,2);$tax=bcadd($tax,$t,2);$rows[]=[$p,$n,$qty,$price,$rate,$b,$t,bcadd($b,$t,2)];}
        $data=array_merge(['invoice_type'=>'supplier','contact_id'=>$contact,'invoice_address'=>'','invoice_date'=>$date,'base_amount'=>$base,'tax_amount'=>$tax,'total_amount'=>bcadd($base,$tax,2),
            'status'=>'posted','currency_code'=>$currency,'currency_primary_code'=>'USD','currency_alternate_code'=>'VES','exchange_rate'=>'40.00'],$extra);
        $db->prepare('INSERT INTO accounting_invoices('.implode(',',array_keys($data)).') VALUES('.implode(',',array_fill(0,count($data),'?')).')')->execute(array_values($data));
        $id=(int)$db->lastInsertId();$db->prepare('UPDATE accounting_invoices SET name=? WHERE id=?')->execute(['FP'.$id,$id]);
        foreach($rows as $n=>$r)$db->prepare('INSERT INTO accounting_invoice_lines(invoice_id,position,product_id,product_name,quantity,unit_price,tax_rate,base_amount,tax_amount,total_amount,unit_cost) VALUES(?,?,?,?,?,?,?,?,?,?,0)')
            ->execute([$id,$n,$r[0],$r[1],$r[2],$r[3],$r[4],$r[5],$r[6],$r[7]]);
        return $id;
    };
    // F1: 10 harina a 2 (16 %); F2: 5 harina a 3; F3: 2 azúcar a 80 VES exento (= 4 USD); nota de crédito: 1 harina a 3.
    $invoice($s1,$day(-20),'USD',[[$flour,'Harina '.$tag,'10.00','2.00','16.00']]);
    $f2=$invoice($s1,$day(-5),'USD',[[$flour,'Harina '.$tag,'5.00','3.00','16.00']],['supplier_invoice_number'=>'P2-'.$tag]);
    $invoice($s2,$day(-4),'VES',[[$sugar,'Azúcar '.$tag,'2.00','80.00','0.00']]);
    $nc=$invoice($s1,$day(-1),'USD',[[$flour,'Harina '.$tag,'1.00','3.00','16.00']],['document_type'=>'credit','reversal_of_id'=>$f2,'credit_reason'=>'Vencida '.$tag,'supplier_invoice_number'=>'NC-'.$tag]);
    // Órdenes de compra: PO1 atrasada con 4 harinas por recibir; PO2 servicio por facturar con llegada futura.
    $order=static function(int $supplier,?string $expected,array $lines)use($db,$day): string {
        $name='P-'.bin2hex(random_bytes(3));
        $db->prepare("INSERT INTO purchase_orders(name,supplier_id,order_date,expected_date,status,currency_code,total_amount,base_amount,invoice_address) VALUES(?,?,?,?,'purchase','USD',0,0,'')")->execute([$name,$supplier,$day(-10),$expected]);$id=(int)$db->lastInsertId();
        foreach($lines as $n=>[$p,$type,$qty,$price,$rate])$db->prepare("INSERT INTO purchase_order_lines(order_id,position,product_id,product_name,quantity,unit_price,tax_rate,base_amount,total_amount,product_type,invoice_policy) VALUES(?,?,?,'Línea',?,?,?,0,0,?,'ordered')")
            ->execute([$id,$n,$p,$qty,$price,$rate,$type]);
        return $name;
    };
    $po1=$order($s1,$day(-2),[[$flour,'goods','4.00','2.00','16.00']]);$po2=$order($s2,$day(5),[[$freight,'service','1.00','10.00','0.00']]);
    // Producción.
    $db->prepare('INSERT INTO inventory_warehouses(name) VALUES(?)')->execute(['Planta '.$tag]);$warehouse=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO inventory_locations(name,warehouse_id,location_type) VALUES('Existencias',?,'internal')")->execute([$warehouse]);$location=(int)$db->lastInsertId();
    $production=static function(string $status,string $scheduled,?string $done,string $qty,string $produced,?string $cost,array $lines)use($db,$bread,$location): string {
        $name='MO-'.bin2hex(random_bytes(3));
        $db->prepare("INSERT INTO production_orders(name,product_id,quantity,produced_quantity,status,scheduled_date,component_location_id,finished_location_id,notes,total_cost,unit_cost,done_at,lot_name) VALUES(?,?,?,?,?,?,?,?,'',?,?,?,?)")
            ->execute([$name,$bread,$qty,$produced,$status,$scheduled,$location,$location,$cost,$cost!==null?bcdiv($cost,$produced,2):null,$done,$done?'L-'.$name:null]);$id=(int)$db->lastInsertId();
        foreach($lines as $n=>[$p,$planned,$consumed,$unit])$db->prepare('INSERT INTO production_order_lines(order_id,position,product_id,quantity,consumed_quantity,unit_cost) VALUES(?,?,?,?,?,?)')->execute([$id,$n,$p,$planned,$consumed,$unit]);
        return $name;
    };
    $mo1=$production('done',$day(-4),$day(-3).' 15:00:00','10.00','9.00','18.00',[[$flour,'5.00','6.00','1.00']]);
    $mo2=$production('done',$day(-2),$day(-1).' 09:00:00','5.00','5.00','10.00',[[$flour,'2.50','2.50','1.00']]);
    $production('done',$day(-61),$day(-60).' 09:00:00','99.00','99.00','99.00',[[$flour,'99.00','99.00','1.00']]);
    $mo3=$production('confirmed',$day(-2),null,'7.00','0.00',null,[]);$mo4=$production('draft',$day(3),null,'3.00','0.00',null,[]);
    $db->prepare("INSERT INTO inventory_operations(name,operation_type,status,source_location_id,destination_location_id,scheduled_date) VALUES(?,'delivery','done',?,?,?)")->execute(['ENT/'.$tag,$location,$location,$day(0)]);$operation=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO production_kit_shortages(operation_id,kit_product_id,product_id,location_id,quantity) VALUES(?,?,?,?,2)')->execute([$operation,$combo,$flour,$location]);
    $db->prepare('INSERT INTO production_kit_shortages(operation_id,kit_product_id,product_id,location_id,quantity,resolved_at) VALUES(?,?,?,?,1,NOW())')->execute([$operation,$combo,$sugar,$location]);

    $cookie=$cookies[]=tempnam(sys_get_temp_dir(),'reports-purchases-');
    [, $html]=authTestRequest($s,'/login.php',$cookie);rpCheck(authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password])[0]===303,'No inició sesión.');
    $run=static function(string $module,string $report,array $filters,string $format='html',?string $who=null)use($s,&$cookie,$day): array {
        return authTestRequest($s,'/modules/'.$module.'/reportes.php?'.http_build_query(['report'=>$report,'run'=>'1','format'=>$format]+$filters+['from'=>$day(-30),'to'=>$day(0),'currency'=>'USD']),$who??$cookie);
    };

    // 1. Catálogos y pestañas.
    [$code,$html]=authTestRequest($s,'/modules/compras/reportes.php',$cookie);
    rpCheck($code===200&&substr_count($html,'data-report-open')===6&&str_contains($html,'href="reportes.php" aria-current="page"'),'El catálogo de Compras no está completo.');
    [$code,$html]=authTestRequest($s,'/modules/produccion/reportes.php',$cookie);
    rpCheck($code===200&&substr_count($html,'data-report-open')===4&&str_contains($html,'href="reportes.php" aria-current="page"'),'El catálogo de Producción no está completo.');

    // 2. Compras: netas 20 + 15 + 4 − 3 = 36.
    [$code,$html]=$run('compras','purchase_period',['group'=>'month']);
    rpCheck($code===200&&rpSummary($html,'Compras netas','36,00')&&str_contains($html,'>Compras netas</th>'),'Compras por período incorrectas: '.rpText($html));
    [, $html]=$run('compras','purchase_period',['group'=>'day','supplier_id'=>(string)$s2]);rpCheck(rpSummary($html,'Compras netas','4,00'),'El filtro de proveedor no funciona.');
    [, $html]=$run('compras','purchase_supplier',[]);
    rpCheck(str_contains(rpRow($html,'Proveedor Uno '.$tag),'32,00')&&str_contains(rpRow($html,'Proveedor Uno '.$tag),'88,89')&&str_contains(rpRow($html,'Proveedor Dos '.$tag),'11,11'),'Compras por proveedor incorrectas: '.rpText($html));
    [, $html]=$run('compras','purchase_product',['category_id'=>'']);$row=rpRow($html,'Harina '.$tag);
    rpCheck(str_contains($row,'Insumos '.$tag)&&str_contains($row,'| 14,00 |')&&str_contains($row,'| 2,29 |')&&str_contains($row,'32,00'),'Compras por producto incorrectas: '.$row);
    [, $html]=$run('compras','purchase_product',['category_id'=>(string)$category]);rpCheck(!str_contains($html,'Azúcar '.$tag),'El filtro de categoría de compras no funciona.');

    // 3. Precios: 2,00 y 3,00 → último 3,00, promedio 35/15 = 2,33, variación 50 %.
    [, $html]=$run('compras','purchase_prices',['product_id'=>(string)$flour]);$row=rpRow($html,'Proveedor Uno '.$tag);
    rpCheck(str_contains($row,$display($day(-5)))&&preg_match('/\|\s*3,00\s*\|\s*2,00\s*\|\s*3,00\s*\|\s*2,33\s*\|\s*50,00/',$row)===1&&!str_contains($html,'Azúcar '.$tag),'Precios de compra incorrectos: '.$row);

    // 4. Devoluciones: 3 sobre 39 en bruto = 7,69 %.
    [, $html]=$run('compras','purchase_returns',[]);$row=rpRow($html,'FP'.$nc);
    rpCheck(str_contains($row,'NC-'.$tag)&&str_contains($row,'FP'.$f2.' · P2-'.$tag)&&str_contains($row,'Vencida '.$tag)&&str_contains($row,'3,48')&&rpSummary($html,'Devuelto sobre lo comprado','7,69 %'),'Devoluciones a proveedores incorrectas: '.rpText($html));

    // 5. Órdenes de compra pendientes.
    [, $html]=$run('compras','pending_purchases',['pending'=>'any']);
    rpCheck(str_contains(rpRow($html,$po1),'| 2 |')&&str_contains(rpRow($html,$po1),'4,00')&&str_contains(rpRow($html,$po1),'9,28')&&str_contains(rpRow($html,$po2),'10,00')&&rpSummary($html,'Atrasadas','1'),'Órdenes de compra pendientes incorrectas: '.rpText($html));
    [, $html]=$run('compras','pending_purchases',['pending'=>'late']);rpCheck(str_contains($html,$po1)&&!str_contains($html,$po2),'El filtro de atrasadas no funciona.');
    [, $html]=$run('compras','pending_purchases',['pending'=>'receipt']);rpCheck(str_contains($html,$po1)&&!str_contains($html,$po2),'El filtro por recibir no funciona.');

    // 6. Producción realizada.
    [, $html]=$run('produccion','production_done',['group'=>'order']);
    rpCheck(str_contains(rpRow($html,$mo1),'L-'.$mo1)&&str_contains(rpRow($html,$mo1),'9,00')&&str_contains(rpRow($html,$mo1),'18,00')&&str_contains(rpRow($html,$mo2),'10,00')&&!str_contains($html,'99,00'),'Producción realizada incorrecta: '.rpText($html));
    [, $html]=$run('produccion','production_done',['group'=>'product']);$row=rpRow($html,'Pan '.$tag);
    rpCheck(preg_match('/\|\s*2\s*\|\s*15,00\s*\|\s*14,00\s*\|\s*28,00\s*\|\s*2,00/',$row)===1&&rpSummary($html,'Cumplimiento','93,33 %'),'Producción por producto incorrecta: '.$row);

    // 7. Consumo: planificado 7,5, consumido 8,5 → +1 (13,33 %).
    [, $html]=$run('produccion','consumption',['product_id'=>'','category_id'=>'']);$row=rpRow($html,'Harina '.$tag);
    rpCheck(preg_match('/\|\s*2\s*\|\s*7,50\s*\|\s*8,50\s*\|\s*1,00\s*\|\s*13,33\s*\|\s*8,50/',$row)===1&&rpSummary($html,'Con consumo mayor al planificado','1'),'Consumo de materiales incorrecto: '.$row);

    // 8. Pendientes y faltantes.
    [, $html]=$run('produccion','pending_production',['state'=>'all']);
    rpCheck(str_contains(rpRow($html,$mo3),'Confirmada')&&str_contains(rpRow($html,$mo3),'| 2')&&str_contains(rpRow($html,$mo4),'Borrador')&&!str_contains($html,$mo1),'Órdenes de producción pendientes incorrectas.');
    [, $html]=$run('produccion','pending_production',['state'=>'late']);rpCheck(str_contains($html,$mo3)&&!str_contains($html,$mo4),'El filtro de atrasadas de producción no funciona.');
    [, $html]=$run('produccion','kit_shortages',['state'=>'pending']);
    rpCheck(str_contains(rpRow($html,'Harina '.$tag),'Combo '.$tag)&&str_contains(rpRow($html,'Harina '.$tag),'Pendiente')&&!str_contains($html,'Azúcar '.$tag),'Faltantes de kits incorrectos.');
    [, $html]=$run('produccion','kit_shortages',['state'=>'all']);rpCheck(rpSummary($html,'Faltantes','2'),'El filtro de faltantes resueltos no funciona.');

    // 9. Archivos.
    [$code,$body,,$headers]=$run('compras','purchase_prices',[],'xlsx');rpCheck($code===200&&str_starts_with($body,'PK')&&preg_grep('/filename="precios-de-compra-por-producto-/',$headers),'El Excel de precios no se generó.');
    [$code,$body]=$run('produccion','production_done',['group'=>'order'],'pdf');rpCheck($code===200&&str_starts_with($body,'%PDF'),'El PDF de producción no se generó.');

    // 10. Permisos: Consulta ve órdenes de compra pendientes, no compras facturadas ni costos.
    $limited='consulta.'.bin2hex(random_bytes(4));
    $limitedId=saveAuthUser($db,['name'=>'Consulta','login'=>$limited,'email'=>'','active'=>'1','groups'=>[(int)$db->query("SELECT id FROM access_groups WHERE system_key='readonly'")->fetchColumn()],'password'=>$password,'password_confirmation'=>$password],null,null,$actor,bin2hex(random_bytes(32)));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$limitedId]);
    $db->prepare('INSERT IGNORE INTO company_user_access(user_id,company_id) VALUES(?,1)')->execute([$limitedId]);
    $other=$cookies[]=tempnam(sys_get_temp_dir(),'reports-purchases-limited-');
    [, $html]=authTestRequest($s,'/login.php',$other);authTestRequest($s,'/login.php',$other,['csrf'=>authTestToken($html),'login'=>$limited,'password'=>$password]);
    [$code,$html]=authTestRequest($s,'/modules/compras/reportes.php',$other);
    rpCheck($code===200&&str_contains($html,'>Órdenes de compra pendientes</span>')&&!str_contains($html,'>Compras por proveedor</span>'),'El grupo Consulta ve compras facturadas.');
    rpCheck($run('compras','purchase_supplier',[],'html',$other)[0]===403,'El grupo Consulta pudo abrir compras por proveedor.');
    // Consulta puede leer Producción, pero sin permiso de costos no ve importes.
    [$code,$html]=$run('produccion','production_done',['group'=>'order'],'html',$other);
    rpCheck($code===200&&str_contains($html,$mo1)&&!str_contains($html,'>Costo total</th>')&&!str_contains(rpRow($html,$mo1),'18,00'),'Sin permiso de costos se ven los costos de producción.');
    [, $html]=$run('produccion','consumption',['product_id'=>'','category_id'=>''],'html',$other);rpCheck(!str_contains($html,'>Costo consumido</th>'),'Sin permiso de costos se ve el costo consumido.');

    echo "PASS reports-purchases-production\n";
} finally {
    foreach($cookies as $cookie)@unlink($cookie);
    stopAuthTestServer($s);
}
