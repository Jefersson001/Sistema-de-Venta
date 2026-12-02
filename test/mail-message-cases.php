<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$template=companyMailDefaultMessage()."\nTasa del documento: {tasa_factura}\nTasa de hoy: {tasa_actual}";$paymentDetails="Banco de pruebas\nDocumento: QA-000\nTeléfono: +584120000000";
$now=new DateTimeImmutable('now',new DateTimeZone('America/Caracas'));$today=$now->format('Y-m-d');$yesterday=$now->modify('-1 day')->format('Y-m-d');
$currencyIds=[];foreach(['USD','VES'] as $code){$q=$db->prepare('SELECT id FROM accounting_currencies WHERE company_id=1 AND code=?');$q->execute([$code]);$currencyIds[$code]=(int)$q->fetchColumn();if(!$currencyIds[$code])$currencyIds[$code]=$insert('accounting_currencies',['code'=>$code,'name'=>$code,'symbol'=>$code]);}
$db->exec('DELETE FROM accounting_currency_rates WHERE company_id=1');
$insert('accounting_currency_rates',['currency_id'=>$currencyIds['VES'],'base_currency_id'=>$currencyIds['USD'],'rate_date'=>$yesterday,'rate'=>'60.00']);
$todayRate=$insert('accounting_currency_rates',['currency_id'=>$currencyIds['VES'],'base_currency_id'=>$currencyIds['USD'],'rate_date'=>$today,'rate'=>'75.00']);
$insert('accounting_currency_rates',['currency_id'=>$currencyIds['VES'],'base_currency_id'=>$currencyIds['USD'],'rate_date'=>$now->modify('+1 day')->format('Y-m-d'),'rate'=>'999.00']);
$db->prepare('UPDATE accounting_invoices SET exchange_rate=?,exchange_rate_date=?,currency_primary_code=?,currency_alternate_code=? WHERE id=?')->execute(['50.00',$yesterday,'USD','VES',$invoice]);
$db->prepare('UPDATE company_mail_settings SET message_template_invoice=?,payment_details=? WHERE company_id=1')->execute([$template,$paymentDetails]);
$previous=(string)$db->query('SELECT id FROM document_email_log WHERE invoice_id='.$invoice.' ORDER BY id DESC LIMIT 1')->fetchColumn();
$count=count(file($dir.'/outbox'));$messageOnly=array_replace($post,['request_key'=>bin2hex(random_bytes(32)),'documents'=>['message'],'confirm_resend'=>'yes','previous_log_id'=>$previous]);
cmCheck(authTestRequest($s,$url,$cookie,array_replace($messageOnly,['documents'=>[]]))[0]===422&&count(file($dir.'/outbox'))===$count,'Empty content sent.');
$response=authTestRequest($s,$url,$cookie,$messageOnly);cmCheck($response[0]===303,'Message-only send failed: '.mb_substr(strip_tags($response[1]),-900));
$messages=file($dir.'/outbox');$last=json_decode(end($messages),true);$entry=$db->query('SELECT * FROM document_email_log ORDER BY id DESC LIMIT 1')->fetch();
cmCheck(count($messages)===$count+1&&!str_contains($last['message'],'Content-Type: application/pdf')&&$entry['status']==='sent','Message-only email included files or failed.');
cmCheck(str_contains($entry['body'],'Cliente correo QA')&&str_contains($entry['body'],'Producto con nombre largo para el PDF')&&str_contains($entry['body'],'Cantidad: 1')&&str_contains($entry['body'],'10,00')&&str_contains($entry['body'],$paymentDetails)&&!str_contains($entry['body'],'{productos}'),'Rich message lost products, total or payment instructions.');
cmCheck(str_contains($entry['body'],'1 $ = 50,00 VES')&&str_contains($entry['body'],'1 $ = 75,00 VES')&&str_contains($entry['body'],$now->modify('-1 day')->format('d/m/Y'))&&str_contains($entry['body'],$now->format('d/m/Y'))&&!str_contains($entry['body'],'999,00'),'Historical/current rate or dates incorrect.');
cmCheck((string)$db->query('SELECT exchange_rate FROM accounting_invoices WHERE id='.$invoice)->fetchColumn()==='50.00','Historical invoice rate changed.');
cmCheck(json_decode($entry['documents_json'],true)[0]['key']==='message','Message history incorrect.');
$db->exec("UPDATE accounting_currency_rates SET rate='80.00' WHERE id=".$todayRate);
cmCheck(authTestRequest($s,$url,$cookie,$messageOnly)[0]===303&&count(file($dir.'/outbox'))===$count+1&&str_contains($db->query('SELECT body FROM document_email_log ORDER BY id DESC LIMIT 1')->fetchColumn(),'75,00'),'Message-only retry duplicated mail or changed its rate snapshot.');
$pdfOnly=array_replace($messageOnly,['request_key'=>bin2hex(random_bytes(32)),'previous_log_id'=>(string)$entry['id'],'documents'=>['invoice:'.$invoice]]);cmCheck(authTestRequest($s,$url,$cookie,$pdfOnly)[0]===303,'PDF-only send failed.');$messages=file($dir.'/outbox');$last=json_decode(end($messages),true);$entry=$db->query('SELECT * FROM document_email_log ORDER BY id DESC LIMIT 1')->fetch();cmCheck($entry['body']===''&&substr_count($last['message'],'Content-Type: application/pdf')===1,'PDF-only email included message or lost attachment.');
$both=array_replace($messageOnly,['request_key'=>bin2hex(random_bytes(32)),'previous_log_id'=>(string)$entry['id'],'documents'=>['message','invoice:'.$invoice]]);cmCheck(authTestRequest($s,$url,$cookie,$both)[0]===303,'Message plus PDF failed.');$messages=file($dir.'/outbox');$last=json_decode(end($messages),true);$entry=$db->query('SELECT * FROM document_email_log ORDER BY id DESC LIMIT 1')->fetch();cmCheck(str_contains($entry['body'],$paymentDetails)&&substr_count($last['message'],'Content-Type: application/pdf')===1,'Message plus PDF incomplete.');
$credentialBefore=loadCompanyMail($db,1,true)['password_cipher'];$edit=array_replace($settings,['version'=>(string)loadCompanyMail($db,1)['version'],'smtp_password'=>'','message_template'=>$template,'payment_details'=>$paymentDetails]);saveCompanyMail($db,1,$edit);cmCheck(loadCompanyMail($db,1,true)['password_cipher']===$credentialBefore&&loadCompanyMail($db,1)['payment_details']===$paymentDetails,'Editing payment instructions reset SMTP credentials.');
require_once dirname(__DIR__).'/php/document-email.php';$source=emailSource($db,'invoice',$invoice);$config=loadCompanyMail($db,1);$config['message_template']='Factura: {tasa_factura}. Envío: {tasa_actual}. Fecha: {fecha_envio}';$rendered=emailRenderedMessage($db,$source,'invoice',$config);cmCheck(str_contains($rendered,'50,00')&&str_contains($rendered,'80,00')&&substr_count($rendered,'1 $ =')===2&&!str_contains($rendered,'{fecha_envio}'),'Explicit rate placeholders not replaced correctly or duplicated.');
$db->exec('DELETE FROM accounting_currency_rates WHERE id='.$todayRate);$rendered=emailRenderedMessage($db,$source,'invoice',$config);cmCheck(str_contains($rendered,'60,00')&&str_contains($rendered,'fecha valor: '.$now->modify('-1 day')->format('d/m/Y')),'Prior effective date not preserved in current-rate message.');
// A template without rate variables must remain exact in previews and deliveries.
$db->prepare('UPDATE company_mail_settings SET message_template_invoice=? WHERE company_id=1')->execute(['Total: {total}']);
$expected='Total: '.decimalDisplay((string)$source['total_amount']).' '.emailMessageCurrency($source['currency_code']);
[$previewCode,$previewBody]=authTestRequest($s,$url.'&'.http_build_query(['preview_messages'=>'1','documents'=>['message:invoice']]),$cookie);
cmCheck($previewCode===200&&json_decode($previewBody,true)['message']===$expected,'Email preview inserts unconfigured content.');
$plainPost=array_replace($messageOnly,['request_key'=>bin2hex(random_bytes(32)),'previous_log_id'=>(string)$db->query('SELECT id FROM document_email_log ORDER BY id DESC LIMIT 1')->fetchColumn()]);
cmCheck(authTestRequest($s,$url,$cookie,$plainPost)[0]===303,'Email without rate variables failed.');
cmCheck($db->query('SELECT body FROM document_email_log ORDER BY id DESC LIMIT 1')->fetchColumn()===$expected,'Email delivery adds unconfigured rates or text.');
$config['message_template']='Solo: {tasa_factura}';
cmCheck(substr_count(emailRenderedMessage($db,$source,'invoice',$config),'1 $ =')===1,'Historical rate selection also inserted the current rate.');
echo "PASS: mensaje solo, PDF solo, mensaje más PDF, productos/importes reales, datos de pago, selección vacía rechazada, reintentos y credencial conservada.\n";
