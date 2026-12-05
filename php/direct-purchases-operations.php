<?php
declare(strict_types=1);
require_once __DIR__.'/payment-proofs.php';
require_once __DIR__.'/direct-sales-operations.php';

function directPurchaseRecord(PDO $db,int $id,string $action='read',bool $lock=false): array {
    permissionRequire('compra_directa.purchases',$action,$id);
    $q=$db->prepare('SELECT purchase_id FROM direct_purchase_checkouts WHERE id=? AND company_id=?');$q->execute([$id,companyActiveId()]);$order=$q->fetchColumn();
    if(!$order)throw new InvalidArgumentException('Compra no disponible en esta empresa.',404);
    if($lock)workflowLockOrder($db,['purchase_order_id'=>$order]);
    $q=$db->prepare('SELECT i.*,d.id AS checkout_id,d.purchase_id,d.operation_id,d.invoice_id FROM direct_purchase_checkouts d JOIN accounting_invoices i ON i.id=d.invoice_id WHERE d.id=? AND d.company_id=?'.($lock?' FOR UPDATE':''));$q->execute([$id,companyActiveId()]);
    $row=$q->fetch();if(!$row)throw new InvalidArgumentException('Compra no disponible.',404);return $row;
}
function directPurchaseAction(PDO $db,string $key,string $hash,int $checkout,string $kind): ?int {
    $q=$db->prepare('SELECT id,payload_hash,checkout_id,action_kind FROM direct_purchase_actions WHERE request_key=? AND company_id=? FOR UPDATE');$q->execute([$key,companyActiveId()]);$old=$q->fetch();
    if(!$old)return null;
    if((int)$old['checkout_id']!==$checkout||$old['action_kind']!==$kind||!hash_equals($old['payload_hash'],$hash))throw new InvalidArgumentException('Esta solicitud ya se utilizó con otros datos.',409);
    return (int)$old['id'];
}
function directPurchasePayment(CompanyConnection $db,int $id,array $input,array $files): int {
    $key=directKey($input['request_key']??null);$data=[];
    foreach(['amount','payment_date','currency_code','account_id','method_id','reference','exchange_rate'] as $field){$value=$input[$field]??'';if(!is_string($value))throw new InvalidArgumentException('Revisa los datos del pago.');$data[$field]=$value;}
    directDate($data['payment_date']);if($data['exchange_rate']==='')unset($data['exchange_rate']);
    $hash=hash('sha256',json_encode([$id,$data],JSON_THROW_ON_ERROR));$proofs=new PaymentProofUpload($files);
    $result=$db->atomicTransfer(function()use($db,$id,$input,$data,$key,$hash,$proofs){
        $invoice=directPurchaseRecord($db,$id,'register_payment',true);
        permissionRequire('contabilidad.supplier_invoices','register_payment',(int)$invoice['id']);
        if($old=directPurchaseAction($db,$key,$hash,$id,'payment'))return $old;
        foreach(['account_id'=>'accounting_payment_accounts','method_id'=>'accounting_payment_methods'] as $field=>$table){$q=$db->prepare("SELECT id FROM $table WHERE id=? AND company_id=?");$q->execute([accessId($data[$field]),companyActiveId()]);if(!$q->fetchColumn())throw new InvalidArgumentException('Selecciona una cuenta y un medio de pago de esta empresa.');}
        $normalized=validateAccountingPayment($db,$data+['contact_id'=>$invoice['contact_id'],'partner_type'=>'supplier','direction'=>'outbound'],null,$invoice);
        $debt=paymentDebtPosition($db,$invoice);
        if(bccomp(accountingConvert($normalized['amount'],$normalized['currency_code'],$debt['currency'],$normalized),$debt['balance'],2)>0)throw new InvalidArgumentException('El pago supera el saldo por cubrir.');
        $q=$db->prepare('SELECT COALESCE(MAX(id),0) FROM accounting_invoice_payments WHERE invoice_id=?');$q->execute([$invoice['id']]);$previous=(int)$q->fetchColumn();
        transitionInvoiceStatus($db,(int)$invoice['id'],accessId($input['version']??null),'register_payment',$data);
        $q=$db->prepare('SELECT payment_id FROM accounting_invoice_payments WHERE invoice_id=? AND id>? ORDER BY id DESC LIMIT 1');$q->execute([$invoice['id'],$previous]);$payment=(int)$q->fetchColumn();if(!$payment)throw new RuntimeException('No se vinculó el pago.');
        $proofs->attach($db,'payment',$payment);
        $db->prepare("INSERT INTO direct_purchase_actions(checkout_id,action_kind,request_key,payload_hash,payment_id) VALUES(?,'payment',?,?,?)")->execute([$id,$key,$hash,$payment]);return (int)$db->lastInsertId();
    });$proofs->commit();return $result;
}
function directPurchaseReturnable(PDO $db,array $invoice): array {
    $q=$db->prepare("SELECT l.id,l.product_id,l.product_name,l.purchase_line_id,p.product_type,p.tracking_mode,
        l.quantity-COALESCE((SELECT SUM(c.quantity) FROM accounting_invoice_lines c JOIN accounting_invoices i ON i.id=c.invoice_id WHERE c.original_line_id=l.id AND i.status<>'cancel'),0) AS credit_remaining,
        COALESCE((SELECT SUM(ol.quantity-COALESCE((SELECT SUM(rl.quantity) FROM inventory_operation_lines rl JOIN inventory_operations r ON r.id=rl.operation_id WHERE rl.return_line_id=ol.id AND r.status='done'),0)) FROM inventory_operation_lines ol WHERE ol.operation_id=? AND ol.purchase_line_id=l.purchase_line_id),0) AS stock_remaining
        FROM accounting_invoice_lines l JOIN inventory_products p ON p.id=l.product_id WHERE l.invoice_id=? ORDER BY l.position,l.id");
    $q->execute([$invoice['operation_id'],$invoice['id']]);$lines=$q->fetchAll();
    foreach($lines as &$line){$remaining=$line['product_type']==='service'?$line['credit_remaining']:(bccomp($line['credit_remaining'],$line['stock_remaining'],2)<0?$line['credit_remaining']:$line['stock_remaining']);$line['returnable']=bccomp($remaining,'0',2)>0?$remaining:'0.00';}unset($line);return $lines;
}
function directPurchaseReturn(CompanyConnection $db,int $id,array $input): int {
    $key=directKey($input['request_key']??null);$reason=directText($input['reason']??'',255,true);$mode=$input['return_mode']??'partial';
    if(!in_array($mode,['total','partial'],true))throw new InvalidArgumentException('Selecciona devolución total o parcial.');
    $raw=$input['quantities']??[];if(!is_array($raw)||count($raw)>100)throw new InvalidArgumentException('Revisa las cantidades a devolver.');$quantities=[];
    if($mode==='partial')foreach($raw as $line=>$qty){$lineId=accessId((string)$line);$qty=inventoryQuantity($qty);if(!$lineId||$qty===null||bccomp($qty,'0',2)<0)throw new InvalidArgumentException('Revisa las cantidades a devolver.');if(bccomp($qty,'0',2)>0)$quantities[$lineId]=$qty;}
    ksort($quantities);$hash=hash('sha256',json_encode([$id,$mode,$reason,$quantities],JSON_THROW_ON_ERROR));
    return $db->atomicTransfer(function()use($db,$id,$input,$key,$reason,$mode,$quantities,$hash){
        $invoice=directPurchaseRecord($db,$id,'return',true);
        permissionRequire('contabilidad.supplier_invoices','credit',(int)$invoice['id']);permissionRequire('contabilidad.supplier_invoices','confirm',(int)$invoice['id']);
        if($invoice['operation_id']){permissionRequire('inventario.receipts','return',(int)$invoice['operation_id']);permissionRequire('inventario.receipts','validate',(int)$invoice['operation_id']);}
        if($old=directPurchaseAction($db,$key,$hash,$id,'return'))return $old;
        if($invoice['status']!=='posted'||(int)$invoice['version']!==(int)($input['version']??0))throw new InvalidArgumentException('La factura cambió. Recarga antes de devolver.',409);
        $q=$db->prepare("SELECT id FROM accounting_invoices WHERE reversal_of_id=? AND document_type='credit' AND status='draft'");$q->execute([$invoice['id']]);if($q->fetchColumn())throw new InvalidArgumentException('Resuelve primero la nota de crédito en borrador de esta factura.');
        if($invoice['operation_id']){$q=$db->prepare("SELECT id FROM inventory_operations WHERE return_of_id=? AND status IN ('draft','waiting','ready')");$q->execute([$invoice['operation_id']]);if($q->fetchColumn())throw new InvalidArgumentException('Resuelve primero la devolución de inventario pendiente.');}
        $available=array_column(directPurchaseReturnable($db,$invoice),null,'id');$chosen=$quantities;
        if($mode==='total'){foreach($available as $line){if($line['product_type']==='goods'&&bccomp($line['credit_remaining'],$line['stock_remaining'],2)>0)throw new InvalidArgumentException('Hay mercancía devuelta sin su nota de crédito. Revisa los documentos relacionados.');if(bccomp($line['returnable'],'0',2)>0)$chosen[$line['id']]=$line['returnable'];}}
        if(!$chosen)throw new InvalidArgumentException('Selecciona productos pendientes de devolver.');$goods=[];
        foreach($chosen as $lineId=>$qty){$line=$available[$lineId]??null;if(!$line||bccomp($qty,$line['returnable'],2)>0)throw new InvalidArgumentException('La cantidad supera lo pendiente de devolver.');if($line['tracking_mode']==='serial'&&bccomp($qty,bcadd($qty,'0',0),2)!==0)throw new InvalidArgumentException('Las series solo admiten cantidades enteras.');if($line['product_type']==='goods')$goods[$line['purchase_line_id']]=$qty;}
        $credit=createCreditNote($db,(int)$invoice['id'],(int)$invoice['version'],$reason);$q=$db->prepare('SELECT * FROM accounting_invoices WHERE id=?');$q->execute([$credit]);$creditRecord=$q->fetch();
        $q=$db->prepare('SELECT id,original_line_id FROM accounting_invoice_lines WHERE invoice_id=?');$q->execute([$credit]);$creditQuantities=[];foreach($q->fetchAll() as $line)$creditQuantities[$line['id']]=$chosen[$line['original_line_id']]??'0.00';saveCreditNoteQuantities($db,$creditRecord,$creditQuantities);
        directFinalizeReturnCredit($db,$credit);
        $operation=null;
        if($goods){$q=$db->prepare('SELECT version FROM inventory_operations WHERE id=?');$q->execute([$invoice['operation_id']]);$operation=createStockReturn($db,(int)$invoice['operation_id'],(int)$q->fetchColumn());
            foreach(loadInventoryOperationLines($db,$operation) as $line){$qty=$goods[$line['purchase_line_id']]??'0.00';if(bccomp($qty,'0',2)<=0){$db->prepare('DELETE FROM inventory_operation_lines WHERE id=?')->execute([$line['id']]);continue;}
                $db->prepare('UPDATE inventory_operation_lines SET demand=? WHERE id=?')->execute([$qty,$line['id']]);$product=trackingProduct($db,(int)$line['product_id']);
                if($product['tracking_mode']!=='none'){$q=$db->prepare("SELECT a.lot_id,a.quantity-COALESCE((SELECT SUM(r.quantity) FROM inventory_lot_lines r JOIN inventory_operation_lines rl ON rl.id=r.line_id JOIN inventory_operations ro ON ro.id=rl.operation_id WHERE rl.return_line_id=? AND r.lot_id=a.lot_id AND ro.status='done'),0) AS remaining FROM inventory_lot_lines a WHERE a.line_id=? ORDER BY a.id");$q->execute([$line['return_line_id'],$line['return_line_id']]);$left=$qty;
                    foreach($q->fetchAll() as $lot){if(bccomp($lot['remaining'],'0',2)<=0||bccomp($left,'0',2)<=0)continue;$take=bccomp($left,$lot['remaining'],2)<0?$left:$lot['remaining'];$db->prepare('INSERT INTO inventory_lot_lines(line_id,lot_id,quantity) VALUES(?,?,?)')->execute([$line['id'],$lot['lot_id'],$take]);$left=bcsub($left,$take,2);}if(bccomp($left,'0',2)>0)throw new InvalidArgumentException('No queda seguimiento suficiente de la recepción original.');
                }
            }directCompleteOperation($db,$operation);
        }
        $db->prepare("UPDATE accounting_invoices SET status='posted',version=version+1 WHERE id=?")->execute([$credit]);$q=$db->prepare('SELECT * FROM accounting_invoices WHERE id=?');foreach([$invoice['id'],$credit] as $document){$q->execute([$document]);invoiceRecomputePaymentState($db,$q->fetch());}
        $db->prepare('UPDATE accounting_invoices SET version=version+1 WHERE id=?')->execute([$invoice['id']]);
        $db->prepare("INSERT INTO direct_purchase_actions(checkout_id,action_kind,request_key,payload_hash,operation_id,credit_id,reason) VALUES(?,'return',?,?,?,?,?)")->execute([$id,$key,$hash,$operation,$credit,$reason]);return (int)$db->lastInsertId();
    });
}
