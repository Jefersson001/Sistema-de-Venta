<?php
declare(strict_types=1);
// Runs inside the isolated company-mail suite; never modifies real invoices or sends externally.
(static function()use($db,$insert,$contact,$line):void {
    require_once dirname(__DIR__).'/php/document-share.php';
    $template="Total: {total}\nTotal abonado: {total_abonado}\nSaldo pendiente: {saldo_pendiente}";
    cmCheck(companyMailMessageTemplate($template)===$template&&whatsappTemplate($template)===$template,'New balance placeholders rejected by email/WhatsApp.');
    $id=$insert('accounting_invoices',['name'=>'MENSAJE-SALDO','contact_id'=>$contact,'invoice_type'=>'customer','invoice_date'=>'2026-11-01','status'=>'posted','currency_code'=>'USD','total_amount'=>'100','base_amount'=>'100']);
    $insert('accounting_invoice_lines',array_replace($line,['quantity'=>'1','unit_price'=>'100','base_amount'=>'100','total_amount'=>'100','invoice_id'=>$id]));
    $settled=$insert('accounting_invoice_payments',['invoice_id'=>$id,'amount'=>'40','payment_amount'=>'4400','payment_date'=>'2026-11-02','reference'=>'QA','status'=>'settled','fx_currency_code'=>'VES','fx_settlement_amount'=>'4400','fx_historical_amount'=>'4000','fx_difference'=>'400']);
    $pending=$insert('accounting_invoice_payments',['invoice_id'=>$id,'amount'=>'20','payment_date'=>'2026-11-03','reference'=>'QA','status'=>'pending']);
    $insert('accounting_invoice_payments',['invoice_id'=>$id,'amount'=>'99','payment_date'=>'2026-11-03','reference'=>'QA','status'=>'cancel']);
    $record=emailSource($db,'invoice',$id);$settings=loadCompanyMail($db,1);$settings['message_template']=$template;$settings['message_template_invoice']=$template;
    $body=emailRenderedMessage($db,$record,'invoice',$settings);
    cmCheck(str_contains($body,'Total abonado: 40,00 USD')&&str_contains($body,'Saldo pendiente: 60,00 USD')&&!str_contains($body,'{saldo_pendiente}'),'Pending, cancelled or actual VES cash wrongly included in USD message balance.');
    $choices=emailSourceChoices($db,$record,'invoice');
    $ws=whatsappRenderedMessage($db,$record,'invoice',$settings,$choices,true,false,['message:invoice']);
    cmCheck(str_contains($ws,'Total abonado: 40,00 USD')&&str_contains($ws,'Saldo pendiente: 60,00 USD'),'WhatsApp differs from email balance.');
    $credit=$insert('accounting_invoices',['name'=>'NC-MENSAJE','contact_id'=>$contact,'invoice_type'=>'customer','document_type'=>'credit','reversal_of_id'=>$id,'invoice_date'=>'2026-11-04','status'=>'posted','currency_code'=>'USD','total_amount'=>'20','base_amount'=>'20']);
    $body=emailRenderedMessage($db,$record,'invoice',$settings);cmCheck(str_contains($body,'Saldo pendiente: 40,00 USD'),'Credit note not subtracted from message balance.');
    $db->prepare("UPDATE accounting_invoice_payments SET status='settled' WHERE id=?")->execute([$pending]);
    $body=emailRenderedMessage($db,$record,'invoice',$settings);cmCheck(str_contains($body,'Total abonado: 60,00 USD')&&str_contains($body,'Saldo pendiente: 20,00 USD'),'Confirmed partial payment not reflected on fresh preparation.');
    $db->prepare("UPDATE accounting_invoice_payments SET status='cancel' WHERE id=?")->execute([$settled]);
    $body=emailRenderedMessage($db,$record,'invoice',$settings);cmCheck(str_contains($body,'Total abonado: 20,00 USD')&&str_contains($body,'Saldo pendiente: 60,00 USD'),'Reversed allocation still counted as paid.');
    $indexed=$insert('accounting_invoices',['name'=>'VES-MENSAJE','contact_id'=>$contact,'invoice_type'=>'customer','invoice_date'=>'2026-11-01','status'=>'posted','currency_code'=>'VES','total_amount'=>'10000','base_amount'=>'10000','usd_reference_amount'=>'100','exchange_rate'=>'100','currency_primary_code'=>'USD','currency_alternate_code'=>'VES']);
    $insert('accounting_invoice_lines',array_replace($line,['quantity'=>'1','unit_price'=>'10000','base_amount'=>'10000','total_amount'=>'10000','invoice_id'=>$indexed]));
    $insert('accounting_invoice_payments',['invoice_id'=>$indexed,'amount'=>'4000','usd_reference_amount'=>'40','payment_date'=>'2026-11-02','reference'=>'QA','status'=>'settled']);
    $indexedRecord=emailSource($db,'invoice',$indexed);$body=emailRenderedMessage($db,$indexedRecord,'invoice',$settings);
    cmCheck(str_contains($body,'Total abonado: 40,00 USD')&&str_contains($body,'Saldo pendiente: 60,00 USD'),'Indexed VES invoice ignores fixed USD debt.');
    $db->prepare('UPDATE accounting_invoice_payments SET amount=10000,usd_reference_amount=100 WHERE invoice_id=?')->execute([$indexed]);
    $body=emailRenderedMessage($db,$indexedRecord,'invoice',$settings);cmCheck(str_contains($body,'Saldo pendiente: 0,00 USD'),'Fully paid indexed invoice has remaining debt.');
    $none=emailMessageBalances($db,['id'=>0],'order');cmCheck($none['{saldo_pendiente}']==='No aplica a este documento','Order incorrectly reports invoice debt.');
    $none=emailMessageBalances($db,['id'=>$credit,'document_type'=>'credit'],'invoice');cmCheck($none['{total_abonado}']==='No aplica a este documento','Credit note misrepresented as customer payment.');
    echo "PASS: email/WhatsApp paid and remaining variables, confirmed allocations, pending/cancelled exclusions, credits, refreshed partial payments and indexed USD debt.\n";
})();
