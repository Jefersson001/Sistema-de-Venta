<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/company-repository.php';
require_once dirname(__DIR__).'/php/payments-repository.php';
require_once dirname(__DIR__).'/php/treasury-repository.php';

function whCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function whText(string $html): string {return html_entity_decode(preg_replace('/\s+/u',' ',strip_tags(preg_replace('/<(script|style)\b.*?<\/\1>/is','',$html)??''))??'',ENT_QUOTES|ENT_HTML5,'UTF-8');}
function whRow(string $html,string $needle): string
{
    if(!preg_match_all('/<tr>(.*?)<\/tr>/s',$html,$rows))return '';
    foreach($rows[1] as $row){$text=whText(str_replace(['</td>','</th>'],['</td> | ','</th> | '],$row));if(str_contains($text,$needle))return $text;}
    return '';
}
function whSummary(string $html,string $label,string $value): bool { return (bool)preg_match('/'.preg_quote($label,'/').'\s*'.preg_quote($value,'/').'/u',whText($html)); }

$s=startAuthTestServer();$cookie=null;
try {
    $db=$s['db'];
    // La migración se aplica dos veces más sobre la base copiada: debe ser repetible.
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261212095901_retenciones_igtf_existencia_minima.php';$migration($db);$migration($db);
    if(!$db->query('SELECT id FROM business_company WHERE id=1')->fetchColumn()){$db->exec("INSERT INTO business_company(id,name) VALUES(1,'Empresa inicial de prueba')");companySeedDefaults($db,1);}
    $password=bin2hex(random_bytes(12));$login='reten.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);
    $actor=createFirstAdministrator($db,['name'=>'Retenciones','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$actor]);
    $tag=bin2hex(random_bytes(3));$today=(new DateTimeImmutable('now',new DateTimeZone('America/Caracas')))->format('Y-m-d');$period=substr($today,0,4).substr($today,5,2);

    $db->exec('SET @nexo_company_id=1');
    $types=array_flip($db->query('SELECT id,system_key FROM contact_types WHERE system_key IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR));
    $docJ=(int)$db->query("SELECT id FROM contact_document_types WHERE code='J'")->fetchColumn();
    $contact=static function(string $name,string $role,string $tax)use($db,$types,$docJ): int {$db->prepare('INSERT INTO contacts(name,type_id,tax_id,document_type_id) VALUES(?,?,?,?)')->execute([$name,$types[$role],$tax,$docJ?:null]);return (int)$db->lastInsertId();};
    $client=$contact('Cliente '.$tag,'client','111222333');$supplier=$contact('Proveedor '.$tag,'supplier','444555666');
    $db->prepare("INSERT INTO inventory_products(name,sale_price,product_type) VALUES(?,1,'service')")->execute(['Servicio '.$tag]);$service=(int)$db->lastInsertId();
    $document=static function(string $type,int $contact,string $currency,string $base)use($db,$service,$today): int {
        $tax=bcdiv(bcmul($base,'16',4),'100',2);$total=bcadd($base,$tax,2);
        $db->prepare("INSERT INTO accounting_invoices(invoice_type,contact_id,invoice_address,invoice_date,due_date,base_amount,tax_amount,total_amount,status,currency_code,currency_primary_code,currency_alternate_code,exchange_rate,supplier_invoice_number,supplier_control_number)
            VALUES(?,?,'',?,?,?,?,?,'posted',?,'USD','VES','40.00',?,?)")->execute([$type,$contact,$today,$today,$base,$tax,$total,$currency,$type==='supplier'?'P-1':null,$type==='supplier'?'PC-1':null]);
        $id=(int)$db->lastInsertId();$db->prepare('UPDATE accounting_invoices SET name=?,usd_reference_amount=? WHERE id=?')->execute([($type==='customer'?'FC':'FP').$id,$currency==='VES'?bcdiv($total,'40',2):null,$id]);
        $db->prepare('INSERT INTO accounting_invoice_lines(invoice_id,position,product_id,product_name,quantity,unit_price,tax_rate,base_amount,tax_amount,total_amount) VALUES(?,0,?,?,1,?,16,?,?,?)')->execute([$id,$service,'Servicio',$base,$base,$tax,$total]);
        return $id;
    };
    $bill=$document('supplier',$supplier,'USD','1000.00');$sale=$document('customer',$client,'VES','10000.00');
    $invoice=static function(int $id)use($db): array {$q=$db->prepare('SELECT * FROM accounting_invoices WHERE id=?');$q->execute([$id]);return $q->fetch();};
    $balance=static function(int $id)use($db,$invoice): string {return paymentDebtPosition($db,$invoice($id),invoicePaymentDetails($db,$id))['balance'];};

    $cookie=tempnam(sys_get_temp_dir(),'withholdings-');
    [, $html]=authTestRequest($s,'/login.php',$cookie);whCheck(authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password])[0]===303,'No inició sesión.');

    // 1. Sin agente de retención la factura de proveedor no ofrece comprobantes.
    $billPath='/modules/contabilidad/index.php?type=supplier&id='.$bill;
    [$code,$html]=authTestRequest($s,$billPath,$cookie);
    whCheck($code===200&&str_contains($html,'invoice-withholdings-title')&&str_contains(whText($html),'activa la empresa como agente de retención')&&!str_contains($html,'value="register_withholding"'),'La factura ofrece retenciones sin ser agente.');

    // 2. Configuración: agente de IVA (75 %) e ISLR, IGTF al 3 %.
    $config='/modules/contabilidad/configuracion.php?section=withholding';
    [$code,$html]=authTestRequest($s,$config,$cookie);
    whCheck($code===200&&str_contains(whText($html),'Retenciones e IGTF')&&str_contains($html,'Honorarios'),'La configuración de retenciones no abrió o no sembró los conceptos de ISLR: '.$code.' '.mb_substr(whText($html),0,1500));
    $token=authTestToken($html);preg_match('/name="version" value="(\d+)"/',$html,$m);$version=$m[1]??'0';
    $bad=authTestRequest($s,$config,$cookie,['csrf'=>$token,'action'=>'save_withholding_settings','version'=>$version,'vat_rate'=>'50.00','vat_next'=>'0','islr_next'=>'1','igtf_rate'=>'0']);
    whCheck($bad[0]===200&&str_contains($bad[1],'75 % o 100 %')&&str_contains($bad[1],'entre 1 y 99.999.999')&&str_contains($bad[1],'IGTF debe ser mayor'),'No se validó la configuración de retenciones.');
    whCheck(authTestRequest($s,$config,$cookie,['csrf'=>$token,'action'=>'save_withholding_settings','version'=>$version,'vat_agent'=>'1','vat_rate'=>'75.00','vat_next'=>'7','islr_agent'=>'1','islr_next'=>'1','igtf_enabled'=>'1','igtf_rate'=>'3.00'])[0]===303,'No se guardó la configuración de retenciones.');
    [, $html]=authTestRequest($s,$config,$cookie);whCheck(str_contains(whText($html),$period.'00000007'),'La vista previa del comprobante no es '.$period.'00000007.');
    $concept=(int)$db->query("SELECT id FROM accounting_islr_concepts WHERE company_id=1 AND code='055'")->fetchColumn();whCheck($concept>0,'Falta el concepto 055 de ISLR.');

    // 3. Retención de IVA a proveedor: 75 % de 160 = 120 USD; saldo 1.160 → 1.040.
    [, $html]=authTestRequest($s,$billPath,$cookie);$token=authTestToken($html);
    whCheck(str_contains($html,'value="register_withholding"')&&!str_contains($html,'N.º de comprobante del cliente'),'El formulario de retención del proveedor es incorrecto.');
    $post=static fn(array $data)=>authTestRequest($s,$billPath,$cookie,['csrf'=>$token,'version'=>(string)$invoice($bill)['version']]+$data);
    $early=$post(['action'=>'register_withholding','kind'=>'vat','withholding_date'=>(new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d'),'rate'=>'75.00']);
    whCheck($early[0]===200&&str_contains(whText($early[1]),'anterior'),'Se aceptó una retención anterior a la factura.');
    whCheck($post(['action'=>'register_withholding','kind'=>'vat','withholding_date'=>$today,'rate'=>'75.00'])[0]===303,'No se registró la retención de IVA.');
    $vat=$db->query("SELECT * FROM accounting_withholdings WHERE invoice_id=$bill AND kind='vat'")->fetch();
    whCheck($vat&&$vat['number']===$period.'00000007'&&$vat['amount']==='120.00'&&$balance($bill)==='1040.00','Retención de IVA incorrecta: '.json_encode($vat).' saldo '.$balance($bill));
    whCheck((int)$db->query("SELECT vat_next FROM accounting_fiscal_settings WHERE company_id=1")->fetchColumn()===8,'No avanzó la numeración de IVA.');
    whCheck((int)$db->query('SELECT COUNT(*) FROM accounting_treasury_entries WHERE payment_id='.(int)$vat['payment_id'])->fetchColumn()===0,'La retención movió la caja.');
    $duplicate=$post(['action'=>'register_withholding','kind'=>'vat','withholding_date'=>$today,'rate'=>'75.00']);
    whCheck($duplicate[0]===200&&!str_contains($duplicate[1],'value="vat"'),'Se ofreció una segunda retención de IVA.');

    // 4. Retención de ISLR: 2 % de 1.000 = 20; saldo 1.020.
    whCheck($post(['action'=>'register_withholding','kind'=>'islr','withholding_date'=>$today,'concept_id'=>(string)$concept,'base_amount'=>''])[0]===303,'No se registró la retención de ISLR.');
    $islr=$db->query("SELECT * FROM accounting_withholdings WHERE invoice_id=$bill AND kind='islr'")->fetch();
    whCheck($islr&&$islr['amount']==='20.00'&&$islr['number']===$period.'00000001'&&$balance($bill)==='1020.00','Retención de ISLR incorrecta: '.json_encode($islr));

    // 5. El pago interno no se puede revertir ni cancelar desde Pagos.
    $p=loadAccountingPayment($db,(int)$vat['payment_id']);
    try{transitionAccountingPayment($db,(int)$p['id'],(int)$p['version'],'reverse_payment',['reason'=>'x']);throw new RuntimeException('Se revirtió el pago de una retención.');}catch(InvalidArgumentException $e){whCheck(str_contains($e->getMessage(),'retención'),'Mensaje de bloqueo incorrecto: '.$e->getMessage());}
    [$code]=authTestRequest($s,'/modules/contabilidad/configuracion.php?section=accounts&id='.(int)$p['account_id'],$cookie);whCheck($code===404,'Se pudo abrir la cuenta de retenciones.');

    // 6. Comprobante imprimible.
    [$code,$html]=authTestRequest($s,$billPath.'&withholding='.(int)$vat['id'],$cookie);
    whCheck($code===200&&str_contains(whText($html),$period.'00000007')&&str_contains(whText($html),'J-444555666')&&str_contains(whText($html),'120,00'),'El comprobante de retención no se generó correctamente.');

    // 7. Anular la retención de ISLR devuelve el saldo.
    [, $html]=authTestRequest($s,$billPath,$cookie);$token=authTestToken($html);
    whCheck($post(['action'=>'cancel_withholding','withholding_id'=>(string)$islr['id'],'reason'=>''])[0]===200,'Se anuló sin motivo.');
    whCheck($post(['action'=>'cancel_withholding','withholding_id'=>(string)$islr['id'],'reason'=>'Concepto equivocado'])[0]===303,'No se anuló la retención de ISLR.');
    whCheck($balance($bill)==='1040.00'&&$db->query('SELECT status FROM accounting_withholdings WHERE id='.(int)$islr['id'])->fetchColumn()==='cancel','La anulación no devolvió el saldo.');

    // 8. Retención de IVA recibida de un cliente (factura en VES): 100 % de 1.600.
    $salePath='/modules/contabilidad/index.php?type=customer&id='.$sale;
    [, $html]=authTestRequest($s,$salePath,$cookie);$token=authTestToken($html);
    whCheck(str_contains($html,'N.º de comprobante del cliente'),'La factura de cliente no pide el número del comprobante.');
    $missing=authTestRequest($s,$salePath,$cookie,['csrf'=>$token,'version'=>(string)$invoice($sale)['version'],'action'=>'register_withholding','kind'=>'vat','withholding_date'=>$today,'rate'=>'100.00','number'=>'']);
    whCheck($missing[0]===200,'Se aceptó un comprobante de cliente sin número.');
    whCheck(authTestRequest($s,$salePath,$cookie,['csrf'=>$token,'version'=>(string)$invoice($sale)['version'],'action'=>'register_withholding','kind'=>'vat','withholding_date'=>$today,'rate'=>'100.00','number'=>'C-'.$tag])[0]===303,'No se registró la retención del cliente: '.mb_substr(whText(authTestRequest($s,$salePath,$cookie,['csrf'=>$token,'version'=>(string)$invoice($sale)['version'],'action'=>'register_withholding','kind'=>'vat','withholding_date'=>$today,'rate'=>'100.00','number'=>'C-'.$tag])[1]),0,3000));
    whCheck($balance($sale)==='250.00','Saldo de referencia USD de la factura del cliente incorrecto (290 − 40): '.$balance($sale));

    // 9. IGTF: pago a proveedor de 100 USD con IGTF 3 %; en bolívares no aplica.
    $db->prepare("INSERT INTO accounting_payment_accounts(name,account_type,currency_code) VALUES(?,'cash','USD')")->execute(['Caja '.$tag]);$cash=(int)$db->lastInsertId();
    $method=(int)$db->query("SELECT id FROM accounting_payment_methods WHERE system_key='manual'")->fetchColumn();
    $input=['partner_type'=>'supplier','direction'=>'outbound','contact_id'=>$supplier,'amount'=>'100.00','currency_code'=>'USD','exchange_rate'=>'40.00','payment_date'=>$today,'reference'=>'IGTF-'.$tag,'account_id'=>$cash,'method_id'=>$method,'apply_igtf'=>'1'];
    $payment=saveAccountingPayment($db,$input,null,null,bin2hex(random_bytes(16)));$row=loadAccountingPayment($db,$payment);
    whCheck($row['igtf_amount']==='3.00'&&$row['igtf_rate']==='3.00','No se calculó el IGTF: '.json_encode([$row['igtf_amount'],$row['igtf_rate']]));
    transitionAccountingPayment($db,$payment,(int)$row['version'],'post_payment');$row=loadAccountingPayment($db,$payment);transitionAccountingPayment($db,$payment,(int)$row['version'],'settle_payment');
    $entries=$db->query("SELECT e.amount,c.name FROM accounting_treasury_entries e LEFT JOIN accounting_cash_concepts c ON c.id=e.concept_id WHERE e.payment_id=$payment ORDER BY e.id")->fetchAll();
    whCheck(count($entries)===2&&$entries[0]['amount']==='-100.00'&&$entries[1]['amount']==='-3.00'&&$entries[1]['name']==='IGTF pagado','Movimientos del IGTF incorrectos: '.json_encode($entries));
    // Pago con IGTF revertido: ambos movimientos se devuelven con su concepto.
    $again=saveAccountingPayment($db,['amount'=>'50.00','reference'=>'IGTF2-'.$tag]+$input,null,null,bin2hex(random_bytes(16)));$row=loadAccountingPayment($db,$again);
    transitionAccountingPayment($db,$again,(int)$row['version'],'post_payment');$row=loadAccountingPayment($db,$again);transitionAccountingPayment($db,$again,(int)$row['version'],'settle_payment');
    $row=loadAccountingPayment($db,$again);transitionAccountingPayment($db,$again,(int)$row['version'],'reverse_payment',['reason'=>'Error','movement_date'=>$today]);
    $back=$db->query("SELECT e.amount,e.cash_role,c.name FROM accounting_treasury_entries e JOIN accounting_treasury_documents d ON d.id=e.document_id LEFT JOIN accounting_cash_concepts c ON c.id=e.concept_id WHERE d.payment_id=$again ORDER BY e.id")->fetchAll();
    whCheck(count($back)===2&&$back[0]['amount']==='50.00'&&$back[1]['amount']==='1.50'&&$back[1]['cash_role']==='igtf_reversed'&&$back[1]['name']==='IGTF pagado','Reversión del IGTF incorrecta: '.json_encode($back));
    $db->prepare("INSERT INTO accounting_payment_accounts(name,account_type) VALUES(?,'bank')")->execute(['Banco '.$tag]);$bank=(int)$db->lastInsertId();
    $ves=saveAccountingPayment($db,['currency_code'=>'VES','amount'=>'400.00','account_id'=>$bank]+$input,null,null,bin2hex(random_bytes(16)));whCheck(loadAccountingPayment($db,$ves)['igtf_amount']===null,'Se cobró IGTF a un pago en bolívares.');

    // 10. Reportes.
    $run=static fn(string $report,array $filters)=>authTestRequest($s,'/modules/contabilidad/reportes.php?'.http_build_query(['report'=>$report,'run'=>'1','format'=>'html','from'=>$today,'to'=>$today]+$filters),$cookie);
    [$code,$html]=$run('vat_withholdings',['side'=>'supplier','currency'=>'VES']);
    $line=whRow($html,$period.'00000007');whCheck($code===200&&str_contains($line,'J-444555666')&&str_contains($line,'P-1')&&str_contains($line,'6.400,00')&&str_contains($line,'75 %')&&str_contains($line,'4.800,00'),'Reporte de retenciones de IVA incorrecto: '.$line);
    [, $html]=$run('vat_withholdings',['side'=>'customer','currency'=>'VES']);whCheck(str_contains(whRow($html,'C-'.$tag),'1.600,00')&&!str_contains($html,$period.'00000007'),'Reporte de retenciones recibidas incorrecto.');
    [, $html]=$run('islr_withholdings',['side'=>'supplier','currency'=>'USD']);whCheck(!str_contains($html,$period.'00000001')&&whSummary($html,'Comprobantes','0'),'El reporte de ISLR incluyó una retención anulada.');
    [, $html]=$run('purchase_book',['currency'=>'VES']);$line=whRow($html,'FP'.$bill);whCheck(str_contains($line,'4.800,00')&&str_contains($line,$period.'00000007'),'El libro de compras no muestra la retención: '.$line);
    [, $html]=$run('sales_book',['currency'=>'VES']);$line=whRow($html,'FC'.$sale);whCheck(str_contains($line,'1.600,00 | C-'.$tag),'El libro de ventas no muestra la retención: '.$line);
    [, $html]=$run('vat_summary',['currency'=>'VES']);
    whCheck(whSummary($html,'IVA retenido por clientes','1.600,00')&&whSummary($html,'Retenciones a proveedores por enterar','4.800,00'),'El resumen de IVA no incluye las retenciones: '.whText($html));
    [, $html]=$run('igtf',['direction'=>'all','currency'=>'USD']);whCheck(str_contains(whRow($html,'IGTF-'.$tag)?:whRow($html,'Proveedor '.$tag),'3,00')&&whSummary($html,'IGTF pagado','3,00'),'Reporte de IGTF incorrecto: '.whText($html));

    // 11. Existencia mínima y reporte de productos bajo mínimo.
    $db->prepare("INSERT INTO inventory_products(name,sale_price,product_type,min_quantity) VALUES(?,1,'goods','10.00')")->execute(['Tornillo '.$tag]);
    [$code,$html]=authTestRequest($s,'/modules/inventario/reportes.php?'.http_build_query(['report'=>'low_stock','run'=>'1','format'=>'html','location'=>'','category_id'=>'']),$cookie);
    $line=whRow($html,'Tornillo '.$tag);whCheck($code===200&&str_contains($line,'10,00')&&str_contains($line,'Sin existencia'),'Reporte de productos bajo mínimo incorrecto: '.$line.' '.mb_substr(whText($html),0,400));

    echo "PASS withholdings: configuración, IVA e ISLR a proveedores y clientes, anulación, bloqueo del pago interno, comprobante, IGTF, libros, resumen de IVA, reportes y existencia mínima.\n";
} finally {
    if($cookie)@unlink($cookie);
    stopAuthTestServer($s);
}
