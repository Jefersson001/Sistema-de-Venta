<?php
declare(strict_types=1);
(static function()use($db,$server,$cookies,$types,$seller,$otherCustomer,$otherCompany,$account,$method,$product,$post,$prefix){
    $db->exec('SET @nexo_company_id=1');
    $db->prepare('INSERT INTO contacts(name,type_id,salesperson_id) VALUES(?,?,?)')->execute([$prefix.' saldo cliente',$types['client'],$seller]);$customer=(int)$db->lastInsertId();
    $empty=json_decode(authTestRequest($server,'/modules/ventas/saldos-cliente.php?customer_id='.$customer,$cookies['seller'])[1],true);dsExpect($empty['debt']==='0.00'&&$empty['invoice_count']===0&&$empty['invoices']===[],'New customer has unexpected debt');
    $make=static function(string $name,string $amount,string $status,?int $owner,string $due)use($db,$customer,$product):int{
        $db->prepare("INSERT INTO accounting_invoices(name,contact_id,invoice_type,invoice_date,due_date,status,currency_code,currency_primary_code,currency_alternate_code,exchange_rate,total_amount,base_amount,salesperson_id) VALUES(?,?,'customer',?,?,?,'USD','USD','VES',100,?,?,?)")->execute([$name,$customer,commerceToday(),$due,$status,$amount,$amount,$owner]);$id=(int)$db->lastInsertId();
        $db->prepare('INSERT INTO accounting_invoice_lines(invoice_id,product_id,product_name,quantity,unit_price,base_amount,total_amount) VALUES(?,?,?,1,?,?,?)')->execute([$id,$product,'Saldo QA',$amount,$amount,$amount]);return $id;
    };
    $yesterday=(new DateTimeImmutable(commerceToday()))->modify('-1 day')->format('Y-m-d');$future=(new DateTimeImmutable(commerceToday()))->modify('+10 days')->format('Y-m-d');
    $first=$make('SALDO-VENCIDO','20.00','posted',$seller,$yesterday);$second=$make('SALDO-FUTURO','10.00','posted',$seller,$future);$make('NO-MOSTRAR-BORRADOR','99.00','draft',$seller,$future);$make('NO-MOSTRAR-CANCELADA','99.00','cancel',$seller,$future);
    $normal='/modules/ventas/saldos-cliente.php?customer_id='.$customer;$direct='/modules/venta_directa/index.php?credit_customer_id='.$customer;
    foreach([$normal,$direct] as $url){[$code,$body]=authTestRequest($server,$url,$cookies['seller']);$data=json_decode($body,true,8,JSON_THROW_ON_ERROR);dsExpect($code===200&&$data['debt']==='30.00'&&$data['overdue']==='20.00'&&$data['invoice_count']===2&&count($data['invoices'])===2,'Customer debt or invoices incorrect');dsExpect(!str_contains($body,'NO-MOSTRAR'),'Draft/cancelled invoices exposed');}
    $invoiceUrl='/modules/contabilidad/index.php?type=customer&id='.$first;
    dsId($post('admin',$invoiceUrl,['action'=>'register_payment','version'=>'1','amount'=>'7','currency_code'=>'USD','payment_date'=>commerceToday(),'account_id'=>(string)$account,'method_id'=>(string)$method]));
    $payment=(int)$db->query('SELECT payment_id FROM accounting_invoice_payments WHERE invoice_id='.$first)->fetchColumn();
    $data=json_decode(authTestRequest($server,$normal,$cookies['seller'])[1],true);dsExpect($data['debt']==='30.00','Unconfirmed payment hid real debt');
    $version=(string)$db->query('SELECT version FROM accounting_payments WHERE id='.$payment)->fetchColumn();dsId($post('admin','/modules/contabilidad/pagos.php?type=customer&id='.$payment,['action'=>'settle_payment','version'=>$version]));
    $data=json_decode(authTestRequest($server,$normal,$cookies['seller'])[1],true);dsExpect($data['debt']==='23.00'&&$data['overdue']==='13.00','Confirmed payment not discounted');
    $credit=createCreditNote($db,$second,1,'Nota de saldo QA');$db->prepare("UPDATE accounting_invoices SET status='posted' WHERE id=?")->execute([$credit]);
    $data=json_decode(authTestRequest($server,$normal,$cookies['seller'])[1],true);dsExpect($data['debt']==='13.00'&&$data['invoice_count']===1,'Credit note not discounted');
    $make('FACTURA-RESTRINGIDA','3.00','posted',null,$future);$data=json_decode(authTestRequest($server,$normal,$cookies['seller'])[1],true);dsExpect($data['debt']==='16.00'&&$data['restricted_count']===1&&count($data['invoices'])===1&&!str_contains(json_encode($data),'FACTURA-RESTRINGIDA'),'Invoice permissions leaked');
    $adminData=json_decode(authTestRequest($server,$normal,$cookies['admin'])[1],true);dsExpect(count($adminData['invoices'])===2&&$adminData['restricted_count']===0,'Admin invoice list incorrect');
    foreach(['/modules/ventas/saldos-cliente.php?customer_id='.$otherCustomer,'/modules/venta_directa/index.php?credit_customer_id='.$otherCustomer] as $url)dsExpect(authTestRequest($server,$url,$cookies['seller'])[0]===403,'Unauthorized customer exposed');
    $db->exec('SET @nexo_company_id='.$otherCompany);$db->prepare('INSERT INTO contacts(name,type_id) VALUES(?,?)')->execute(['Cliente de otra empresa',$types['client']]);$foreign=(int)$db->lastInsertId();$db->exec('SET @nexo_company_id=1');dsExpect(authTestRequest($server,'/modules/ventas/saldos-cliente.php?customer_id='.$foreign,$cookies['admin'])[0]===403,'Cross-company customer exposed');
    echo "PASS: customer debt and invoice summaries, confirmed/pending payments, credits, overdue dates, contact and invoice permissions, and company isolation.\n";
})();
