<?php
declare(strict_types=1);
require_once __DIR__.'/currency-repository.php';
require_once __DIR__.'/outstanding-repository.php';

/*
 * Reportes de Contabilidad.
 * Los importes se expresan en una sola moneda elegida en el filtro. Los libros fiscales convierten cada documento
 * con la tasa conservada en él; los saldos y el dinero se filtran por la moneda del documento o del movimiento.
 */

/* ---------- Opciones de filtros ---------- */

function reportAccountingCurrencyLabels(PDO $db,bool $alternateFirst): array
{
    $settings=$db->query('SELECT primary_code,alternate_code FROM accounting_currency_settings WHERE id=1')->fetch()?:['primary_code'=>'USD','alternate_code'=>'VES'];
    $codes=array_values(array_unique($alternateFirst?[$settings['alternate_code'],$settings['primary_code']]:[$settings['primary_code'],$settings['alternate_code']]));
    $q=$db->prepare('SELECT name FROM accounting_currencies WHERE code=? LIMIT 1');$labels=[];
    foreach($codes as $code){$q->execute([$code]);$name=$q->fetchColumn();$labels[$code]=$code.($name?' — '.$name:'');}
    return $labels;
}
function reportFiscalCurrencies(PDO $db): array { return reportAccountingCurrencyLabels($db,true); }
function reportMoneyCurrencies(PDO $db): array { return reportAccountingCurrencyLabels($db,false); }
function reportContactsWithInvoices(PDO $db,string $type): array
{
    $q=$db->prepare("SELECT c.id,MAX(c.name) AS name FROM contacts c JOIN accounting_invoices i ON i.contact_id=c.id WHERE i.invoice_type=? AND i.status IN ('posted','cancel') AND ".permissionWhere(permissionInvoiceResource($type),'i').' GROUP BY c.id ORDER BY name,c.id');
    $q->execute([$type]);return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}
function reportCustomerOptions(PDO $db): array { return reportContactsWithInvoices($db,'customer'); }
function reportSupplierOptions(PDO $db): array { return reportContactsWithInvoices($db,'supplier'); }
function reportPaymentAccountOptions(PDO $db): array
{
    $list=[];foreach($db->query("SELECT id,name,account_type,currency_code FROM accounting_payment_accounts WHERE account_type<>'withholding' ORDER BY name,id")->fetchAll() as $a)
        $list[(int)$a['id']]=$a['name'].' ('.($a['account_type']==='bank'?'Banco':'Caja').($a['currency_code']?' · '.$a['currency_code']:'').')';
    return $list;
}

/* ---------- Ayudas ---------- */

/** Convierte un importe del documento a la moneda pedida con la tasa conservada en el documento. Null si no hay tasa. */
function reportConvertDocument(string $amount,array $document,string $to): ?string
{
    if($document['currency_code']===$to)return bcadd($amount,'0',2);
    if(empty($document['exchange_rate']))return null;
    $settings=['primary_code'=>$document['currency_primary_code'],'alternate_code'=>$document['currency_alternate_code'],'exchange_rate'=>$document['exchange_rate']];
    $negative=bccomp($amount,'0',2)<0;
    try{$value=accountingConvert($negative?bcmul($amount,'-1',2):$amount,$document['currency_code'],$to,$settings);}catch(InvalidArgumentException){return null;}
    return $negative?bcmul($value,'-1',2):$value;
}
function reportTaxId(array $row): string
{
    $tax=trim((string)($row['tax_id']??''));if($tax==='')return '';
    $code=trim((string)($row['document_code']??''));
    return $code!==''&&!preg_match('/^[A-Za-z]-?/',$tax)?$code.'-'.$tax:$tax;
}
function reportRateLabel(string $rate): string { return rtrim(rtrim(number_format((float)$rate,2,',','.'),'0'),',').' %'; }
function reportSum(array $rows,string $key): string { $t='0.00';foreach($rows as $r)$t=bcadd($t,(string)($r[$key]??'0'),2);return $t; }

/* ---------- Catálogo ---------- */

