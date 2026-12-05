<?php
declare(strict_types=1);
(static function()use($db,$server,$cookie,$path,$checkout,$row,$post,$product,$location,$lotResponse,$serviceMatch,$readCookie,$password,$login){
    $send=static function(string $url,array $data)use($server,$cookie){[, $form]=authTestRequest($server,$url,$cookie);return authTestRequest($server,$url,$cookie,$data+['csrf'=>authTestToken($form),'company_scope'=>authTestToken($form,'company_scope')]);};
    $url=$path.'?id='.$checkout;$invoiceId=(int)$row['invoice_id'];
    $version=static fn()=>(string)$db->query('SELECT version FROM accounting_invoices WHERE id='.$invoiceId)->fetchColumn();
    $db->exec("INSERT INTO accounting_payment_accounts(name,account_type,currency_code) VALUES('Pago compras QA','bank','USD')");$account=(int)$db->lastInsertId();$method=(int)$db->query('SELECT id FROM accounting_payment_methods LIMIT 1')->fetchColumn();
    dpCheck($method>0,'Missing payment method fixture');
    $pay=['action'=>'direct_purchase_payment','request_key'=>bin2hex(random_bytes(32)),'version'=>$version(),'amount'=>'5.00','payment_date'=>commerceToday(),'currency_code'=>'USD','account_id'=>(string)$account,'method_id'=>(string)$method,'reference'=>'Abono compra directa'];
    $file=tempnam($server['sessions'],'dp-proof-');file_put_contents($file,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aN2kAAAAASUVORK5CYII='));
    try{
        [, $form]=authTestRequest($server,$url,$cookie);$upload=$pay+['csrf'=>authTestToken($form),'company_scope'=>authTestToken($form,'company_scope'),'proof_files[0]'=>new CURLFile($file,'image/png','pago.png')];
        $curl=curl_init($server['url'].$url);curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIEFILE=>$cookie,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$upload]);$body=curl_exec($curl);$code=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);dpCheck($code===303,'Payment upload failed HTTP '.$code.': '.(preg_match('/class="notice notice-error"[^>]*>(.*?)<\/p>/s',(string)$body,$m)?strip_tags($m[1]):mb_substr(strip_tags((string)$body),0,1000)).' SERVER: '.mb_substr(file_get_contents($server['log']),-2200));
    }finally{unlink($file);}
    $q=$db->prepare('SELECT payment_id FROM direct_purchase_actions WHERE request_key=?');$q->execute([$pay['request_key']]);$payment=(int)$q->fetchColumn();
    $native=$db->query('SELECT * FROM accounting_payments WHERE id='.$payment)->fetch();dpCheck($native&&$native['status']==='pending'&&$native['direction']==='outbound','Payment must be pending outbound');
    dpCheck((int)$db->query('SELECT COUNT(*) FROM payment_proofs WHERE payment_id='.$payment)->fetchColumn()===1,'Proof missing');
    dpCheck($send($url,$pay)[0]===303,'Same payment retry failed');
    dpCheck($send($url,array_replace($pay,['amount'=>'6']))[0]===409,'Changed payment reused key');
    dpCheck($send($url,array_replace($pay,['request_key'=>bin2hex(random_bytes(32)),'version'=>$version(),'amount'=>'100']))[0]===422,'Overpayment accepted');
    $line=(int)$db->query('SELECT id FROM accounting_invoice_lines WHERE invoice_id='.$invoiceId.' LIMIT 1')->fetchColumn();
    $return=['action'=>'direct_purchase_return','request_key'=>bin2hex(random_bytes(32)),'version'=>$version(),'reason'=>'Producto devuelto QA','return_mode'=>'partial','quantities'=>[$line=>'1']];
    dpCheck($send($url,$return)[0]===422,'Return with pending payment accepted');
    $paymentUrl='/modules/contabilidad/pagos.php?type=supplier&id='.$payment;
    dpCheck($send($paymentUrl,['action'=>'settle_payment','version'=>(string)$native['version']])[0]===303,'Native confirmation failed');
    $return['version']=$version();$returned=$send($url,$return);dpCheck($returned[0]===303,'Partial return failed: '.mb_substr(strip_tags($returned[1]),-1300));
    dpCheck($send($url,$return)[0]===303,'Return retry failed');
    $q=$db->prepare('SELECT * FROM direct_purchase_actions WHERE request_key=?');$q->execute([$return['request_key']]);$action=$q->fetch();
    dpCheck($action['operation_id']&&$action['credit_id'],'Return documents missing');
    dpCheck($db->query('SELECT status FROM inventory_operations WHERE id='.(int)$action['operation_id'])->fetchColumn()==='done','Return operation not done');
    dpCheck($db->query('SELECT total_amount FROM accounting_invoices WHERE id='.(int)$action['credit_id'])->fetchColumn()==='7.50','Wrong partial credit');
    $q=$db->prepare('SELECT quantity FROM inventory_stock WHERE product_id=? AND location_id=?');$q->execute([$product,$location]);dpCheck(bccomp($q->fetchColumn(),'2',2)===0,'Partial stock return wrong');
    $bad=$return;$bad['request_key']=bin2hex(random_bytes(32));$bad['version']=$version();$bad['quantities']=[$line=>'100'];dpCheck($send($url,$bad)[0]===422,'Excess return accepted');
    $total=$return;$total['request_key']=bin2hex(random_bytes(32));$total['version']=$version();$total['return_mode']='total';dpCheck($send($url,$total)[0]===303,'Total remainder return failed');
    $q->execute([$product,$location]);dpCheck(bccomp($q->fetchColumn(),'0',2)===0,'Full stock return wrong');
    dpCheck($db->query("SELECT SUM(total_amount) FROM accounting_invoices WHERE reversal_of_id=$invoiceId AND status='posted'")->fetchColumn()==='22.50','Full credit wrong');
    $serviceId=(int)$serviceMatch[1];$serviceInvoice=(int)$db->query('SELECT invoice_id FROM direct_purchase_checkouts WHERE id='.$serviceId)->fetchColumn();
    $serviceReturn=['action'=>'direct_purchase_return','request_key'=>bin2hex(random_bytes(32)),'version'=>(string)$db->query('SELECT version FROM accounting_invoices WHERE id='.$serviceInvoice)->fetchColumn(),'reason'=>'Reversión servicio','return_mode'=>'total'];dpCheck($send($path.'?id='.$serviceId,$serviceReturn)[0]===303,'Service credit failed');
    $q=$db->prepare('SELECT operation_id FROM direct_purchase_actions WHERE request_key=?');$q->execute([$serviceReturn['request_key']]);dpCheck($q->fetchColumn()===null,'Service return created stock');
    foreach(['status=paid','status=overdue','supplier_id='.$post['supplier_id'],'date_from='.commerceToday().'&date_to='.commerceToday(),'q=QA'] as $filter)dpCheck(authTestRequest($server,$path.'?view=history&'.$filter,$cookie)[0]===200,'History filter failed');
    dpCheck(authTestRequest($server,$path.'?view=history&date_from=2026-02-31',$cookie)[0]===422,'Invalid history date accepted');
    [, $html]=authTestRequest($server,$url,$cookie);dpCheck(str_contains($html,'Enviar por correo')&&str_contains($html,'WhatsApp')&&str_contains($html,'Imprimir ticket de factura')&&str_contains($html,'Saldo a favor'),'Missing detail actions or credited balance');
    $buy=static function(array $lines,string $currency='USD')use($send,$path,$post,$db):array{$data=$post;$data['request_key']=bin2hex(random_bytes(32));$data['currency_code']=$currency;$data['lines_json']=json_encode($lines);$result=$send($path,$data);dpCheck($result[0]===303,'Extra purchase failed');preg_match('/[?&]id=(\d+)/',$result[2],$match);return $db->query('SELECT * FROM direct_purchase_checkouts WHERE id='.(int)$match[1])->fetch();};
    $db->exec("INSERT INTO business_taxes(name,module_key,rate) VALUES('Redondeo QA','compras',16)");$roundTax=(int)$db->lastInsertId();
    $round=$buy([['product_id'=>$product,'quantity'=>'3','unit_price'=>'0.05','tax_id'=>$roundTax]]);$originalLine=(int)$db->query('SELECT id FROM accounting_invoice_lines WHERE invoice_id='.(int)$round['invoice_id'])->fetchColumn();
    for($n=0;$n<3;$n++){$data=['action'=>'direct_purchase_return','request_key'=>bin2hex(random_bytes(32)),'version'=>(string)$db->query('SELECT version FROM accounting_invoices WHERE id='.(int)$round['invoice_id'])->fetchColumn(),'reason'=>'Redondeo parcial','return_mode'=>'partial','quantities'=>[$originalLine=>'1']];dpCheck($send($path.'?id='.$round['id'],$data)[0]===303,'Rounded partial return failed');}
    dpCheck($db->query('SELECT SUM(total_amount) FROM accounting_invoices WHERE status=\'posted\' AND reversal_of_id='.(int)$round['invoice_id'])->fetchColumn()==='0.17','Return rounding left a cent');
    $indexed=$buy([['product_id'=>$product,'quantity'=>'3','unit_price'=>'333.33']],'VES');$originalLine=(int)$db->query('SELECT id FROM accounting_invoice_lines WHERE invoice_id='.(int)$indexed['invoice_id'])->fetchColumn();
    $data=['action'=>'direct_purchase_return','request_key'=>bin2hex(random_bytes(32)),'version'=>(string)$db->query('SELECT version FROM accounting_invoices WHERE id='.(int)$indexed['invoice_id'])->fetchColumn(),'reason'=>'Devolución VES indexada','return_mode'=>'partial','quantities'=>[$originalLine=>'1']];dpCheck($send($path.'?id='.$indexed['id'],$data)[0]===303,'Indexed partial return failed');
    dpCheck($db->query('SELECT usd_reference_amount FROM accounting_invoices WHERE reversal_of_id='.(int)$indexed['invoice_id'])->fetchColumn()==='3.33','Indexed partial credit kept full USD reference');
    $fx=$buy([['product_id'=>$product,'quantity'=>'1','unit_price'=>'10']]);$db->exec("INSERT INTO accounting_payment_accounts(name,account_type,currency_code) VALUES('Compras VES QA','bank','VES')");$vesAccount=(int)$db->lastInsertId();
    $data=['action'=>'direct_purchase_payment','request_key'=>bin2hex(random_bytes(32)),'version'=>(string)$db->query('SELECT version FROM accounting_invoices WHERE id='.(int)$fx['invoice_id'])->fetchColumn(),'amount'=>'550','payment_date'=>commerceToday(),'currency_code'=>'VES','account_id'=>(string)$vesAccount,'method_id'=>(string)$method,'reference'=>'Pago cruzado','exchange_rate'=>'110'];
    dpCheck($send($path.'?id='.$fx['id'],$data)[0]===303,'Cross currency payment failed');$allocation=$db->query('SELECT amount,payment_amount,fx_difference FROM accounting_invoice_payments WHERE invoice_id='.(int)$fx['invoice_id'])->fetch();dpCheck($allocation['amount']==='5.00'&&$allocation['payment_amount']==='550.00'&&$allocation['fx_difference']==='50.00','Cross currency allocation or differential wrong');
    $db->exec("INSERT INTO inventory_products(name,purchase_enabled,product_type,cost_price,currency_code) VALUES('Sin stock para devolver QA',1,'goods',1,'USD')");$unavailableProduct=(int)$db->lastInsertId();$unavailable=$buy([['product_id'=>$unavailableProduct,'quantity'=>'1','unit_price'=>'1']]);
    // Simulate merchandise already consumed, only in this isolated fixture.
    $db->prepare('UPDATE inventory_stock SET quantity=0 WHERE product_id=? AND location_id=?')->execute([$unavailableProduct,$location]);$beforeCredits=(int)$db->query('SELECT COUNT(*) FROM accounting_invoices')->fetchColumn();$beforeOperations=(int)$db->query('SELECT COUNT(*) FROM inventory_operations')->fetchColumn();
    $data=['action'=>'direct_purchase_return','request_key'=>bin2hex(random_bytes(32)),'version'=>(string)$db->query('SELECT version FROM accounting_invoices WHERE id='.(int)$unavailable['invoice_id'])->fetchColumn(),'reason'=>'Prueba sin existencia','return_mode'=>'total'];dpCheck($send($path.'?id='.$unavailable['id'],$data)[0]===422,'Return without stock accepted');dpCheck($beforeCredits===(int)$db->query('SELECT COUNT(*) FROM accounting_invoices')->fetchColumn()&&$beforeOperations===(int)$db->query('SELECT COUNT(*) FROM inventory_operations')->fetchColumn(),'Failed stock return left documents');
    // Repeated migration must retain action history and never duplicate permissions.
    $before=$db->query('SELECT * FROM direct_purchase_actions ORDER BY id')->fetchAll();$migration=require dirname(__DIR__).'/php/migrations/versioned/20261205204550_completar_compras_directas.php';$migration($db);$migration($db);dpCheck($before===$db->query('SELECT * FROM direct_purchase_actions ORDER BY id')->fetchAll(),'Action history modified by migration');
    echo "PASS: supplier payments with private proof, pending confirmation, retries, overpayment checks, partial/full returns, stock and credit notes, service reversal, indexed VES credits, exchange differences, last-cent rounding, rollback without stock, history filters, documents and repeated migration.\n";
})();
