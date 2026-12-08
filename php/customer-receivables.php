<?php
declare(strict_types=1);
require_once __DIR__.'/payments-repository.php';

function customerReceivablesAuthorize(PDO $db,int $customer): void {
    $q=$db->prepare("SELECT c.id FROM contacts c JOIN contact_types t ON t.id=c.type_id WHERE c.id=? AND c.company_id=? AND t.system_key='client' AND ".permissionWhere('contactos.contacts','c'));
    $q->execute([$customer,companyActiveId()]);
    if(!$q->fetchColumn())authStop(403,'Cliente no autorizado en la empresa activa.',true);
}
/** Same outstanding-debt calculation used by direct credit controls. Pending payments remain unpaid. */
function customerReceivables(PDO $db,int $customer,bool $includeInvoices=false): array {
    $settings=accountingCurrencies($db);$primary=$settings['primary_code'];
    $result=['debt'=>'0.00','overdue'=>'0.00','currency'=>$primary,'invoice_count'=>0,'invoices'=>[],'restricted_count'=>0,'more_count'=>0];
    $q=$db->prepare("SELECT * FROM accounting_invoices WHERE contact_id=? AND company_id=? AND invoice_type='customer' AND document_type='invoice' AND status='posted' ORDER BY due_date IS NULL,due_date,invoice_date,id");$q->execute([$customer,companyActiveId()]);
    foreach($q->fetchAll() as $invoice){
        $position=paymentDebtPosition($db,$invoice);if(bccomp($position['unpaid'],'0',2)<=0)continue;
        $balance=accountingConvert($position['unpaid'],$position['currency'],$primary,$settings);$overdue=$invoice['due_date']&&$invoice['due_date']<commerceToday();
        $result['debt']=bcadd($result['debt'],$balance,2);if($overdue)$result['overdue']=bcadd($result['overdue'],$balance,2);$result['invoice_count']++;
        if(!$includeInvoices)continue;
        if(!permissionHas('contabilidad.customer_invoices')||!permissionRecord('contabilidad.customer_invoices',(int)$invoice['id'])){$result['restricted_count']++;continue;}
        if(count($result['invoices'])>=50){$result['more_count']++;continue;}
        $result['invoices'][]=['name'=>$invoice['name'],'balance'=>$position['unpaid'],'currency'=>$position['currency'],'due_date'=>$invoice['due_date'],'overdue'=>(bool)$overdue,'url'=>authBasePath().'/modules/contabilidad/index.php?type=customer&id='.(int)$invoice['id']];
    }
    return $result;
}