function reportCatalogContabilidad(): array
{
    $fiscalCurrency=['type'=>'select','name'=>'currency','label'=>'Moneda del libro','source'=>'reportFiscalCurrencies','required'=>true,'default'=>'first',
        'hint'=>'Cada documento se convierte con la tasa registrada en él.'];
    $moneyCurrency=['type'=>'select','name'=>'currency','label'=>'Moneda','source'=>'reportMoneyCurrencies','required'=>true,'default'=>'first'];
    $documentCurrency=$moneyCurrency+['hint'=>'Incluye los documentos emitidos en esta moneda.'];
    $aging=static fn(string $type)=>[['type'=>'select','name'=>'contact_id','label'=>$type==='customer'?'Cliente':'Proveedor','source'=>$type==='customer'?'reportCustomerOptions':'reportSupplierOptions','all'=>$type==='customer'?'Todos los clientes':'Todos los proveedores'],
        $documentCurrency,['type'=>'choice','name'=>'group','label'=>'Mostrar','options'=>['contact'=>'Total por '.($type==='customer'?'cliente':'proveedor'),'invoice'=>'Detalle por factura'],'default'=>'contact']];
    $statement=static fn(string $type)=>[['type'=>'select','name'=>'contact_id','label'=>$type==='customer'?'Cliente':'Proveedor','source'=>$type==='customer'?'reportCustomerOptions':'reportSupplierOptions','required'=>true],
        ['type'=>'date_range'],$documentCurrency];
    return [
        ['key'=>'sales_book','group'=>'Libros fiscales','title'=>'Libro de ventas','resource'=>'contabilidad.customer_invoices',
            'description'=>'Facturas y notas de crédito de clientes del período, con número de control, base imponible, exento e IVA.',
            'filters'=>[['type'=>'date_range'],$fiscalCurrency],'run'=>'reportAccountingSalesBook'],
        ['key'=>'purchase_book','group'=>'Libros fiscales','title'=>'Libro de compras','resource'=>'contabilidad.supplier_invoices',
            'description'=>'Facturas y notas de crédito de proveedores del período, con los datos del documento recibido e IVA.',
            'filters'=>[['type'=>'date_range'],$fiscalCurrency],'run'=>'reportAccountingPurchaseBook'],
        ['key'=>'vat_summary','group'=>'Libros fiscales','title'=>'Resumen de IVA','resource'=>'contabilidad.customer_invoices','requires'=>[['contabilidad.supplier_invoices','read']],
            'description'=>'Débito fiscal de las ventas contra crédito fiscal de las compras, por alícuota, y el IVA resultante.',
            'filters'=>[['type'=>'date_range'],$fiscalCurrency],'run'=>'reportAccountingVatSummary'],
        ['key'=>'vat_withholdings','group'=>'Retenciones e IGTF','title'=>'Retenciones de IVA','resource'=>'contabilidad.supplier_invoices',
            'description'=>'Comprobantes de retención de IVA emitidos a proveedores o recibidos de clientes en el período.',
            'filters'=>[['type'=>'date_range'],['type'=>'choice','name'=>'side','label'=>'Comprobantes','options'=>['supplier'=>'Emitidos a proveedores','customer'=>'Recibidos de clientes'],'default'=>'supplier'],$fiscalCurrency],
            'run'=>'reportAccountingVatWithholdings'],
        ['key'=>'islr_withholdings','group'=>'Retenciones e IGTF','title'=>'Retenciones de ISLR','resource'=>'contabilidad.supplier_invoices',
            'description'=>'Comprobantes de retención de ISLR por concepto, emitidos a proveedores o recibidos de clientes.',
            'filters'=>[['type'=>'date_range'],['type'=>'choice','name'=>'side','label'=>'Comprobantes','options'=>['supplier'=>'Emitidos a proveedores','customer'=>'Recibidos de clientes'],'default'=>'supplier'],$fiscalCurrency],
            'run'=>'reportAccountingIslrWithholdings'],
        ['key'=>'igtf','group'=>'Retenciones e IGTF','title'=>'IGTF','resource'=>'contabilidad.cash_flow',
            'description'=>'IGTF cobrado o pagado junto con los pagos en divisas del período.',
            'filters'=>[['type'=>'date_range'],['type'=>'choice','name'=>'direction','label'=>'Movimientos','options'=>['all'=>'Percibido y pagado','inbound'=>'Solo percibido (cobros)','outbound'=>'Solo pagado (pagos)'],'default'=>'all'],$fiscalCurrency],
            'run'=>'reportAccountingIgtf'],
        ['key'=>'receivables','group'=>'Cuentas','title'=>'Cuentas por cobrar por antigüedad','resource'=>'contabilidad.customer_invoices',
            'description'=>'Saldos pendientes de clientes, separados por días de vencimiento.',
            'filters'=>$aging('customer'),'run'=>'reportAccountingReceivables'],
        ['key'=>'payables','group'=>'Cuentas','title'=>'Cuentas por pagar por antigüedad','resource'=>'contabilidad.supplier_invoices',
            'description'=>'Saldos pendientes con proveedores, separados por días de vencimiento.',
            'filters'=>$aging('supplier'),'run'=>'reportAccountingPayables'],
        ['key'=>'customer_statement','group'=>'Cuentas','title'=>'Estado de cuenta de cliente','resource'=>'contabilidad.customer_invoices',
            'description'=>'Facturas, notas de crédito y pagos de un cliente en el período, con saldo inicial y saldo acumulado.',
            'filters'=>$statement('customer'),'run'=>'reportAccountingCustomerStatement'],
        ['key'=>'supplier_statement','group'=>'Cuentas','title'=>'Estado de cuenta de proveedor','resource'=>'contabilidad.supplier_invoices',
            'description'=>'Facturas, notas de crédito y pagos de un proveedor en el período, con saldo inicial y saldo acumulado.',
            'filters'=>$statement('supplier'),'run'=>'reportAccountingSupplierStatement'],
        ['key'=>'cash_book','group'=>'Dinero','title'=>'Libro de caja y bancos','resource'=>'contabilidad.cash_flow',
            'description'=>'Movimientos de una caja o cuenta bancaria con saldo inicial, entradas, salidas y saldo acumulado.',
            'filters'=>[['type'=>'select','name'=>'account_id','label'=>'Caja o banco','source'=>'reportPaymentAccountOptions','required'=>true],['type'=>'date_range'],$moneyCurrency+['hint'=>'Las cuentas con moneda fija usan siempre la suya.']],
            'run'=>'reportAccountingCashBook'],
        ['key'=>'payment_methods','group'=>'Dinero','title'=>'Cobros y pagos por medio de pago','resource'=>'contabilidad.cash_flow',
            'description'=>'Dinero recibido y entregado en el período por medio de pago y por caja o banco.',
            'filters'=>[['type'=>'date_range'],$moneyCurrency,
                ['type'=>'choice','name'=>'direction','label'=>'Movimientos','options'=>['all'=>'Entradas y salidas','inbound'=>'Solo entradas','outbound'=>'Solo salidas'],'default'=>'all'],
                ['type'=>'choice','name'=>'group','label'=>'Agrupar por','options'=>['method'=>'Medio de pago','account'=>'Caja o banco','both'=>'Medio de pago y caja o banco'],'default'=>'method']],
            'run'=>'reportAccountingPaymentMethods'],
        ['key'=>'concepts','group'=>'Dinero','title'=>'Ingresos y egresos por concepto','resource'=>'contabilidad.cash_flow',
            'description'=>'Entradas y salidas de dinero del período clasificadas por concepto.',
            'filters'=>[['type'=>'date_range'],$moneyCurrency,['type'=>'select','name'=>'account_id','label'=>'Caja o banco','source'=>'reportPaymentAccountOptions','all'=>'Todas las cajas y bancos']],
            'run'=>'reportAccountingConcepts'],
    ];
}

/* ---------- Libros fiscales ---------- */

