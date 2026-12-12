<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/company-repository.php';

function rsCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function rsText(string $html): string {return html_entity_decode(preg_replace('/\s+/u',' ',strip_tags(preg_replace('/<(script|style)\b.*?<\/\1>/is','',$html)??''))??'',ENT_QUOTES|ENT_HTML5,'UTF-8');}
function rsRow(string $html,string $needle): string
{
    if(!preg_match_all('/<tr>(.*?)<\/tr>/s',$html,$rows))return '';
    foreach($rows[1] as $row){$text=rsText(str_replace(['</td>','</th>'],['</td> | ','</th> | '],$row));if(str_contains($text,$needle))return $text;}
    return '';
}
function rsSummary(string $html,string $label,string $value): bool { return (bool)preg_match('/'.preg_quote($label,'/').'\s*'.preg_quote($value,'/').'/u',rsText($html)); }

$s=startAuthTestServer();$cookies=[];
try {
    $db=$s['db'];
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261212021052_datos_fiscales_facturas.php';$migration($db);
    if(!$db->query('SELECT id FROM business_company WHERE id=1')->fetchColumn()){$db->exec("INSERT INTO business_company(id,name) VALUES(1,'Empresa inicial de prueba')");companySeedDefaults($db,1);}
    $password=bin2hex(random_bytes(12));$login='ventas.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);
    $actor=createFirstAdministrator($db,['name'=>'Ventas','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$actor]);
    $tag=bin2hex(random_bytes(3));$today=new DateTimeImmutable('now',new DateTimeZone('America/Caracas'));
    $day=static fn(int $offset): string=>$today->modify(($offset>=0?'+':'').$offset.' days')->format('Y-m-d');

    $db->exec('SET @nexo_company_id=1');
    $types=array_flip($db->query('SELECT id,system_key FROM contact_types WHERE system_key IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR));
    $contact=static function(string $name,string $role)use($db,$types): int {$db->prepare('INSERT INTO contacts(name,type_id) VALUES(?,?)')->execute([$name,$types[$role]]);return (int)$db->lastInsertId();};
    $first=$contact('Cliente Uno '.$tag,'client');$second=$contact('Cliente Dos '.$tag,'client');$seller=$contact('Vendedora '.$tag,'salesperson');
    $db->prepare('INSERT INTO inventory_categories(name) VALUES(?)')->execute(['Bebidas '.$tag]);$category=(int)$db->lastInsertId();
    $product=static function(string $name,?int $category,string $type='goods')use($db): int {$db->prepare('INSERT INTO inventory_products(name,sale_price,product_type,category_id) VALUES(?,1,?,?)')->execute([$name,$type,$category]);return (int)$db->lastInsertId();};
    $juice=$product('Jugo '.$tag,$category);$course=$product('Curso '.$tag,null,'service');
    /** Factura registrada: líneas [producto, nombre, cantidad, precio, alícuota, costo, comisión unitaria]. */
    $invoice=static function(int $contact,?int $seller,string $date,string $currency,array $lines,array $extra=[])use($db): int {
        $saleLine=$extra['sale_line_id']??null;unset($extra['sale_line_id']);
        $base='0.00';$tax='0.00';$rows=[];
        foreach($lines as [$p,$n,$qty,$price,$rate,$cost,$commission]){$b=bcmul($qty,$price,2);$t=bcdiv(bcmul($b,$rate,4),'100',2);$base=bcadd($base,$b,2);$tax=bcadd($tax,$t,2);$rows[]=[$p,$n,$qty,$price,$rate,$b,$t,bcadd($b,$t,2),$cost,$commission];}
        $data=array_merge(['invoice_type'=>'customer','contact_id'=>$contact,'salesperson_id'=>$seller,'invoice_address'=>'','invoice_date'=>$date,'base_amount'=>$base,'tax_amount'=>$tax,'total_amount'=>bcadd($base,$tax,2),
            'status'=>'posted','currency_code'=>$currency,'currency_primary_code'=>'USD','currency_alternate_code'=>'VES','exchange_rate'=>'40.00'],$extra);
        $db->prepare('INSERT INTO accounting_invoices('.implode(',',array_keys($data)).') VALUES('.implode(',',array_fill(0,count($data),'?')).')')->execute(array_values($data));
        $id=(int)$db->lastInsertId();$db->prepare('UPDATE accounting_invoices SET name=? WHERE id=?')->execute(['FC'.$id,$id]);
        foreach($rows as $n=>$r)$db->prepare('INSERT INTO accounting_invoice_lines(invoice_id,position,product_id,product_name,quantity,unit_price,tax_rate,base_amount,tax_amount,total_amount,unit_cost,commission_unit_amount,sale_line_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id,$n,$r[0],$r[1],$r[2],$r[3],$r[4],$r[5],$r[6],$r[7],$r[8],$r[9],$saleLine]);
        return $id;
    };
    // A: 2 jugos a 50 (16 %), costo 30, comisión 5. B: curso en VES 400 exento (= 10 USD). Nota de crédito: 1 jugo.
    $a=$invoice($first,$seller,$day(-10),'USD',[[$juice,'Jugo '.$tag,'2.00','50.00','16.00','30.00','5.00']]);
    $b=$invoice($second,null,$day(-3),'VES',[[$course,'Curso '.$tag,'1.00','400.00','0.00','0.00',null]]);
    $nc=$invoice($first,$seller,$day(-1),'USD',[[$juice,'Jugo '.$tag,'1.00','50.00','16.00','30.00','5.00']],['document_type'=>'credit','reversal_of_id'=>$a,'credit_reason'=>'Producto dañado '.$tag]);
    $invoice($first,$seller,$day(-2),'USD',[[$juice,'Jugo '.$tag,'9.00','99.00','16.00','1.00','0.00']],['status'=>'draft']);
    // Órdenes: O1 confirmada sin entregar ni facturar; O2 confirmada y facturada (servicio); O3 borrador; O4 cancelada.
    $order=static function(string $status,int $customer,?int $seller,array $lines)use($db,$day): array {
        $total='0.00';foreach($lines as [,, $qty,$price,$rate])$total=bcadd($total,bcmul(bcmul($qty,$price,2),bcadd('1',bcdiv($rate,'100',4),4),2),2);
        $db->prepare("INSERT INTO sales_quotations(name,status,customer_id,salesperson_id,invoice_address,delivery_address,order_date,base_amount,total_amount,currency_code) VALUES(?,?,?,?,'','',?,0,?,'USD')")
            ->execute(['S-'.bin2hex(random_bytes(3)),$status,$customer,$seller,$day(-4),$total]);$id=(int)$db->lastInsertId();$lineIds=[];
        foreach($lines as $n=>[$p,$type,$qty,$price,$rate]){$base=bcmul($qty,$price,2);
            $db->prepare("INSERT INTO sales_quotation_lines(quotation_id,position,product_id,product_name,quantity,unit_price,tax_rate,base_amount,total_amount,product_type,invoice_policy) VALUES(?,?,?,'Línea',?,?,?,?,?,?,'ordered')")
                ->execute([$id,$n,$p,$qty,$price,$rate,$base,$base,$type]);$lineIds[]=(int)$db->lastInsertId();}
        return [$id,$db->query('SELECT name FROM sales_quotations WHERE id='.$id)->fetchColumn(),$lineIds];
    };
    [, $o1]=$order('sale',$first,$seller,[[$juice,'goods','3.00','50.00','16.00']]);
    [$o2id,$o2,$o2lines]=$order('sale',$second,null,[[$course,'service','1.00','20.00','0.00']]);
    $invoice($second,null,$day(-90),'USD',[[$course,'Curso '.$tag,'1.00','20.00','0.00','0.00',null]],['sale_id'=>$o2id,'sale_line_id'=>$o2lines[0]]);
    [, $o3]=$order('draft',$first,$seller,[[$juice,'goods','1.00','10.00','0.00']]);[, $o4]=$order('cancel',$second,null,[[$juice,'goods','1.00','10.00','0.00']]);

    $cookie=$cookies[]=tempnam(sys_get_temp_dir(),'reports-sales-');
    [, $html]=authTestRequest($s,'/login.php',$cookie);rsCheck(authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password])[0]===303,'No inició sesión.');
    $base='/modules/ventas/reportes.php';
    $run=static function(string $report,array $filters,string $format='html',?string $who=null)use($s,&$cookie,$base,$day): array {
        return authTestRequest($s,$base.'?'.http_build_query(['report'=>$report,'run'=>'1','format'=>$format]+$filters+['from'=>$day(-30),'to'=>$day(0),'currency'=>'USD']),$who??$cookie);
    };

    // 1. Catálogo y pestaña.
    [$code,$html]=authTestRequest($s,$base,$cookie);
    rsCheck($code===200&&substr_count($html,'data-report-open')===7&&str_contains($html,'href="reportes.php" aria-current="page"'),'El catálogo de Ventas no está completo o la pestaña no está activa.');
    foreach(['Ventas por período','Ventas por cliente','Ventas por producto','Ventas por vendedor','Órdenes pendientes','Cotizaciones','Devoluciones y notas de crédito'] as $title)rsCheck(str_contains($html,'>'.$title.'</span>'),'Falta '.$title.'.');

    // 2. Por período: netas 100 + 10 − 50 = 60.
    [$code,$html]=$run('sales_period',['group'=>'day']);
    rsCheck($code===200&&str_contains(rsRow($html,implode('/',array_reverse(explode('-',$day(-10))))),'100,00')&&rsSummary($html,'Ventas netas','60,00'),'Ventas por período incorrectas: '.rsText($html));
    rsCheck(str_contains(rsRow($html,implode('/',array_reverse(explode('-',$day(-1))))),'-50,00')&&!str_contains($html,'891,00'),'La nota de crédito no resta o se incluyó un borrador.');
    [, $html]=$run('sales_period',['group'=>'day','currency'=>'VES']);rsCheck(rsSummary($html,'Ventas netas','2.400,00'),'La conversión a VES es incorrecta.');
    [, $html]=$run('sales_period',['group'=>'month']);rsCheck(rsSummary($html,'Ventas netas','60,00'),'La agrupación mensual cambia el total.');

    // 3. Por cliente.
    [, $html]=$run('sales_customer',[]);
    rsCheck(str_contains(rsRow($html,'Cliente Uno '.$tag),'50,00')&&str_contains(rsRow($html,'Cliente Uno '.$tag),'83,33')&&str_contains(rsRow($html,'Cliente Dos '.$tag),'16,67'),'Ventas por cliente incorrectas: '.rsText($html));
    rsCheck(strpos($html,'Cliente Uno '.$tag)<strpos($html,'Cliente Dos '.$tag),'Los clientes no están ordenados por ventas.');

    // 4. Por producto con costo y margen; filtro de categoría.
    [, $html]=$run('sales_product',['category_id'=>'']);$row=rsRow($html,'Jugo '.$tag);
    rsCheck(str_contains($row,'Bebidas '.$tag)&&str_contains($row,'| 1,00 |')&&str_contains($row,'50,00')&&str_contains($row,'30,00')&&str_contains($row,'20,00')&&str_contains($row,'40,00'),'Ventas por producto incorrectas: '.$row);
    [, $html]=$run('sales_product',['category_id'=>(string)$category]);rsCheck(!str_contains($html,'Curso '.$tag)&&str_contains($html,'Jugo '.$tag),'El filtro de categoría no funciona.');

    // 5. Por vendedor.
    [, $html]=$run('sales_seller',[]);
    rsCheck(str_contains(rsRow($html,'Vendedora '.$tag),'50,00')&&str_contains(rsRow($html,'Vendedora '.$tag),'| 5,00')&&str_contains(rsRow($html,'Sin vendedor'),'10,00'),'Ventas por vendedor incorrectas: '.rsText($html));
    [, $html]=$run('sales_period',['group'=>'day','salesperson_id'=>(string)$seller]);rsCheck(rsSummary($html,'Ventas netas','50,00'),'El filtro de vendedor no funciona.');

    // 6. Devoluciones: 50 sobre 110 facturado en bruto.
    [, $html]=$run('returns',[]);
    rsCheck(str_contains(rsRow($html,'FC'.$nc),'FC'.$a)&&str_contains(rsRow($html,'FC'.$nc),'Producto dañado '.$tag)&&str_contains(rsRow($html,'FC'.$nc),'58,00')&&rsSummary($html,'Devuelto sobre lo facturado','45,45 %'),'Devoluciones incorrectas: '.rsText($html));

    // 7. Órdenes pendientes: O1 sí (3 por entregar, 174 por facturar); O2 facturada no.
    [, $html]=$run('pending_orders',['pending'=>'any']);
    rsCheck(str_contains(rsRow($html,$o1),'3,00')&&str_contains(rsRow($html,$o1),'174,00')&&!str_contains($html,'>'.$o2.'<')&&!str_contains($html,$o3),'Órdenes pendientes incorrectas: '.rsText($html));
    [, $html]=$run('pending_orders',['pending'=>'delivery','customer_id'=>(string)$second]);rsCheck(!str_contains($html,$o1),'El filtro de cliente no funciona.');

    // 8. Cotizaciones: 2 confirmadas, 1 abierta, 1 cancelada → conversión 66,67 %.
    [, $html]=$run('quotations',['state'=>'all']);
    rsCheck(rsSummary($html,'Abiertas','1')&&rsSummary($html,'Confirmadas','2')&&rsSummary($html,'Canceladas','1')&&rsSummary($html,'Conversión','66,67 %'),'Cotizaciones incorrectas: '.rsText($html));
    [, $html]=$run('quotations',['state'=>'open']);rsCheck(str_contains($html,$o3)&&!str_contains($html,$o4)&&!str_contains(rsText($html),$o1),'El filtro de estado de cotizaciones no funciona.');

    // 9. Excel.
    [$code,$body,,$headers]=$run('sales_customer',[],'xlsx');rsCheck($code===200&&str_starts_with($body,'PK')&&preg_grep('/filename="ventas-por-cliente-/',$headers),'El Excel de ventas no se generó.');

    // 10. Permisos: el grupo Consulta ve órdenes y cotizaciones, no lo facturado.
    $limited='consulta.'.bin2hex(random_bytes(4));
    $limitedId=saveAuthUser($db,['name'=>'Consulta','login'=>$limited,'email'=>'','active'=>'1','groups'=>[(int)$db->query("SELECT id FROM access_groups WHERE system_key='readonly'")->fetchColumn()],'password'=>$password,'password_confirmation'=>$password],null,null,$actor,bin2hex(random_bytes(32)));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$limitedId]);
    $db->prepare('INSERT IGNORE INTO company_user_access(user_id,company_id) VALUES(?,1)')->execute([$limitedId]);
    $other=$cookies[]=tempnam(sys_get_temp_dir(),'reports-sales-limited-');
    [, $html]=authTestRequest($s,'/login.php',$other);authTestRequest($s,'/login.php',$other,['csrf'=>authTestToken($html),'login'=>$limited,'password'=>$password]);
    [$code,$html]=authTestRequest($s,$base,$other);
    rsCheck($code===200&&str_contains($html,'>Órdenes pendientes</span>')&&str_contains($html,'>Cotizaciones</span>')&&!str_contains($html,'>Ventas por cliente</span>'),'El grupo Consulta ve reportes de facturación.');
    rsCheck($run('sales_customer',[],'html',$other)[0]===403,'El grupo Consulta pudo abrir ventas por cliente.');

    echo "PASS reports-sales\n";
} finally {
    foreach($cookies as $cookie)@unlink($cookie);
    stopAuthTestServer($s);
}
