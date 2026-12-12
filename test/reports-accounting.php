<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/company-repository.php';

function raCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function raText(string $html): string {return html_entity_decode(preg_replace('/\s+/u',' ',strip_tags(preg_replace('/<(script|style)\b.*?<\/\1>/is','',$html)??''))??'',ENT_QUOTES|ENT_HTML5,'UTF-8');}
/** Texto de la fila de la tabla del reporte que contiene $needle (celdas separadas por « | »). */
function raRow(string $html,string $needle): ?string
{
    if(!preg_match_all('/<tr>(.*?)<\/tr>/s',$html,$rows))return null;
    foreach($rows[1] as $row){$text=raText(str_replace(['</td>','</th>'],['</td> | ','</th> | '],$row));if(str_contains($text,$needle))return $text;}
    return null;
}
function raFoot(string $html): string { return preg_match('/<tfoot>(.*?)<\/tfoot>/s',$html,$m)?raText(str_replace(['</td>','</th>'],[' | ',' | '],$m[1])):''; }
function raSummary(string $html,string $label,string $value): bool { return (bool)preg_match('/'.preg_quote($label,'/').'\s*'.preg_quote($value,'/').'/u',raText($html)); }

$s=startAuthTestServer();$cookies=[];
try {
    $db=$s['db'];
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261212021052_datos_fiscales_facturas.php';$migration($db);
    if(!$db->query('SELECT id FROM business_company WHERE id=1')->fetchColumn()){$db->exec("INSERT INTO business_company(id,name) VALUES(1,'Empresa inicial de prueba')");companySeedDefaults($db,1);}
    $password=bin2hex(random_bytes(12));$login='contab.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);
    $actor=createFirstAdministrator($db,['name'=>'Contabilidad','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$actor]);
    $tag=bin2hex(random_bytes(3));$today=new DateTimeImmutable('now',new DateTimeZone('America/Caracas'));
    $day=static fn(int $offset): string=>$today->modify(($offset>=0?'+':'').$offset.' days')->format('Y-m-d');

    $db->exec('SET @nexo_company_id=1');
    $types=array_flip($db->query('SELECT id,system_key FROM contact_types WHERE system_key IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR));
    $docJ=(int)$db->query("SELECT id FROM contact_document_types WHERE code='J'")->fetchColumn();
    $contact=static function(string $name,string $role,string $tax)use($db,$types,$docJ): int {$db->prepare('INSERT INTO contacts(name,type_id,tax_id,document_type_id) VALUES(?,?,?,?)')->execute([$name,$types[$role],$tax,$docJ?:null]);return (int)$db->lastInsertId();};
    $client=$contact('Cliente '.$tag,'client','123456789');$supplier=$contact('Proveedor '.$tag,'supplier','987654321');
    $db->prepare("INSERT INTO inventory_products(name,sale_price,product_type) VALUES(?,1,'service')")->execute(['Servicio '.$tag]);$product=(int)$db->lastInsertId();
    /** Documento registrado con líneas [base, alícuota]; los importes se calculan. */
    $document=static function(string $type,int $contact,string $date,string $currency,array $lines,array $extra=[])use($db,$product): int {
        $base='0.00';$tax='0.00';foreach($lines as [$b,$r]){$base=bcadd($base,$b,2);$tax=bcadd($tax,bcdiv(bcmul($b,$r,4),'100',2),2);}
        $data=['invoice_type'=>$type,'contact_id'=>$contact,'invoice_address'=>'','invoice_date'=>$date,'base_amount'=>$base,'tax_amount'=>$tax,'total_amount'=>bcadd($base,$tax,2),
            'status'=>'posted','currency_code'=>$currency,'currency_primary_code'=>'USD','currency_alternate_code'=>'VES','exchange_rate'=>'40.00'];$data=array_merge($data,$extra);
        $db->prepare('INSERT INTO accounting_invoices('.implode(',',array_keys($data)).') VALUES('.implode(',',array_fill(0,count($data),'?')).')')->execute(array_values($data));
        $id=(int)$db->lastInsertId();$db->prepare('UPDATE accounting_invoices SET name=? WHERE id=?')->execute([($type==='customer'?'FC':'FP').$id,$id]);
        foreach($lines as $n=>[$b,$r]){$t=bcdiv(bcmul($b,$r,4),'100',2);
            $db->prepare('INSERT INTO accounting_invoice_lines(invoice_id,position,product_id,product_name,quantity,unit_price,tax_rate,base_amount,tax_amount,total_amount) VALUES(?,?,?,?,1,?,?,?,?,?)')
                ->execute([$id,$n,$product,'Servicio',$b,$r,$b,$t,bcadd($b,$t,2)]);}
        return $id;
    };
    // Ventas: A (USD) 100 al 16 % + 50 exento; B (VES) 1000 al 8 %; nota de crédito de 50 exento sobre A; una anulada; una fuera del período.
    $a=$document('customer',$client,$day(-10),'USD',[['100.00','16.00'],['50.00','0.00']],['control_number'=>'00-'.$tag.'1','due_date'=>$day(-45)]);
    $b=$document('customer',$client,$day(-5),'VES',[['1000.00','8.00']],['control_number'=>'00-'.$tag.'2','due_date'=>$day(20)]);
    $nc=$document('customer',$client,$day(-2),'USD',[['50.00','0.00']],['control_number'=>'00-'.$tag.'3','document_type'=>'credit','reversal_of_id'=>$a]);
    $document('customer',$client,$day(-4),'USD',[['70.00','16.00']],['control_number'=>'00-'.$tag.'4','status'=>'cancel']);
    $document('customer',$client,$day(-3),'USD',[['999.00','16.00']],['status'=>'draft']);
    $document('customer',$client,$day(-90),'USD',[['5.00','16.00']],['control_number'=>'00-'.$tag.'0']);
    // Compras: F (USD) 200 al 16 % con datos del proveedor; G (VES) 500 exento sin datos.
    $f=$document('supplier',$supplier,$day(-8),'USD',[['200.00','16.00']],['supplier_invoice_number'=>'P-'.$tag,'supplier_control_number'=>'PC-'.$tag,'supplier_invoice_date'=>$day(-12),'due_date'=>$day(-1)]);
    $g=$document('supplier',$supplier,$day(-6),'VES',[['500.00','0.00']]);
    // Pago confirmado de 60 aplicado a A.
    $db->prepare("INSERT INTO accounting_invoice_payments(invoice_id,amount,payment_date,reference,status) VALUES(?,'60.00',?,?,'settled')")->execute([$a,$day(-1),'REF-'.$tag]);
    // Tesorería: caja USD con movimientos antes y durante el período.
    $db->prepare("INSERT INTO accounting_payment_accounts(name,account_type,currency_code) VALUES(?,'cash','USD')")->execute(['Caja '.$tag]);$cash=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO accounting_payment_methods(name) VALUES(?)')->execute(['Efectivo '.$tag]);$method=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO accounting_payment_methods(name) VALUES(?)')->execute(['Zelle '.$tag]);$zelle=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO accounting_cash_concepts(name,direction) VALUES(?,'inbound')")->execute(['Cobros '.$tag]);$income=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO accounting_cash_concepts(name,direction) VALUES(?,'outbound')")->execute(['Alquiler '.$tag]);$rent=(int)$db->lastInsertId();
    $entry=static function(string $date,string $amount,string $category,?int $method=null,?int $concept=null)use($db,$cash): void {
        $db->prepare("INSERT INTO accounting_treasury_entries(account_id,currency_code,movement_date,amount,category,method_id,concept_id) VALUES(?,'USD',?,?,?,?,?)")->execute([$cash,$date,$amount,$category,$method,$concept]);
    };
    $entry($day(-40),'10.00','movement',$method,$income);$entry($day(-20),'100.00','opening');
    $entry($day(-3),'-30.00','movement',$zelle,$rent);$entry($day(-1),'60.00','payment',$method,$income);

    $cookie=$cookies[]=tempnam(sys_get_temp_dir(),'reports-acc-');
    [, $html]=authTestRequest($s,'/login.php',$cookie);raCheck(authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password])[0]===303,'No inició sesión.');
    $base='/modules/contabilidad/reportes.php';
    $run=static function(string $report,array $filters,string $format='html',?string $who=null)use($s,&$cookie,$base,$day): array {
        return authTestRequest($s,$base.'?'.http_build_query(['report'=>$report,'run'=>'1','format'=>$format]+$filters+['from'=>$day(-30),'to'=>$day(0)]),$who??$cookie);
    };

    // 1. Catálogo y menú.
    [$code,$html]=authTestRequest($s,$base,$cookie);
    raCheck($code===200,'El catálogo de Contabilidad no abrió.');
    foreach(['Libro de ventas','Libro de compras','Resumen de IVA','Cuentas por cobrar por antigüedad','Cuentas por pagar por antigüedad','Estado de cuenta de cliente','Estado de cuenta de proveedor','Libro de caja y bancos','Cobros y pagos por medio de pago','Ingresos y egresos por concepto'] as $title)
        raCheck(str_contains($html,'>'.$title.'</span>'),'Falta la tarjeta '.$title.'.');
    raCheck(substr_count($html,'data-report-open')===13&&str_contains($html,'>Reportes <span')&&str_contains($html,'href="reportes.php" aria-current="page"'),'El menú Reportes de Contabilidad no está activo.');
    raCheck(str_contains($html,'name="currency"')&&str_contains($html,'<option value="VES" selected'),'El libro no propone la moneda alterna.');

    // 2. Libro de ventas en VES: cada documento con su tasa (40).
    [$code,$html]=$run('sales_book',['currency'=>'VES']);
    raCheck($code===200,'El libro de ventas no se generó: '.raText($html));
    $rowA=(string)raRow($html,'FC'.$a);
    raCheck(str_contains($rowA,'J-123456789')&&str_contains($rowA,'00-'.$tag.'1')&&str_contains($rowA,'6.640,00')&&str_contains($rowA,'2.000,00')&&str_contains($rowA,'4.000,00')&&str_contains($rowA,'16 %')&&str_contains($rowA,'640,00'),'La factura A del libro de ventas es incorrecta: '.$rowA);
    $rowB=(string)raRow($html,'FC'.$b);raCheck(str_contains($rowB,'1.080,00')&&str_contains($rowB,'8 %')&&str_contains($rowB,'80,00'),'La factura en bolívares no se conservó: '.$rowB);
    $rowNc=(string)raRow($html,'FC'.$nc);raCheck(str_contains($rowNc,'Nota de crédito')&&str_contains($rowNc,'00-'.$tag.'1')&&str_contains($rowNc,'-2.000,00'),'La nota de crédito no resta: '.$rowNc);
    raCheck(str_contains((string)raRow($html,'00-'.$tag.'4'),'Anulada'),'La factura anulada no aparece como Anulada.');
    raCheck(!str_contains($html,'999,00')&&!str_contains($html,'00-'.$tag.'0'),'El libro incluye borradores o documentos fuera del período.');
    $foot=raFoot($html);raCheck(str_contains($foot,'5.720,00')&&str_contains($foot,'5.000,00')&&str_contains($foot,'720,00'),'Totales del libro de ventas incorrectos: '.$foot);
    raCheck(raSummary($html,'Alícuota 16 %','Base 4.000,00 · IVA 640,00 VES')&&raSummary($html,'Alícuota 8 %','Base 1.000,00 · IVA 80,00 VES'),'El resumen por alícuota del libro de ventas es incorrecto.');
    [, $html]=$run('sales_book',['currency'=>'USD']);
    raCheck(str_contains((string)raRow($html,'FC'.$a),'166,00')&&str_contains((string)raRow($html,'FC'.$b),'27,00'),'El libro en USD no convierte con la tasa del documento.');

    // 3. Libro de compras.
    [, $html]=$run('purchase_book',['currency'=>'VES']);
    $rowF=(string)raRow($html,'FP'.$f);
    raCheck(str_contains($rowF,'P-'.$tag)&&str_contains($rowF,'PC-'.$tag)&&str_contains($rowF,reportDisplay($day(-12)))&&str_contains($rowF,'9.280,00')&&str_contains($rowF,'1.280,00'),'La factura de proveedor del libro es incorrecta: '.$rowF);
    raCheck(str_contains((string)raRow($html,'FP'.$g),'500,00')&&str_contains(raText($html),'1 documento(s) no tienen completo el número de factura'),'El libro de compras no advierte los datos faltantes.');

    // 4. Resumen de IVA: débito 720, crédito 1.280 → excedente 560.
    [, $html]=$run('vat_summary',['currency'=>'VES']);
    raCheck(raSummary($html,'Débito fiscal','720,00')&&raSummary($html,'Crédito fiscal','1.280,00')&&raSummary($html,'Excedente de crédito fiscal','560,00'),'El resumen de IVA es incorrecto: '.raText($html));
    raCheck(str_contains((string)raRow($html,'16 %'),'-640,00'),'La diferencia por alícuota es incorrecta.');

    // 5. Cuentas por cobrar: A debe 166 − 50 − 60 = 56, vencida hace 45 días.
    [, $html]=$run('receivables',['currency'=>'USD','group'=>'invoice']);
    $row=(string)raRow($html,'FC'.$a);raCheck(str_contains($row,'45')&&preg_match('/\|\s*0,00\s*\|\s*0,00\s*\|\s*56,00\s*\|\s*0,00\s*\|\s*0,00\s*\|\s*56,00/',$row)===1,'La antigüedad de la factura A es incorrecta: '.$row);
    raCheck(!str_contains($html,'FC'.$b),'Una factura en VES apareció en el reporte en USD.');
    [, $html]=$run('receivables',['currency'=>'USD','group'=>'contact']);// La factura antigua (5,80, sin vencimiento: cuenta desde su fecha) también se debe: más de 90 días.
    $row=(string)raRow($html,'Cliente '.$tag);raCheck(str_contains($row,'| 2 |')&&str_contains($row,'56,00')&&str_contains($row,'5,80')&&str_contains($row,'61,80')&&raSummary($html,'Vencido','61,80'),'El total por cliente es incorrecto: '.$row);
    [, $html]=$run('payables',['currency'=>'USD','group'=>'invoice']);raCheck(str_contains((string)raRow($html,'FP'.$f),'232,00')&&str_contains((string)raRow($html,'FP'.$f),'P-'.$tag),'Cuentas por pagar incorrectas.');

    // 6. Estado de cuenta del cliente.
    [, $html]=$run('customer_statement',['currency'=>'USD','contact_id'=>(string)$client]);
    // La factura antigua de 5,80 forma el saldo inicial.
    raCheck(raSummary($html,'Saldo inicial','5,80')&&raSummary($html,'Cargos del período','166,00')&&raSummary($html,'Abonos del período','110,00')&&raSummary($html,'Saldo final','61,80'),'Estado de cuenta incorrecto: '.raText($html));
    raCheck(str_contains((string)raRow($html,'REF-'.$tag),'Pago'),'El pago no aparece en el estado de cuenta.');
    [, $html]=$run('customer_statement',['currency'=>'USD','contact_id'=>(string)$client,'from'=>$day(-3)]);
    raCheck(raSummary($html,'Saldo inicial','171,80')&&raSummary($html,'Saldo final','61,80'),'El saldo inicial del estado de cuenta es incorrecto.');
    [$code,$html]=$run('customer_statement',['currency'=>'USD']);raCheck($code===200&&str_contains($html,'Selecciona cliente')&&str_contains($html,'data-report-reopen'),'El estado de cuenta no exige el cliente.');
    [, $html]=$run('supplier_statement',['currency'=>'VES','contact_id'=>(string)$supplier]);raCheck(raSummary($html,'Saldo final','500,00'),'Estado de cuenta del proveedor incorrecto.');

    // 7. Libro de caja: inicial 10 + saldo inicial 100 = 110; −30 y +60 → 140.
    [, $html]=$run('cash_book',['account_id'=>(string)$cash,'currency'=>'VES','from'=>$day(-20)]);
    raCheck(raSummary($html,'Moneda','USD')&&raSummary($html,'Saldo inicial','110,00')&&raSummary($html,'Entradas','60,00')&&raSummary($html,'Salidas','30,00')&&raSummary($html,'Saldo final','140,00'),'Libro de caja incorrecto: '.raText($html));
    raCheck(str_contains((string)raRow($html,'Alquiler '.$tag),'80,00')&&str_contains(raText($html),'La cuenta maneja solo USD'),'El saldo acumulado del libro de caja es incorrecto.');

    // 8. Medios de pago y conceptos.
    [, $html]=$run('payment_methods',['currency'=>'USD','direction'=>'all','group'=>'method']);
    raCheck(str_contains((string)raRow($html,'Efectivo '.$tag),'60,00')&&str_contains((string)raRow($html,'Zelle '.$tag),'30,00')&&!str_contains($html,'100,00'),'Cobros por medio de pago incorrectos: '.raText($html));
    [, $html]=$run('payment_methods',['currency'=>'USD','direction'=>'outbound','group'=>'both']);
    raCheck(!str_contains($html,'Efectivo '.$tag)&&str_contains((string)raRow($html,'Zelle '.$tag),'Caja '.$tag),'El filtro de salidas no funciona.');
    [, $html]=$run('concepts',['currency'=>'USD','account_id'=>'']);
    raCheck(str_contains((string)raRow($html,'Cobros '.$tag),'60,00')&&str_contains((string)raRow($html,'Alquiler '.$tag),'-30,00')&&raSummary($html,'Diferencia','30,00'),'Ingresos y egresos por concepto incorrectos.');

    // 9. Excel y PDF.
    [$code,$body,,$headers]=$run('sales_book',['currency'=>'VES'],'xlsx');
    raCheck($code===200&&str_starts_with($body,'PK')&&preg_grep('/filename="libro-de-ventas-\d{4}-\d{2}-\d{2}\.xlsx"/',$headers),'El Excel del libro de ventas no se generó.');
    $zip=tempnam(sys_get_temp_dir(),'xlsx');file_put_contents($zip,$body);$archive=new ZipArchive();$archive->open($zip);$sheet=$archive->getFromName('xl/worksheets/sheet1.xml');$archive->close();unlink($zip);
    raCheck(str_contains($sheet,'N.º de control')&&str_contains($sheet,'<v>6640</v>'),'El Excel no contiene los importes del libro.');
    [$code,$body]=$run('purchase_book',['currency'=>'VES'],'pdf');raCheck($code===200&&str_starts_with($body,'%PDF'),'El PDF del libro de compras no se generó.');

    // 10. Permisos: el grupo Compras solo ve los reportes de proveedores.
    $limited='compras.'.bin2hex(random_bytes(4));
    $limitedId=saveAuthUser($db,['name'=>'Compras','login'=>$limited,'email'=>'','active'=>'1','groups'=>[(int)$db->query("SELECT id FROM access_groups WHERE system_key='purchases'")->fetchColumn()],'password'=>$password,'password_confirmation'=>$password],null,null,$actor,bin2hex(random_bytes(32)));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$limitedId]);
    $db->prepare('INSERT IGNORE INTO company_user_access(user_id,company_id) VALUES(?,1)')->execute([$limitedId]);
    $other=$cookies[]=tempnam(sys_get_temp_dir(),'reports-acc-limited-');
    [, $html]=authTestRequest($s,'/login.php',$other);authTestRequest($s,'/login.php',$other,['csrf'=>authTestToken($html),'login'=>$limited,'password'=>$password]);
    [$code,$html]=authTestRequest($s,$base,$other);
    raCheck($code===200&&str_contains($html,'>Libro de compras</span>')&&str_contains($html,'>Cuentas por pagar por antigüedad</span>')&&!str_contains($html,'>Libro de ventas</span>')&&!str_contains($html,'>Resumen de IVA</span>')&&!str_contains($html,'>Libro de caja y bancos</span>'),'El grupo Compras ve reportes sin permiso.');
    raCheck($run('sales_book',['currency'=>'VES'],'html',$other)[0]===403&&$run('vat_summary',['currency'=>'VES'],'html',$other)[0]===403,'El grupo Compras pudo abrir el libro de ventas.');
    raCheck(!str_contains($run('supplier_statement',['currency'=>'USD','contact_id'=>(string)$supplier],'html',$other)[1],'Cliente '.$tag),'El estado de cuenta mostró datos de clientes.');

    echo "PASS reports-accounting\n";
} finally {
    foreach($cookies as $cookie)@unlink($cookie);
    stopAuthTestServer($s);
}
function reportDisplay(string $date): string { return implode('/',array_reverse(explode('-',$date))); }