/** Documentos del libro con sus importes por alícuota convertidos a la moneda pedida. */
function reportFiscalDocuments(PDO $db,string $type,array $f): array
{
    $supplier=$type==='supplier';
    $q=$db->prepare("SELECT i.id,i.company_id,i.name,i.document_type,i.status,i.invoice_date,i.control_number,i.supplier_invoice_number,i.supplier_control_number,i.supplier_invoice_date,
            i.currency_code,i.currency_primary_code,i.currency_alternate_code,i.exchange_rate,c.name AS contact_name,c.tax_id,d.code AS document_code,
            o.name AS original_name,o.control_number AS original_control,o.supplier_invoice_number AS original_supplier_number
        FROM accounting_invoices i JOIN contacts c ON c.id=i.contact_id LEFT JOIN contact_document_types d ON d.id=c.document_type_id
        LEFT JOIN accounting_invoices o ON o.id=i.reversal_of_id
        WHERE i.invoice_type=? AND i.invoice_date BETWEEN ? AND ? AND (i.status='posted'".($supplier?'':" OR (i.status='cancel' AND i.control_number IS NOT NULL)").')
            AND '.permissionWhere(permissionInvoiceResource($type),'i').'
        ORDER BY i.invoice_date,'.($supplier?'i.id':'i.control_number IS NULL,i.control_number,i.id'));
    $q->execute([$type,$f['from'],$f['to']]);$documents=$q->fetchAll();
    if(!$documents)return [];
    $ids=array_column($documents,'id');
    $lines=$db->prepare('SELECT invoice_id,COALESCE(tax_rate,0) AS rate,SUM(base_amount) AS base,SUM(tax_amount) AS tax FROM accounting_invoice_lines WHERE invoice_id IN ('.implode(',',array_fill(0,count($ids),'?')).') GROUP BY invoice_id,COALESCE(tax_rate,0)');
    $lines->execute($ids);$byInvoice=[];foreach($lines->fetchAll() as $line)$byInvoice[(int)$line['invoice_id']][]=$line;
    foreach($documents as &$document){
        $sign=$document['document_type']==='credit'?'-1':'1';$document['rates']=[];$document['missing_rate']=false;
        if($document['status']==='cancel')continue;
        foreach($byInvoice[(int)$document['id']]??[] as $line){
            $base=reportConvertDocument($line['base'],$document,$f['currency']);$tax=reportConvertDocument($line['tax'],$document,$f['currency']);
            if($base===null||$tax===null){$document['missing_rate']=true;$base=$tax='0.00';}
            $rate=bcadd($line['rate'],'0',2);$document['rates'][$rate]=['base'=>bcmul($base,$sign,2),'tax'=>bcmul($tax,$sign,2)];
        }
    }
    unset($document);return $documents;
}
function reportFiscalBookRows(array $documents,bool $supplier): array
{
    $rows=[];$n=0;
    foreach($documents as $d){
        $exempt='0.00';$base='0.00';$tax='0.00';$rates=[];
        foreach($d['rates'] as $rate=>$amounts){
            if(bccomp($rate,'0',2)===0)$exempt=bcadd($exempt,$amounts['base'],2);
            else{$base=bcadd($base,$amounts['base'],2);$tax=bcadd($tax,$amounts['tax'],2);$rates[]=reportRateLabel($rate);}
        }
        $credit=$d['document_type']==='credit';
        $rows[]=['company_id'=>$d['company_id'],'n'=>++$n,'invoice_date'=>$d['invoice_date'],'tax_id'=>reportTaxId($d),'contact_name'=>$d['contact_name'],
            'kind'=>$credit?'Nota de crédito':'Factura','name'=>$d['name'],'control_number'=>$d['control_number'],
            'supplier_date'=>$d['supplier_invoice_date']?:$d['invoice_date'],'supplier_number'=>$d['supplier_invoice_number'],'supplier_control'=>$d['supplier_control_number'],
            'affected'=>$credit?($supplier?($d['original_supplier_number']?:$d['original_name']):($d['original_control']?:$d['original_name'])):'',
            'total'=>bcadd(bcadd($exempt,$base,2),$tax,2),'exempt'=>$exempt,'base'=>$base,'rate'=>implode(' / ',$rates),'tax'=>$tax,
            'state'=>$d['status']==='cancel'?'Anulada':($d['missing_rate']?'Sin tasa':'')];
    }
    return $rows;
}
function reportFiscalRateSummary(array $documents,string $currency): array
{
    $byRate=[];foreach($documents as $d)foreach($d['rates'] as $rate=>$a){$byRate[$rate]??=['base'=>'0.00','tax'=>'0.00'];$byRate[$rate]['base']=bcadd($byRate[$rate]['base'],$a['base'],2);$byRate[$rate]['tax']=bcadd($byRate[$rate]['tax'],$a['tax'],2);}
    ksort($byRate,SORT_NUMERIC);$summary=[];
    foreach($byRate as $rate=>$a)$summary[]=bccomp((string)$rate,'0',2)===0?['Exento y no gravado',reportNumber($a['base']).' '.$currency]:['Alícuota '.reportRateLabel((string)$rate),'Base '.reportNumber($a['base']).' · IVA '.reportNumber($a['tax']).' '.$currency];
    return $summary;
}
function reportFiscalNotes(array $documents,bool $supplier): array
{
    $notes=[];
    $missingRate=count(array_filter($documents,static fn($d)=>$d['missing_rate']));
    if($missingRate)$notes[]=$missingRate.' documento(s) en otra moneda no tienen tasa registrada y figuran con importe cero («Sin tasa»).';
    if($supplier){$missing=count(array_filter($documents,static fn($d)=>($d['supplier_invoice_number']??'')===''||($d['supplier_control_number']??'')===''));
        if($missing)$notes[]=$missing.' documento(s) no tienen completo el número de factura o de control del proveedor. Complétalos en la factura de proveedor.';}
    else{$missing=count(array_filter($documents,static fn($d)=>($d['control_number']??'')===''));
        if($missing)$notes[]=$missing.' documento(s) registrados antes de activar la numeración fiscal no tienen número de control.';}
    $notes[]='Las notas de crédito restan del período en que se registran.';
    return $notes;
}
function reportAccountingSalesBook(PDO $db,array $f,array $options,int $limit): array
{
    $documents=reportFiscalDocuments($db,'customer',$f);$money=static fn($k,$l)=>['key'=>$k,'label'=>$l,'type'=>'money','sum'=>true];
    return ['columns'=>[['key'=>'n','label'=>'N.º','type'=>'number','decimals'=>0],['key'=>'invoice_date','label'=>'Fecha','type'=>'date'],['key'=>'tax_id','label'=>'RIF / C.I.','type'=>'text'],
            ['key'=>'contact_name','label'=>'Cliente','type'=>'text'],['key'=>'kind','label'=>'Tipo','type'=>'text'],['key'=>'name','label'=>'Documento','type'=>'text'],
            ['key'=>'control_number','label'=>'N.º de control','type'=>'text'],['key'=>'affected','label'=>'Documento afectado','type'=>'text'],
            $money('total','Total con IVA'),$money('exempt','Exento'),$money('base','Base imponible'),['key'=>'rate','label'=>'Alícuota','type'=>'text'],$money('tax','IVA (débito fiscal)'),
            $money('withheld','IVA retenido por el cliente'),['key'=>'withholding_number','label'=>'Comprobante de retención','type'=>'text'],
            ['key'=>'state','label'=>'Estado','type'=>'text']],
        'rows'=>reportFiscalWithholdingColumns($db,reportFiscalBookRows($documents,false),$documents,$f['currency']),
        'summary'=>array_merge([['Moneda',$f['currency']],['Documentos',(string)count($documents)]],reportFiscalRateSummary($documents,$f['currency'])),
        'notes'=>reportFiscalNotes($documents,false)];
}
function reportAccountingPurchaseBook(PDO $db,array $f,array $options,int $limit): array
{
    $documents=reportFiscalDocuments($db,'supplier',$f);$money=static fn($k,$l)=>['key'=>$k,'label'=>$l,'type'=>'money','sum'=>true];
    return ['columns'=>[['key'=>'n','label'=>'N.º','type'=>'number','decimals'=>0],['key'=>'supplier_date','label'=>'Fecha del documento','type'=>'date'],['key'=>'invoice_date','label'=>'Fecha de registro','type'=>'date'],
            ['key'=>'tax_id','label'=>'RIF','type'=>'text'],['key'=>'contact_name','label'=>'Proveedor','type'=>'text'],['key'=>'kind','label'=>'Tipo','type'=>'text'],
            ['key'=>'supplier_number','label'=>'N.º de factura','type'=>'text'],['key'=>'supplier_control','label'=>'N.º de control','type'=>'text'],['key'=>'affected','label'=>'Documento afectado','type'=>'text'],
            ['key'=>'name','label'=>'Registro interno','type'=>'text'],
            $money('total','Total con IVA'),$money('exempt','Exento'),$money('base','Base imponible'),['key'=>'rate','label'=>'Alícuota','type'=>'text'],$money('tax','IVA (crédito fiscal)'),
            $money('withheld','IVA retenido'),['key'=>'withholding_number','label'=>'Comprobante de retención','type'=>'text'],
            ['key'=>'state','label'=>'Estado','type'=>'text']],
        'rows'=>reportFiscalWithholdingColumns($db,reportFiscalBookRows($documents,true),$documents,$f['currency']),
        'summary'=>array_merge([['Moneda',$f['currency']],['Documentos',(string)count($documents)]],reportFiscalRateSummary($documents,$f['currency'])),
        'notes'=>reportFiscalNotes($documents,true)];
}
function reportAccountingVatSummary(PDO $db,array $f,array $options,int $limit): array
{
    $sides=['sales'=>reportFiscalDocuments($db,'customer',$f),'purchases'=>reportFiscalDocuments($db,'supplier',$f)];$rates=[];
    foreach($sides as $side=>$documents)foreach($documents as $d)foreach($d['rates'] as $rate=>$a){
        $rates[$rate]??=['sales_base'=>'0.00','sales_tax'=>'0.00','purchases_base'=>'0.00','purchases_tax'=>'0.00'];
        $rates[$rate][$side.'_base']=bcadd($rates[$rate][$side.'_base'],$a['base'],2);$rates[$rate][$side.'_tax']=bcadd($rates[$rate][$side.'_tax'],$a['tax'],2);
    }
    ksort($rates,SORT_NUMERIC);$rows=[];
    foreach($rates as $rate=>$a)$rows[]=['rate'=>bccomp((string)$rate,'0',2)===0?'Exento y no gravado':reportRateLabel((string)$rate)]+$a+['net'=>bcsub($a['sales_tax'],$a['purchases_tax'],2)];
    $debit=reportSum($rows,'sales_tax');$credit=reportSum($rows,'purchases_tax');$net=bcsub($debit,$credit,2);
    $received=reportWithholdingTotal($db,'customer',$f);$issued=reportWithholdingTotal($db,'supplier',$f);$payable=bcsub($net,$received,2);
    $money=static fn($k,$l)=>['key'=>$k,'label'=>$l,'type'=>'money','sum'=>true];
    $missing=0;foreach($sides as $documents)$missing+=count(array_filter($documents,static fn($d)=>$d['missing_rate']));
    return ['columns'=>[['key'=>'rate','label'=>'Alícuota','type'=>'text'],$money('sales_base','Base de ventas'),$money('sales_tax','Débito fiscal'),
            $money('purchases_base','Base de compras'),$money('purchases_tax','Crédito fiscal'),$money('net','Diferencia')],
        'rows'=>$rows,
        'summary'=>[['Moneda',$f['currency']],['Débito fiscal',reportNumber($debit)],['Crédito fiscal',reportNumber($credit)],
            bccomp($net,'0',2)>=0?['Cuota del período',reportNumber($net)]:['Excedente de crédito fiscal',reportNumber(bcmul($net,'-1',2))],
            ['IVA retenido por clientes',reportNumber($received)],bccomp($payable,'0',2)>=0?['IVA por pagar',reportNumber($payable)]:['Excedente para el próximo período',reportNumber(bcmul($payable,'-1',2))],
            ['Retenciones a proveedores por enterar',reportNumber($issued)]],
        'notes'=>array_merge($missing?[$missing.' documento(s) sin tasa registrada no se incluyen en los importes.']:[],
            ['Resumen informativo calculado con los libros de ventas y compras del período. Las retenciones se toman por la fecha de su comprobante. No incluye excedentes ni ajustes de períodos anteriores.'])];
}

/* ---------- Cuentas por cobrar y por pagar ---------- */

function reportAging(PDO $db,string $type,array $f): array
{
    $invoices=array_values(array_filter(outstandingInvoiceRows($db,$type,permissionWhere(permissionInvoiceResource($type),'i'),['contact_id'=>$f['contact_id']===''?null:$f['contact_id']]),
        static fn($r)=>$r['currency_code']===$f['currency']));
    $today=new DateTimeImmutable(reportToday());$buckets=['current'=>'Por vencer','d30'=>'1 a 30 días','d60'=>'31 a 60 días','d90'=>'61 a 90 días','older'=>'Más de 90 días'];
    $rows=[];
    foreach($invoices as $invoice){
        $due=$invoice['due_date']?:$invoice['invoice_date'];$days=(int)(new DateTimeImmutable($due))->diff($today)->format('%r%a');
        $bucket=$days<=0?'current':($days<=30?'d30':($days<=60?'d60':($days<=90?'d90':'older')));
        $row=['company_id'=>$invoice['company_id'],'contact_id'=>(int)$invoice['contact_id'],'contact_name'=>$invoice['contact_name'],'name'=>$invoice['name'],
            'control'=>$type==='customer'?($invoice['control_number']??''):($invoice['supplier_invoice_number']??''),
            'invoice_date'=>$invoice['invoice_date'],'due_date'=>$invoice['due_date'],'days'=>max(0,$days),'pending'=>$invoice['pending'],'balance'=>$invoice['balance']];
        foreach($buckets as $key=>$label)$row[$key]=$key===$bucket?$invoice['balance']:'0.00';
        $rows[]=$row;
    }
    $bucketColumns=[];foreach($buckets as $key=>$label)$bucketColumns[]=['key'=>$key,'label'=>$label,'type'=>'money','sum'=>true];
    $contactLabel=$type==='customer'?'Cliente':'Proveedor';
    if($f['group']==='contact'){
        $groups=[];
        foreach($rows as $row){$key=$row['company_id'].':'.$row['contact_id'];
            if(!isset($groups[$key]))$groups[$key]=['company_id'=>$row['company_id'],'contact_name'=>$row['contact_name'],'count'=>0,'balance'=>'0.00','pending'=>'0.00']+array_fill_keys(array_keys($buckets),'0.00');
            $groups[$key]['count']++;foreach(array_merge(array_keys($buckets),['balance','pending']) as $k)$groups[$key][$k]=bcadd($groups[$key][$k],$row[$k],2);}
        $rows=array_values($groups);usort($rows,static fn($a,$b)=>bccomp($b['balance'],$a['balance'],2)?:strnatcasecmp($a['contact_name'],$b['contact_name']));
        $columns=[['key'=>'contact_name','label'=>$contactLabel,'type'=>'text'],['key'=>'count','label'=>'Facturas','type'=>'number','decimals'=>0],...$bucketColumns,['key'=>'balance','label'=>'Saldo total','type'=>'money','sum'=>true]];
    } else {
        $columns=[['key'=>'contact_name','label'=>$contactLabel,'type'=>'text'],['key'=>'name','label'=>'Factura','type'=>'text'],['key'=>'control','label'=>$type==='customer'?'N.º de control':'N.º del proveedor','type'=>'text'],
            ['key'=>'invoice_date','label'=>'Fecha','type'=>'date'],['key'=>'due_date','label'=>'Vencimiento','type'=>'date'],['key'=>'days','label'=>'Días vencida','type'=>'number','decimals'=>0],
            ...$bucketColumns,['key'=>'balance','label'=>'Saldo','type'=>'money','sum'=>true]];
    }
    $pending=reportSum($rows,'pending');$overdue=bcsub(reportSum($rows,'balance'),reportSum($rows,'current'),2);
    return ['columns'=>$columns,'rows'=>$rows,
        'summary'=>array_merge([['Moneda',$f['currency']],['Saldo total',reportNumber(reportSum($rows,'balance'))],['Vencido',reportNumber($overdue)]],
            bccomp($pending,'0',2)>0?[['Pagos en proceso (aún sin confirmar)',reportNumber($pending)]]:[]),
        'notes'=>['Saldos a la fecha de hoy: total de cada factura menos notas de crédito y pagos confirmados. Los días se cuentan desde el vencimiento.',
            'Solo incluye facturas emitidas en '.$f['currency'].'. Los anticipos sin aplicar no se descuentan.']];
}
function reportAccountingReceivables(PDO $db,array $f,array $options,int $limit): array { return reportAging($db,'customer',$f); }
function reportAccountingPayables(PDO $db,array $f,array $options,int $limit): array { return reportAging($db,'supplier',$f); }

/* ---------- Estado de cuenta ---------- */

function reportStatement(PDO $db,string $type,array $f): array
{
    $where=permissionWhere(permissionInvoiceResource($type),'i');$contact=(int)$f['contact_id'];
    // Cargos: facturas; abonos: notas de crédito y pagos confirmados aplicados, en la moneda de la factura.
    $sql="SELECT * FROM (
        SELECT i.company_id,i.invoice_date AS movement_date,i.id AS sort_id,0 AS sort_kind,i.name AS document,
            CASE WHEN i.document_type='credit' THEN 'Nota de crédito' ELSE 'Factura' END AS kind,
            CASE WHEN i.document_type='credit' THEN COALESCE(o.name,'') ELSE '' END AS reference,
            CASE WHEN i.document_type='credit' THEN 0 ELSE i.total_amount END AS charge,
            CASE WHEN i.document_type='credit' THEN i.total_amount ELSE 0 END AS credit
        FROM accounting_invoices i LEFT JOIN accounting_invoices o ON o.id=i.reversal_of_id
        WHERE i.invoice_type=? AND i.contact_id=? AND i.status='posted' AND i.currency_code=? AND $where
        UNION ALL
        SELECT i.company_id,a.payment_date,a.id,1,COALESCE(p.name,'Pago'),'Pago',CONCAT(i.name,CASE WHEN COALESCE(a.reference,p.reference,'')<>'' THEN CONCAT(' · ',COALESCE(a.reference,p.reference)) ELSE '' END),
            0,a.amount
        FROM accounting_invoice_payments a JOIN accounting_invoices i ON i.id=a.invoice_id LEFT JOIN accounting_payments p ON p.id=a.payment_id
        WHERE i.invoice_type=? AND i.contact_id=? AND i.status='posted' AND a.status='settled' AND i.currency_code=? AND $where
    ) m WHERE movement_date<=? ORDER BY movement_date,sort_kind,sort_id";
    $q=$db->prepare($sql);$q->execute([$type,$contact,$f['currency'],$type,$contact,$f['currency'],$f['to']]);
    $opening='0.00';$rows=[];$balance=null;
    foreach($q->fetchAll() as $m){
        $delta=bcsub($m['charge'],$m['credit'],2);
        if($m['movement_date']<$f['from']){$opening=bcadd($opening,$delta,2);continue;}
        $balance=bcadd($balance??$opening,$delta,2);
        $rows[]=['company_id'=>$m['company_id'],'movement_date'=>$m['movement_date'],'kind'=>$m['kind'],'document'=>$m['document'],'reference'=>$m['reference'],
            'charge'=>$m['charge'],'credit'=>$m['credit'],'balance'=>$balance];
    }
    $final=$balance??$opening;
    return ['columns'=>[['key'=>'movement_date','label'=>'Fecha','type'=>'date'],['key'=>'kind','label'=>'Movimiento','type'=>'text'],['key'=>'document','label'=>'Documento','type'=>'text'],
            ['key'=>'reference','label'=>'Referencia','type'=>'text'],['key'=>'charge','label'=>'Cargos','type'=>'money','sum'=>true],['key'=>'credit','label'=>'Abonos','type'=>'money','sum'=>true],
            ['key'=>'balance','label'=>'Saldo','type'=>'money']],
        'rows'=>$rows,
        'summary'=>[['Moneda',$f['currency']],['Saldo inicial',reportNumber($opening)],['Cargos del período',reportNumber(reportSum($rows,'charge'))],['Abonos del período',reportNumber(reportSum($rows,'credit'))],['Saldo final',reportNumber($final)]],
        'notes'=>['Incluye facturas y notas de crédito registradas y pagos confirmados aplicados a facturas en '.$f['currency'].'. Los anticipos sin aplicar y los pagos en proceso no se incluyen.']];
}
function reportAccountingCustomerStatement(PDO $db,array $f,array $options,int $limit): array { return reportStatement($db,'customer',$f); }
function reportAccountingSupplierStatement(PDO $db,array $f,array $options,int $limit): array { return reportStatement($db,'supplier',$f); }

/* ---------- Dinero ---------- */

function reportTreasuryCategoryLabel(string $category,string $amount): string
{
    return match($category){'opening'=>'Saldo inicial','payment'=>bccomp($amount,'0',2)>=0?'Cobro':'Pago','movement'=>bccomp($amount,'0',2)>=0?'Otro ingreso':'Otro egreso',
        'transfer'=>'Transferencia interna','reversal'=>'Reversión',default=>$category};
}
function reportAccountingCashBook(PDO $db,array $f,array $options,int $limit): array
{
    $account=(int)$f['account_id'];$q=$db->prepare('SELECT currency_code FROM accounting_payment_accounts WHERE id=?');$q->execute([$account]);
    $currency=$q->fetchColumn()?:$f['currency'];
    $q=$db->prepare("SELECT e.id,e.company_id,e.movement_date,e.category,e.amount,COALESCE(p.name,t.name,'') AS document,COALESCE(p.reference,t.reference,'') AS reference,
            COALESCE(k.name,'') AS concept,COALESCE(c.name,'') AS contact,COALESCE(m.name,'') AS method
        FROM accounting_treasury_entries e LEFT JOIN accounting_payments p ON p.id=e.payment_id LEFT JOIN accounting_treasury_documents t ON t.id=e.document_id
        LEFT JOIN accounting_cash_concepts k ON k.id=e.concept_id LEFT JOIN contacts c ON c.id=e.contact_id LEFT JOIN accounting_payment_methods m ON m.id=e.method_id
        WHERE e.account_id=? AND e.currency_code=? AND e.movement_date<=? ORDER BY e.movement_date,e.id");
    $q->execute([$account,$currency,$f['to']]);
    $opening='0.00';$rows=[];$balance=null;
    foreach($q->fetchAll() as $e){
        // Igual que Ingresos y egresos: el saldo inicial registrado en la fecha inicial forma parte del saldo al inicio.
        if($e['movement_date']<$f['from']||($e['category']==='opening'&&$e['movement_date']===$f['from'])){$opening=bcadd($opening,$e['amount'],2);continue;}
        $balance=bcadd($balance??$opening,$e['amount'],2);$in=bccomp($e['amount'],'0',2)>=0;
        $rows[]=['company_id'=>$e['company_id'],'movement_date'=>$e['movement_date'],'document'=>$e['document'],'kind'=>reportTreasuryCategoryLabel($e['category'],$e['amount']),
            'concept'=>$e['concept'],'contact'=>$e['contact'],'method'=>$e['method'],'reference'=>$e['reference'],
            'income'=>$in?$e['amount']:'0.00','expense'=>$in?'0.00':bcmul($e['amount'],'-1',2),'balance'=>$balance];
    }
    $final=$balance??$opening;
    return ['columns'=>[['key'=>'movement_date','label'=>'Fecha','type'=>'date'],['key'=>'document','label'=>'Documento','type'=>'text'],['key'=>'kind','label'=>'Tipo','type'=>'text'],
            ['key'=>'concept','label'=>'Concepto','type'=>'text'],['key'=>'contact','label'=>'Contacto','type'=>'text'],['key'=>'method','label'=>'Medio de pago','type'=>'text'],
            ['key'=>'reference','label'=>'Referencia','type'=>'text'],['key'=>'income','label'=>'Entradas','type'=>'money','sum'=>true],['key'=>'expense','label'=>'Salidas','type'=>'money','sum'=>true],
            ['key'=>'balance','label'=>'Saldo','type'=>'money']],
        'rows'=>$rows,
        'summary'=>[['Moneda',$currency],['Saldo inicial',reportNumber($opening)],['Entradas',reportNumber(reportSum($rows,'income'))],['Salidas',reportNumber(reportSum($rows,'expense'))],['Saldo final',reportNumber($final)]],
        'notes'=>$currency!==$f['currency']?['La cuenta maneja solo '.$currency.'; el reporte usa esa moneda.']:[]];
}
function reportAccountingPaymentMethods(PDO $db,array $f,array $options,int $limit): array
{
    $flow='COALESCE(e.flow_amount,e.amount)';
    $direction=match($f['direction']){'inbound'=>" AND $flow>0",'outbound'=>" AND $flow<0",default=>''};
    $keys=match($f['group']){'account'=>['e.account_id'],'both'=>['e.method_id','e.account_id'],default=>['e.method_id']};
    $q=$db->prepare("SELECT e.company_id,".implode(',',$keys).",MAX(COALESCE(m.name,'Sin medio de pago')) AS method,MAX(COALESCE(a.name,'')) AS account,
            SUM(CASE WHEN $flow>0 THEN $flow ELSE 0 END) AS income,SUM(CASE WHEN $flow<0 THEN -$flow ELSE 0 END) AS expense,COUNT(*) AS movements
        FROM accounting_treasury_entries e LEFT JOIN accounting_payment_methods m ON m.id=e.method_id LEFT JOIN accounting_payment_accounts a ON a.id=e.account_id
        WHERE e.movement_date BETWEEN ? AND ? AND e.currency_code=? AND e.category IN ('payment','movement','reversal')$direction
        GROUP BY e.company_id,".implode(',',$keys)." HAVING SUM(ABS($flow))>0");
    $q->execute([$f['from'],$f['to'],$f['currency']]);$rows=$q->fetchAll();
    foreach($rows as &$row)$row['net']=bcsub($row['income'],$row['expense'],2);unset($row);
    reportSort($rows,$f['group']==='account'?['account']:['method','account']);
    $columns=[];if($f['group']!=='account')$columns[]=['key'=>'method','label'=>'Medio de pago','type'=>'text'];if($f['group']!=='method')$columns[]=['key'=>'account','label'=>'Caja o banco','type'=>'text'];
    if($f['direction']!=='outbound')$columns[]=['key'=>'income','label'=>'Entradas','type'=>'money','sum'=>true];
    if($f['direction']!=='inbound')$columns[]=['key'=>'expense','label'=>'Salidas','type'=>'money','sum'=>true];
    if($f['direction']==='all')$columns[]=['key'=>'net','label'=>'Neto','type'=>'money','sum'=>true];
    $columns[]=['key'=>'movements','label'=>'Movimientos','type'=>'number','decimals'=>0,'sum'=>true];
    return ['columns'=>$columns,'rows'=>$rows,'summary'=>[['Moneda',$f['currency']]],
        'notes'=>['Cobros, pagos, otros ingresos y egresos confirmados y sus reversiones, con la fecha del movimiento de dinero. Excluye transferencias internas y saldos iniciales.']];
}
function reportAccountingConcepts(PDO $db,array $f,array $options,int $limit): array
{
    $flow='COALESCE(e.flow_amount,e.amount)';$args=[$f['from'],$f['to'],$f['currency']];$account='';
    if($f['account_id']!==''){$account=' AND e.account_id=?';$args[]=(int)$f['account_id'];}
    $q=$db->prepare("SELECT e.company_id,e.concept_id,MAX(COALESCE(k.name,'Sin concepto')) AS concept,
            SUM(CASE WHEN $flow>0 THEN $flow ELSE 0 END) AS income,SUM(CASE WHEN $flow<0 THEN -$flow ELSE 0 END) AS expense,COUNT(*) AS movements
        FROM accounting_treasury_entries e LEFT JOIN accounting_cash_concepts k ON k.id=e.concept_id
        WHERE e.movement_date BETWEEN ? AND ? AND e.currency_code=? AND e.category IN ('payment','movement','reversal')$account
        GROUP BY e.company_id,e.concept_id HAVING SUM(ABS($flow))>0");
    $q->execute($args);$rows=$q->fetchAll();
    foreach($rows as &$row)$row['net']=bcsub($row['income'],$row['expense'],2);unset($row);
    usort($rows,static fn($a,$b)=>bccomp(bcadd($b['income'],$b['expense'],2),bcadd($a['income'],$a['expense'],2),2)?:strnatcasecmp($a['concept'],$b['concept']));
    $income=reportSum($rows,'income');$expense=reportSum($rows,'expense');
    return ['columns'=>[['key'=>'concept','label'=>'Concepto','type'=>'text'],['key'=>'income','label'=>'Ingresos','type'=>'money','sum'=>true],['key'=>'expense','label'=>'Egresos','type'=>'money','sum'=>true],
            ['key'=>'net','label'=>'Neto','type'=>'money','sum'=>true],['key'=>'movements','label'=>'Movimientos','type'=>'number','decimals'=>0,'sum'=>true]],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],['Ingresos',reportNumber($income)],['Egresos',reportNumber($expense)],['Diferencia',reportNumber(bcsub($income,$expense,2))]],
        'notes'=>['Usa los mismos movimientos que Ingresos y egresos: excluye transferencias internas y saldos iniciales. La diferencia no es el saldo de las cuentas ni la ganancia del negocio.']];
}

/* ---------- Retenciones e IGTF ---------- */

function reportWithholdingsReady(PDO $db): bool { require_once __DIR__.'/withholdings.php'; return withholdingReady($db); }

/** Agrega a las filas del libro el IVA retenido vigente de cada factura y su comprobante. */
function reportFiscalWithholdingColumns(PDO $db,array $rows,array $documents,string $currency): array
{
    $byInvoice=[];$documents=array_values($documents);$rows=array_values($rows);
    if($documents&&reportWithholdingsReady($db)){
        $ids=array_column($documents,'id');
        $q=$db->prepare("SELECT invoice_id,number,amount FROM accounting_withholdings WHERE kind='vat' AND status='posted' AND invoice_id IN (".implode(',',array_fill(0,count($ids),'?')).')');$q->execute($ids);
        foreach($q->fetchAll() as $w)$byInvoice[(int)$w['invoice_id']]=$w;
    }
    foreach($rows as $i=>&$row){
        $document=$documents[$i];$w=$byInvoice[(int)$document['id']]??null;
        $row['withheld']=$w&&$document['status']!=='cancel'?(reportConvertDocument($w['amount'],$document,$currency)??'0.00'):'0.00';
        $row['withholding_number']=$w['number']??'';
    }unset($row);
    return $rows;
}

/** Comprobantes vigentes del período con su factura. */
function reportWithholdingDocuments(PDO $db,string $kind,string $side,array $f): array
{
    if(!reportWithholdingsReady($db))return [];
    $q=$db->prepare("SELECT w.*,i.name AS invoice_name,i.invoice_date,i.control_number,i.supplier_invoice_number,i.supplier_control_number,i.supplier_invoice_date,i.total_amount,
            i.currency_primary_code,i.currency_alternate_code,i.exchange_rate,c.name AS contact_name,c.tax_id,d.code AS document_code
        FROM accounting_withholdings w JOIN accounting_invoices i ON i.id=w.invoice_id JOIN contacts c ON c.id=w.contact_id LEFT JOIN contact_document_types d ON d.id=c.document_type_id
        WHERE w.kind=? AND w.invoice_type=? AND w.status='posted' AND w.withholding_date BETWEEN ? AND ? AND ".permissionWhere(permissionInvoiceResource($side),'i').'
        ORDER BY w.withholding_date,w.number,w.id');
    $q->execute([$kind,$side,$f['from'],$f['to']]);return $q->fetchAll();
}
function reportWithholdingTotal(PDO $db,string $side,array $f): string
{
    if(!permissionHas(permissionInvoiceResource($side),'read'))return '0.00';
    $total='0.00';foreach(reportWithholdingDocuments($db,'vat',$side,$f) as $w)$total=bcadd($total,reportConvertDocument($w['amount'],$w,$f['currency'])??'0.00',2);
    return $total;
}
function reportWithholdingRows(PDO $db,string $kind,array $f): array
{
    $side=$f['side']==='customer'?'customer':'supplier';
    if(!permissionHas(permissionInvoiceResource($side),'read'))return [[],['Tu grupo de acceso no puede consultar las facturas de '.($side==='customer'?'clientes':'proveedores').'.']];
    $rows=[];$missing=0;
    foreach(reportWithholdingDocuments($db,$kind,$side,$f) as $w){
        $convert=static function(string $amount)use($w,$f,&$missing){$value=reportConvertDocument($amount,$w,$f['currency']);return $value??'0.00';};
        $noRate=reportConvertDocument('1.00',$w,$f['currency'])===null;if($noRate)$missing++;
        $rows[]=['company_id'=>$w['company_id'],'withholding_date'=>$w['withholding_date'],'number'=>$w['number'],'period'=>substr($w['withholding_date'],5,2).'/'.substr($w['withholding_date'],0,4),
            'tax_id'=>reportTaxId($w),'contact_name'=>$w['contact_name'],
            'invoice_number'=>$side==='supplier'?($w['supplier_invoice_number']?:$w['invoice_name']):$w['invoice_name'],
            'invoice_control'=>$side==='supplier'?($w['supplier_control_number']??''):($w['control_number']??''),
            'invoice_date'=>$side==='supplier'&&$w['supplier_invoice_date']?$w['supplier_invoice_date']:$w['invoice_date'],
            'total'=>$convert($w['total_amount']),'base'=>$convert($w['base_amount']),'tax'=>$convert($w['tax_amount']),'rate'=>reportRateLabel($w['rate']),
            'concept'=>$w['concept_name']??'','subtrahend'=>$convert($w['subtrahend']),'amount'=>$convert($w['amount']),'state'=>$noRate?'Sin tasa':''];
    }
    $notes=$missing?[$missing.' comprobante(s) de facturas sin tasa figuran con importe cero («Sin tasa»).']:[];
    $notes[]='Cada importe se convierte con la tasa de su factura. Las retenciones anuladas no se incluyen.';
    return [$rows,$notes];
}
function reportAccountingVatWithholdings(PDO $db,array $f,array $options,int $limit): array
{
    [$rows,$notes]=reportWithholdingRows($db,'vat',$f);$money=static fn($k,$l,$sum=true)=>['key'=>$k,'label'=>$l,'type'=>'money','sum'=>$sum];
    return ['columns'=>[['key'=>'withholding_date','label'=>'Fecha','type'=>'date'],['key'=>'number','label'=>'Comprobante','type'=>'text'],['key'=>'period','label'=>'Período','type'=>'text'],
            ['key'=>'tax_id','label'=>'RIF','type'=>'text'],['key'=>'contact_name','label'=>$f['side']==='customer'?'Cliente':'Proveedor','type'=>'text'],
            ['key'=>'invoice_number','label'=>'N.º de factura','type'=>'text'],['key'=>'invoice_control','label'=>'N.º de control','type'=>'text'],['key'=>'invoice_date','label'=>'Fecha de la factura','type'=>'date'],
            $money('total','Total de la factura'),$money('base','Base imponible'),$money('tax','IVA'),['key'=>'rate','label'=>'% retenido','type'=>'text'],$money('amount','IVA retenido'),
            ['key'=>'state','label'=>'Estado','type'=>'text']],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],['Comprobantes',(string)count($rows)],['IVA retenido',reportNumber(reportSum($rows,'amount'))]],'notes'=>$notes];
}
function reportAccountingIslrWithholdings(PDO $db,array $f,array $options,int $limit): array
{
    [$rows,$notes]=reportWithholdingRows($db,'islr',$f);$money=static fn($k,$l,$sum=true)=>['key'=>$k,'label'=>$l,'type'=>'money','sum'=>$sum];
    $concepts=[];foreach($rows as $r){$concepts[$r['concept']]=bcadd($concepts[$r['concept']]??'0.00',$r['amount'],2);}ksort($concepts);
    return ['columns'=>[['key'=>'withholding_date','label'=>'Fecha','type'=>'date'],['key'=>'number','label'=>'Comprobante','type'=>'text'],
            ['key'=>'tax_id','label'=>'RIF','type'=>'text'],['key'=>'contact_name','label'=>$f['side']==='customer'?'Cliente':'Proveedor','type'=>'text'],
            ['key'=>'invoice_number','label'=>'N.º de factura','type'=>'text'],['key'=>'invoice_control','label'=>'N.º de control','type'=>'text'],
            ['key'=>'concept','label'=>'Concepto','type'=>'text'],$money('base','Base de la retención'),['key'=>'rate','label'=>'Porcentaje','type'=>'text'],
            $money('subtrahend','Sustraendo'),$money('amount','ISLR retenido'),['key'=>'state','label'=>'Estado','type'=>'text']],
        'rows'=>$rows,'summary'=>array_merge([['Moneda',$f['currency']],['Comprobantes',(string)count($rows)]],array_map(static fn($k,$v)=>[$k?:'Sin concepto',reportNumber($v)],array_keys($concepts),$concepts)),'notes'=>$notes];
}
function reportAccountingIgtf(PDO $db,array $f,array $options,int $limit): array
{
    $money=static fn($k,$l,$sum=true)=>['key'=>$k,'label'=>$l,'type'=>'money','sum'=>$sum];
    $columns=[['key'=>'payment_date','label'=>'Fecha','type'=>'date'],['key'=>'name','label'=>'Pago','type'=>'text'],['key'=>'contact_name','label'=>'Contacto','type'=>'text'],
        ['key'=>'kind','label'=>'Tipo','type'=>'text'],['key'=>'account_name','label'=>'Caja o banco','type'=>'text'],['key'=>'currency_code','label'=>'Moneda del pago','type'=>'text'],
        $money('amount','Importe del pago',false),['key'=>'rate','label'=>'Porcentaje','type'=>'text'],$money('igtf_original','IGTF en la moneda del pago',false),$money('igtf','IGTF'),['key'=>'state','label'=>'Estado','type'=>'text']];
    if(!reportWithholdingsReady($db))return ['columns'=>$columns,'rows'=>[],'notes'=>['Falta aplicar la migración de retenciones e IGTF.']];
    $params=[$f['from'],$f['to']];$where='';
    if($f['direction']!=='all'){$where=' AND p.direction=?';$params[]=$f['direction'];}
    $q=$db->prepare("SELECT p.*,c.name AS contact_name,a.name AS account_name FROM accounting_payments p JOIN contacts c ON c.id=p.contact_id JOIN accounting_payment_accounts a ON a.id=p.account_id
        WHERE p.status='settled' AND p.igtf_amount>0 AND p.payment_date BETWEEN ? AND ?".$where.' ORDER BY p.payment_date,p.id');$q->execute($params);
    $rows=[];$missing=0;
    foreach($q->fetchAll() as $p){
        $doc=['currency_code'=>$p['currency_code'],'currency_primary_code'=>$p['primary_code'],'currency_alternate_code'=>$p['alternate_code'],'exchange_rate'=>$p['exchange_rate']];
        $converted=reportConvertDocument($p['igtf_amount'],$doc,$f['currency']);if($converted===null)$missing++;
        $rows[]=['company_id'=>$p['company_id'],'payment_date'=>$p['payment_date'],'name'=>$p['name'],'contact_name'=>$p['contact_name'],'kind'=>$p['direction']==='inbound'?'Percibido':'Pagado',
            'account_name'=>$p['account_name'],'currency_code'=>$p['currency_code'],'amount'=>$p['amount'],'rate'=>reportRateLabel((string)$p['igtf_rate']),
            'igtf_original'=>$p['igtf_amount'],'igtf'=>$converted??'0.00','state'=>$converted===null?'Sin tasa':''];
    }
    $collected='0.00';$paid='0.00';foreach($rows as $r)if($r['kind']==='Percibido')$collected=bcadd($collected,$r['igtf'],2);else $paid=bcadd($paid,$r['igtf'],2);
    return ['columns'=>$columns,'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],['IGTF percibido',reportNumber($collected)],['IGTF pagado',reportNumber($paid)]],
        'notes'=>array_merge($missing?[$missing.' pago(s) sin tasa figuran con IGTF cero en la moneda del reporte.']:[],['Solo pagos confirmados. Los pagos revertidos no se incluyen. Cada IGTF se convierte con la tasa del pago.'])];
}

