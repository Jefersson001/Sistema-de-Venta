<?php
declare(strict_types=1);
require_once __DIR__.'/reports-sales.php';

/*
 * Reportes de Compras.
 * «Compras» son las facturas de proveedor registradas menos sus notas de crédito, en la fecha de registro.
 * Cada documento se convierte a la moneda elegida con la tasa conservada en él.
 */

function reportPurchaseSupplierOptions(PDO $db): array
{
    $q=$db->query('SELECT c.id,MAX(c.name) AS name FROM contacts c JOIN purchase_orders o ON o.supplier_id=c.id WHERE '.permissionWhere('compras.orders','o').' GROUP BY c.id ORDER BY name,c.id');
    $list=$q->fetchAll(PDO::FETCH_KEY_PAIR);
    if(permissionHas('contabilidad.supplier_invoices'))$list+=reportSupplierOptions($db);
    asort($list,SORT_NATURAL|SORT_FLAG_CASE);return $list;
}
function reportPurchasedProductOptions(PDO $db): array
{
    return $db->query('SELECT p.id,MAX(p.name) AS name FROM inventory_products p JOIN purchase_order_lines l ON l.product_id=p.id GROUP BY p.id ORDER BY name,p.id')->fetchAll(PDO::FETCH_KEY_PAIR);
}

function reportCatalogCompras(): array
{
    $currency=['type'=>'select','name'=>'currency','label'=>'Moneda','source'=>'reportMoneyCurrencies','required'=>true,'default'=>'first','hint'=>'Cada documento se convierte con la tasa registrada en él.'];
    $orderCurrency=['type'=>'select','name'=>'currency','label'=>'Moneda','source'=>'reportMoneyCurrencies','required'=>true,'default'=>'first','hint'=>'Incluye las órdenes emitidas en esta moneda.'];
    $supplier=['type'=>'select','name'=>'supplier_id','label'=>'Proveedor','source'=>'reportPurchaseSupplierOptions','all'=>'Todos los proveedores'];
    $invoices=[['contabilidad.supplier_invoices','read']];
    return [
        ['key'=>'purchase_period','group'=>'Compras','title'=>'Compras por período','resource'=>'compras.orders','requires'=>$invoices,
            'description'=>'Facturado por proveedores por día, semana o mes, descontando las notas de crédito.',
            'filters'=>[['type'=>'date_range'],$currency,['type'=>'choice','name'=>'group','label'=>'Agrupar por','options'=>['day'=>'Día','week'=>'Semana','month'=>'Mes'],'default'=>'month'],$supplier],
            'run'=>'reportPurchasePeriod'],
        ['key'=>'purchase_supplier','group'=>'Compras','title'=>'Compras por proveedor','resource'=>'compras.orders','requires'=>$invoices,
            'description'=>'Proveedores ordenados por lo comprado en el período y su participación en el total.',
            'filters'=>[['type'=>'date_range'],$currency],'run'=>'reportPurchaseSupplier'],
        ['key'=>'purchase_product','group'=>'Compras','title'=>'Compras por producto','resource'=>'compras.orders','requires'=>$invoices,
            'description'=>'Cantidad e importe comprado de cada producto con su costo unitario promedio.',
            'filters'=>[['type'=>'date_range'],$currency,['type'=>'category'],$supplier],'run'=>'reportPurchaseProduct'],
        ['key'=>'purchase_prices','group'=>'Compras','title'=>'Precios de compra por producto','resource'=>'compras.orders','requires'=>$invoices,
            'description'=>'Último precio, mínimo, máximo y promedio pagado a cada proveedor por cada producto.',
            'filters'=>[['type'=>'date_range'],$currency,['type'=>'select','name'=>'product_id','label'=>'Producto','source'=>'reportPurchasedProductOptions','all'=>'Todos los productos'],$supplier],
            'run'=>'reportPurchasePrices'],
        ['key'=>'pending_purchases','group'=>'Seguimiento','title'=>'Órdenes de compra pendientes','resource'=>'compras.orders',
            'description'=>'Órdenes confirmadas con productos por recibir o importes por facturar, y su atraso respecto a la fecha prevista.',
            'filters'=>[['type'=>'choice','name'=>'pending','label'=>'Mostrar','options'=>['any'=>'Por recibir o por facturar','receipt'=>'Solo por recibir','invoice'=>'Solo por facturar','late'=>'Solo atrasadas'],'default'=>'any'],$supplier,$orderCurrency],
            'run'=>'reportPurchasePending'],
        ['key'=>'purchase_returns','group'=>'Seguimiento','title'=>'Devoluciones y notas de crédito de proveedores','resource'=>'compras.orders','requires'=>$invoices,
            'description'=>'Notas de crédito recibidas de proveedores con su motivo y la factura que corrigen.',
            'filters'=>[['type'=>'date_range'],$currency,$supplier],'run'=>'reportPurchaseReturns'],
    ];
}

