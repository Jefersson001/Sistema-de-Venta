<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/company-repository.php';

function fdCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function fdText(string $html): string {return html_entity_decode(preg_replace('/\s+/u',' ',strip_tags(preg_replace('/<(script|style)\b.*?<\/\1>/is','',$html)??''))??'',ENT_QUOTES|ENT_HTML5,'UTF-8');}

$s=startAuthTestServer();$cookie=null;
try {
    $db=$s['db'];
    // La migración se aplica dos veces: debe ser repetible.
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261212021052_datos_fiscales_facturas.php';$migration($db);$migration($db);
    if(!$db->query('SELECT id FROM business_company WHERE id=1')->fetchColumn()){$db->exec("INSERT INTO business_company(id,name) VALUES(1,'Empresa inicial de prueba')");companySeedDefaults($db,1);}
    $password=bin2hex(random_bytes(12));$login='fiscal.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);
    $actor=createFirstAdministrator($db,['name'=>'Fiscal','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$actor]);
    $second=createBusinessCompany($db,['name'=>'Sucursal Fiscal'],$actor);
    $db->prepare('INSERT IGNORE INTO company_user_access(user_id,company_id) VALUES(?,?)')->execute([$actor,1]);
    $tag=bin2hex(random_bytes(3));$today=(new DateTimeImmutable('now',new DateTimeZone('America/Caracas')))->format('Y-m-d');

    $db->exec('SET @nexo_company_id=1');
    $usd=(int)$db->query("SELECT id FROM accounting_currencies WHERE code='USD' AND company_id=1")->fetchColumn();
    $ves=(int)$db->query("SELECT id FROM accounting_currencies WHERE code='VES' AND company_id=1")->fetchColumn();
    fdCheck($usd>0&&$ves>0,'Faltan las monedas USD y VES.');
    $db->prepare("INSERT IGNORE INTO accounting_currency_rates(currency_id,base_currency_id,rate_date,rate) VALUES(?,?,?,'40.00')")->execute([$ves,$usd,$today]);
    $types=array_flip($db->query('SELECT id,system_key FROM contact_types WHERE system_key IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR));
    $contact=static function(string $name,string $role)use($db,$types): int {$db->prepare('INSERT INTO contacts(name,type_id) VALUES(?,?)')->execute([$name,$types[$role]]);return (int)$db->lastInsertId();};
    $client=$contact('Cliente '.$tag,'client');$supplier=$contact('Proveedor '.$tag,'supplier');
    $invoice=static function(string $type,int $contact,string $status='draft',?string $control=null)use($db,$today): int {
        $db->prepare("INSERT INTO accounting_invoices(invoice_type,contact_id,invoice_address,invoice_date,base_amount,tax_amount,total_amount,status,control_number) VALUES(?,?,'',?,100,16,116,?,?)")
            ->execute([$type,$contact,$today,$status,$control]);
        $id=(int)$db->lastInsertId();$db->prepare('UPDATE accounting_invoices SET name=? WHERE id=?')->execute([($type==='customer'?'FC':'FP').$id,$id]);return $id;
    };
    $row=static function(int $id)use($db): array {$q=$db->prepare('SELECT * FROM accounting_invoices WHERE id=?');$q->execute([$id]);return $q->fetch();};

    $cookie=tempnam(sys_get_temp_dir(),'fiscal-');
    [, $html]=authTestRequest($s,'/login.php',$cookie);fdCheck(authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password])[0]===303,'No inició sesión.');

    // Configuración de la numeración.
    [$code,$html]=authTestRequest($s,'/modules/contabilidad/configuracion.php',$cookie);
    fdCheck($code===200&&str_contains($html,'section=fiscal')&&str_contains(fdText($html),'Numeración fiscal'),'La configuración no ofrece la numeración fiscal.');
    $config='/modules/contabilidad/configuracion.php?section=fiscal';
    [$code,$html]=authTestRequest($s,$config,$cookie);
    fdCheck($code===200&&str_contains(fdText($html),'00-00000001'),'La numeración inicial no es 00-00000001.');
    $token=authTestToken($html);
    $bad=authTestRequest($s,$config,$cookie,['csrf'=>$token,'action'=>'save_fiscal_numbering','version'=>'0','control_prefix'=>'A B','control_next'=>'0','control_digits'=>'3']);
    fdCheck($bad[0]===200&&str_contains($bad[1],'La serie admite')&&str_contains($bad[1],'mayor o igual a 1')&&str_contains($bad[1],'entre 4 y 12'),'No se validó la numeración.');
    fdCheck(authTestRequest($s,$config,$cookie,['csrf'=>$token,'action'=>'save_fiscal_numbering','version'=>'0','control_prefix'=>'A-','control_next'=>'5','control_digits'=>'6'])[0]===303,'No se guardó la numeración.');
    [, $html]=authTestRequest($s,$config,$cookie);fdCheck(str_contains(fdText($html),'A-000005'),'La vista previa no muestra A-000005.');
    $stale=authTestRequest($s,$config,$cookie,['csrf'=>$token,'action'=>'save_fiscal_numbering','version'=>'0','control_prefix'=>'A-','control_next'=>'9','control_digits'=>'6']);
    fdCheck($stale[0]===200&&str_contains($stale[1],'cambió en otra ventana'),'Se aceptó una versión anterior de la numeración.');

    // Factura de cliente: el número se asigna al registrar.
    $first=$invoice('customer',$client);$path='/modules/contabilidad/index.php?type=customer&id='.$first;
    [$code,$html]=authTestRequest($s,$path,$cookie);
    fdCheck($code===200&&str_contains($html,'data-invoice-control-number')&&str_contains($html,'Se asigna al registrar'),'La factura en borrador no anuncia el número de control.');
    $token=authTestToken($html);
    fdCheck(authTestRequest($s,$path,$cookie,['csrf'=>$token,'action'=>'save_invoice','version'=>'1','invoice_date'=>$today,'due_date'=>''])[0]===303,'No se guardó el borrador.');
    fdCheck($row($first)['control_number']===null,'Guardar el borrador no debe asignar número de control.');
    $response=authTestRequest($s,$path,$cookie,['csrf'=>$token,'action'=>'confirm_invoice','version'=>'2','invoice_date'=>$today,'due_date'=>'']);
    fdCheck($response[0]===303,'No se registró la factura de cliente: '.fdText($response[1]));
    fdCheck($row($first)['control_number']==='A-000005','La factura no recibió A-000005: '.var_export($row($first)['control_number'],true));
    [, $html]=authTestRequest($s,$path,$cookie);fdCheck(str_contains($html,'value="A-000005"'),'La factura no muestra su número de control.');
    // Un número ya ocupado se salta; nunca se duplica.
    $invoice('customer',$client,'posted','A-000006');
    $next=$invoice('customer',$client);$path='/modules/contabilidad/index.php?type=customer&id='.$next;
    [, $html]=authTestRequest($s,$path,$cookie);
    fdCheck(authTestRequest($s,$path,$cookie,['csrf'=>authTestToken($html),'action'=>'confirm_invoice','version'=>'1','invoice_date'=>$today,'due_date'=>''])[0]===303,'No se registró la segunda factura.');
    fdCheck($row($next)['control_number']==='A-000007','El número ocupado no se saltó.');
    [, $html]=authTestRequest($s,$config,$cookie);fdCheck(str_contains(fdText($html),'A-000008')&&str_contains(fdText($html),'A-000007 · FC'.$next),'La configuración no muestra el próximo y el último número.');
    $used=authTestRequest($s,$config,$cookie,['csrf'=>authTestToken($html),'action'=>'save_fiscal_numbering','version'=>authTestToken($html,'version'),'control_prefix'=>'A-','control_next'=>'5','control_digits'=>'6']);
    fdCheck($used[0]===200&&str_contains($used[1],'ya fue asignado'),'Se aceptó un próximo número ya asignado.');
    [, $list]=authTestRequest($s,'/modules/contabilidad/index.php?type=customer&q=A-000007',$cookie);
    fdCheck(str_contains($list,'FC'.$next)&&!str_contains($list,'FC'.$first.'<'),'La búsqueda por número de control no funciona.');

    // Factura de proveedor: datos del documento recibido.
    $bill=$invoice('supplier',$supplier);$path='/modules/contabilidad/index.php?type=supplier&id='.$bill;
    [$code,$html]=authTestRequest($s,$path,$cookie);
    fdCheck($code===200&&str_contains($html,'name="supplier_invoice_number"')&&str_contains($html,'form="invoice-details"')&&!str_contains($html,'data-invoice-control-number'),'La factura de proveedor no ofrece sus datos fiscales.');
    $token=authTestToken($html);
    $invalid=authTestRequest($s,$path,$cookie,['csrf'=>$token,'action'=>'save_invoice','version'=>'1','invoice_date'=>$today,'due_date'=>'','supplier_invoice_number'=>'F-'.$tag,'supplier_control_number'=>'','supplier_invoice_date'=>'2026-02-31']);
    fdCheck($invalid[0]===200&&str_contains($invalid[1],'fecha válida para la factura del proveedor')&&$row($bill)['supplier_invoice_number']===null,'No se rechazó la fecha inválida del proveedor.');
    fdCheck(authTestRequest($s,$path,$cookie,['csrf'=>$token,'action'=>'save_invoice','version'=>'1','invoice_date'=>$today,'due_date'=>'','supplier_invoice_number'=>'F-'.$tag,'supplier_control_number'=>'00-77','supplier_invoice_date'=>$today])[0]===303,'No se guardaron los datos del proveedor.');
    $saved=$row($bill);fdCheck($saved['supplier_invoice_number']==='F-'.$tag&&$saved['supplier_control_number']==='00-77'&&$saved['supplier_invoice_date']===$today,'Los datos del proveedor no se conservaron.');
    // Guardar sin enviar los campos (formularios anteriores) no los borra.
    fdCheck(authTestRequest($s,$path,$cookie,['csrf'=>$token,'action'=>'save_invoice','version'=>'2','invoice_date'=>$today,'due_date'=>''])[0]===303,'No se guardó sin los campos fiscales.');
    fdCheck($row($bill)['supplier_invoice_number']==='F-'.$tag,'Guardar sin los campos borró el número del proveedor.');
    fdCheck(authTestRequest($s,$path,$cookie,['csrf'=>$token,'action'=>'confirm_invoice','version'=>'3','invoice_date'=>$today,'due_date'=>''])[0]===303,'No se registró la factura de proveedor.');
    fdCheck($row($bill)['status']==='posted'&&$row($bill)['control_number']===null,'La factura de proveedor no debe usar la numeración propia.');
    // Duplicado del mismo proveedor.
    $other=$invoice('supplier',$supplier);$otherPath='/modules/contabilidad/index.php?type=supplier&id='.$other;
    [, $html]=authTestRequest($s,$otherPath,$cookie);
    $duplicate=authTestRequest($s,$otherPath,$cookie,['csrf'=>authTestToken($html),'action'=>'save_invoice','version'=>'1','invoice_date'=>$today,'due_date'=>'','supplier_invoice_number'=>'F-'.$tag,'supplier_control_number'=>'','supplier_invoice_date'=>'']);
    fdCheck($duplicate[0]===200&&str_contains($duplicate[1],'ya tiene el documento F-'.$tag.' registrado en FP'.$bill),'Se aceptó un número de proveedor duplicado.');
    // Registrada: los datos del proveedor siguen siendo editables con su propio formulario.
    [, $html]=authTestRequest($s,$path,$cookie);
    fdCheck(str_contains($html,'id="supplier-fiscal"')&&str_contains($html,'value="save_supplier_fiscal"'),'La factura registrada no permite completar los datos del proveedor.');
    $version=(int)$row($bill)['version'];
    fdCheck(authTestRequest($s,$path,$cookie,['csrf'=>authTestToken($html),'action'=>'save_supplier_fiscal','version'=>(string)$version,'supplier_invoice_number'=>'F-'.$tag,'supplier_control_number'=>'00-78','supplier_invoice_date'=>$today])[0]===303,'No se corrigieron los datos del proveedor.');
    fdCheck($row($bill)['supplier_control_number']==='00-78'&&$row($bill)['status']==='posted','La corrección del proveedor no se guardó.');
    $stale=authTestRequest($s,$path,$cookie,['csrf'=>authTestToken($html),'action'=>'save_supplier_fiscal','version'=>(string)$version,'supplier_invoice_number'=>'X','supplier_control_number'=>'','supplier_invoice_date'=>'']);
    fdCheck($stale[0]===200&&str_contains($stale[1],'cambió en otra ventana'),'Se aceptó una versión anterior de la factura de proveedor.');
    $wrong=authTestRequest($s,'/modules/contabilidad/index.php?type=customer&id='.$first,$cookie,['csrf'=>authTestToken($html),'action'=>'save_supplier_fiscal','version'=>(string)$row($first)['version'],'supplier_invoice_number'=>'X']);
    fdCheck($wrong[0]===200&&str_contains($wrong[1],'no admite datos del proveedor'),'Una factura de cliente aceptó datos del proveedor.');
    [, $list]=authTestRequest($s,'/modules/contabilidad/index.php?type=supplier&q=F-'.$tag,$cookie);fdCheck(str_contains($list,'FP'.$bill),'La búsqueda por número del proveedor no funciona.');

    // Cada empresa tiene su propia serie.
    $db->exec('SET @nexo_company_id='.$second);
    $foreignClient=$contact('Cliente ajeno '.$tag,'client');$foreign=$invoice('customer',$foreignClient,'posted');
    require_once dirname(__DIR__).'/php/fiscal-numbers.php';
    $db->beginTransaction();invoiceAssignControlNumber($db,$foreign);$db->commit();
    fdCheck($row($foreign)['control_number']==='00-00000001','La segunda empresa no comenzó su propia serie.');
    $db->beginTransaction();invoiceAssignControlNumber($db,$foreign);$db->commit();
    fdCheck($row($foreign)['control_number']==='00-00000001'&&(int)$db->query('SELECT control_next FROM accounting_fiscal_settings WHERE company_id='.$second)->fetchColumn()===2,'Repetir la asignación cambió el número.');
    $db->exec('SET @nexo_company_id=1');
    fdCheck((int)$db->query('SELECT control_next FROM accounting_fiscal_settings WHERE company_id=1')->fetchColumn()===8,'La serie de la empresa 1 cambió por otra empresa.');
    echo "PASS fiscal data\n";
} finally {
    if($cookie&&is_file($cookie))unlink($cookie);
    stopAuthTestServer($s);
}