function reportPurchaseLines(PDO $db,array $f): array { return reportInvoiceLines($db,$f,'supplier'); }
function reportPurchaseNotes(array $lines,array $extra=[]): array
{
    $missing=count(array_unique(array_column(array_filter($lines,static fn($l)=>$l['missing_rate']),'id')));
    return array_merge($missing?[$missing.' documento(s) en otra moneda no tienen tasa registrada y no suman importes.']:[],
        ['Facturas de proveedor registradas menos notas de crédito, por la fecha de registro. Los importes no incluyen IVA salvo la columna Total.'],$extra);
}
function reportPurchasePeriod(PDO $db,array $f,array $options,int $limit): array
{
    $result=reportSalesPeriod($db,$f+['salesperson_id'=>''],$options,$limit,'supplier');
    return $result;
}
function reportPurchaseSupplier(PDO $db,array $f,array $options,int $limit): array
{
    $lines=reportPurchaseLines($db,$f);$contacts=[];
    if($lines){$ids=array_values(array_unique(array_map('intval',array_column($lines,'contact_id'))));
        $q=$db->prepare('SELECT c.id,c.name,c.tax_id,d.code AS document_code FROM contacts c LEFT JOIN contact_document_types d ON d.id=c.document_type_id WHERE c.id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$q->execute($ids);
        foreach($q->fetchAll() as $c)$contacts[(int)$c['id']]=$c;}
    $rows=reportSalesGroup($lines,static fn($l)=>$l['contact_id'],static fn($l)=>['contact_name'=>$contacts[(int)$l['contact_id']]['name']??'','tax_id'=>reportTaxId($contacts[(int)$l['contact_id']]??[])]);
    usort($rows,static fn($a,$b)=>bccomp($b['base'],$a['base'],2)?:strnatcasecmp($a['contact_name'],$b['contact_name']));reportShare($rows);
    return ['columns'=>[['key'=>'contact_name','label'=>'Proveedor','type'=>'text'],['key'=>'tax_id','label'=>'RIF','type'=>'text'],
            ['key'=>'invoice_count','label'=>'Facturas','type'=>'number','decimals'=>0,'sum'=>true],['key'=>'base','label'=>'Compras netas','type'=>'money','sum'=>true],
            ['key'=>'tax','label'=>'IVA','type'=>'money','sum'=>true],['key'=>'total','label'=>'Total con IVA','type'=>'money','sum'=>true],['key'=>'share','label'=>'% del total','type'=>'number']],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],['Proveedores',(string)count($rows)],['Compras netas',reportNumber(reportSum($rows,'base'))]],'notes'=>reportPurchaseNotes($lines)];
}
function reportPurchaseProduct(PDO $db,array $f,array $options,int $limit): array
{
    $lines=reportPurchaseLines($db,$f);$products=[];
    if($lines){$ids=array_values(array_unique(array_map('intval',array_column($lines,'product_id'))));
        $q=$db->prepare('SELECT id,category_id FROM inventory_products WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$q->execute($ids);$products=$q->fetchAll(PDO::FETCH_KEY_PAIR);}
    if($f['category_id']!==''){$allowed=reportCategoryIds($db,(int)$f['category_id']);$lines=array_values(array_filter($lines,static fn($l)=>in_array((int)($products[(int)$l['product_id']]??0),$allowed,true)));}
    $categories=$options['category']??[];
    $rows=reportSalesGroup($lines,static fn($l)=>$l['product_id'],static fn($l)=>['product_name'=>$l['product_name'],'category'=>$categories[(int)($products[(int)$l['product_id']]??0)]??'']);
    foreach($rows as &$row)$row['unit']=reportDivide($row['base'],$row['quantity']);unset($row);
    usort($rows,static fn($a,$b)=>bccomp($b['base'],$a['base'],2)?:strnatcasecmp($a['product_name'],$b['product_name']));reportShare($rows);
    return ['columns'=>[['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'category','label'=>'Categoría','type'=>'text'],
            ['key'=>'quantity','label'=>'Cantidad','type'=>'number','sum'=>true],['key'=>'unit','label'=>'Costo unitario promedio','type'=>'money'],
            ['key'=>'base','label'=>'Compras netas','type'=>'money','sum'=>true],['key'=>'share','label'=>'% del total','type'=>'number']],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],['Productos',(string)count($rows)],['Compras netas',reportNumber(reportSum($rows,'base'))]],
        'notes'=>reportPurchaseNotes($lines,['La cantidad es la facturada, en la unidad de compra de cada línea.'])];
}
function reportPurchasePrices(PDO $db,array $f,array $options,int $limit): array
{
    $lines=array_values(array_filter(reportPurchaseLines($db,$f),static fn($l)=>$l['document_type']==='invoice'&&!$l['missing_rate']&&bccomp($l['quantity'],'0',2)>0));
    $names=$options['supplier_id']??[];$groups=[];
    usort($lines,static fn($a,$b)=>strcmp($a['invoice_date'],$b['invoice_date'])?:($a['id']<=>$b['id']));
    foreach($lines as $l){
        $price=reportDivide($l['base'],$l['quantity']);$k=$l['company_id'].':'.$l['product_id'].':'.$l['contact_id'];
        $groups[$k]??=['company_id'=>$l['company_id'],'product_name'=>$l['product_name'],'supplier'=>$names[(int)$l['contact_id']]??'','purchases'=>0,'quantity'=>'0.00','base'=>'0.00','min'=>$price,'max'=>$price];
        $g=&$groups[$k];$g['purchases']++;$g['quantity']=bcadd($g['quantity'],$l['quantity'],2);$g['base']=bcadd($g['base'],$l['base'],2);
        if(bccomp($price,$g['min'],2)<0)$g['min']=$price;if(bccomp($price,$g['max'],2)>0)$g['max']=$price;
        $g['last']=$price;$g['last_date']=$l['invoice_date'];unset($g);
    }
    $rows=array_values($groups);
    foreach($rows as &$row){$row['average']=reportDivide($row['base'],$row['quantity']);$row['variation']=reportPercent(bcsub($row['max'],$row['min'],2),$row['min']);}unset($row);
    reportSort($rows,['product_name','supplier']);
    return ['columns'=>[['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'supplier','label'=>'Proveedor','type'=>'text'],['key'=>'purchases','label'=>'Compras','type'=>'number','decimals'=>0],
            ['key'=>'last_date','label'=>'Última compra','type'=>'date'],['key'=>'last','label'=>'Último precio','type'=>'money'],['key'=>'min','label'=>'Mínimo','type'=>'money'],
            ['key'=>'max','label'=>'Máximo','type'=>'money'],['key'=>'average','label'=>'Promedio ponderado','type'=>'money'],['key'=>'variation','label'=>'Variación %','type'=>'number']],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']]],
        'notes'=>['Precio unitario sin IVA de cada factura registrada, en la unidad de compra. La variación compara el máximo con el mínimo. No incluye notas de crédito ni documentos sin tasa.']];
}
function reportPurchaseReturns(PDO $db,array $f,array $options,int $limit): array
{
    $args=[$f['from'],$f['to']];$supplier='';
    if($f['supplier_id']!==''){$supplier=' AND i.contact_id=?';$args[]=(int)$f['supplier_id'];}
    $q=$db->prepare("SELECT i.id,i.company_id,i.name,i.invoice_date,i.supplier_invoice_number,i.credit_reason,i.total_amount,i.base_amount,i.currency_code,i.currency_primary_code,i.currency_alternate_code,i.exchange_rate,
            c.name AS contact_name,o.name AS original_name,o.supplier_invoice_number AS original_number
        FROM accounting_invoices i JOIN contacts c ON c.id=i.contact_id LEFT JOIN accounting_invoices o ON o.id=i.reversal_of_id
        WHERE i.invoice_type='supplier' AND i.document_type='credit' AND i.status='posted' AND i.invoice_date BETWEEN ? AND ?$supplier AND ".permissionWhere('contabilidad.supplier_invoices','i').'
        ORDER BY i.invoice_date,i.id');
    $q->execute($args);$rows=[];$missing=0;
    foreach($q->fetchAll() as $r){
        $base=reportConvertDocument($r['base_amount'],$r,$f['currency']);$total=reportConvertDocument($r['total_amount'],$r,$f['currency']);
        if($base===null||$total===null){$missing++;$base=$total='0.00';}
        $rows[]=['company_id'=>$r['company_id'],'invoice_date'=>$r['invoice_date'],'name'=>$r['name'],'supplier_number'=>$r['supplier_invoice_number'],
            'original'=>trim(($r['original_name']??'').($r['original_number']?' · '.$r['original_number']:'')),'contact_name'=>$r['contact_name'],'reason'=>$r['credit_reason'],'base'=>$base,'total'=>$total];
    }
    $purchases=reportSum(reportPurchaseLines($db,$f),'base');$returns=reportSum($rows,'base');$gross=bcadd($purchases,$returns,2);
    return ['columns'=>[['key'=>'invoice_date','label'=>'Fecha','type'=>'date'],['key'=>'name','label'=>'Nota de crédito','type'=>'text'],['key'=>'supplier_number','label'=>'N.º del proveedor','type'=>'text'],
            ['key'=>'original','label'=>'Factura corregida','type'=>'text'],['key'=>'contact_name','label'=>'Proveedor','type'=>'text'],['key'=>'reason','label'=>'Motivo','type'=>'text'],
            ['key'=>'base','label'=>'Base','type'=>'money','sum'=>true],['key'=>'total','label'=>'Total con IVA','type'=>'money','sum'=>true]],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],['Notas de crédito',(string)count($rows)],['Devuelto sobre lo comprado',bccomp($gross,'0',2)>0?reportNumber(reportPercent($returns,$gross)).' %':'—']],
        'notes'=>array_merge($missing?[$missing.' nota(s) sin tasa registrada no suman importes.']:[],['Una nota de crédito corrige el importe de una factura; la mercancía devuelta se registra aparte en Inventario.'])];
}
function reportPurchasePending(PDO $db,array $f,array $options,int $limit): array
{
    $args=[$f['currency']];$where='';
    if($f['supplier_id']!==''){$where=' AND o.supplier_id=?';$args[]=(int)$f['supplier_id'];}
    $q=$db->prepare("SELECT o.id,o.company_id,o.name,o.order_date,o.expected_date,o.supplier_reference,o.total_amount,c.name AS contact_name
        FROM purchase_orders o JOIN contacts c ON c.id=o.supplier_id
        WHERE o.status='purchase' AND o.currency_code=?$where AND ".permissionWhere('compras.orders','o').' ORDER BY COALESCE(o.expected_date,o.order_date),o.id');
    $q->execute($args);$rows=[];$today=reportToday();
    foreach($q->fetchAll() as $order){
        $receive='0.00';$invoice='0.00';$goods=false;
        foreach(commerceLineProgress($db,'purchase',(int)$order['id']) as $line){
            if($line['product_type']==='goods'){$goods=true;$receive=bcadd($receive,$line['pending'],2);}
            $remaining=bcsub($line['quantity'],(string)$line['invoiced'],2);if(bccomp($remaining,'0',2)>0)$invoice=bcadd($invoice,commerceAmounts($remaining,$line['unit_price'],(string)($line['tax_rate']??'0'))['total_amount'],2);
        }
        $late=$order['expected_date']!==null&&$order['expected_date']<$today&&bccomp($receive,'0',2)>0;
        $show=match($f['pending']){'receipt'=>bccomp($receive,'0',2)>0,'invoice'=>bccomp($invoice,'0',2)>0,'late'=>$late,default=>bccomp($receive,'0',2)>0||bccomp($invoice,'0',2)>0};
        if(!$show)continue;
        $rows[]=['company_id'=>$order['company_id'],'name'=>$order['name'],'order_date'=>$order['order_date'],'expected_date'=>$order['expected_date'],'contact_name'=>$order['contact_name'],
            'reference'=>$order['supplier_reference'],'total'=>$order['total_amount'],'receive'=>$goods?$receive:'','invoice'=>$invoice,
            'late'=>$late?(int)(new DateTimeImmutable($order['expected_date']))->diff(new DateTimeImmutable($today))->format('%a'):''];
        if(count($rows)>$limit)break;
    }
    return ['columns'=>[['key'=>'name','label'=>'Orden','type'=>'text'],['key'=>'order_date','label'=>'Fecha','type'=>'date'],['key'=>'expected_date','label'=>'Llegada prevista','type'=>'date'],
            ['key'=>'late','label'=>'Días de atraso','type'=>'number','decimals'=>0],['key'=>'contact_name','label'=>'Proveedor','type'=>'text'],['key'=>'reference','label'=>'Referencia del proveedor','type'=>'text'],
            ['key'=>'total','label'=>'Total de la orden','type'=>'money','sum'=>true],['key'=>'receive','label'=>'Unidades por recibir','type'=>'number','sum'=>true],['key'=>'invoice','label'=>'Por facturar (con IVA)','type'=>'money','sum'=>true]],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],['Órdenes',(string)count($rows)],['Atrasadas',(string)count(array_filter($rows,static fn($r)=>$r['late']!==''))]],
        'notes'=>['Órdenes confirmadas a hoy. Por recibir considera las recepciones validadas y sus devoluciones; está atrasada si pasó la llegada prevista y falta mercancía. Las unidades son las de compra.']];
}
