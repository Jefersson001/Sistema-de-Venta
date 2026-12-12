<?php
declare(strict_types=1);
require_once __DIR__.'/reports-accounting.php';
require_once __DIR__.'/workflow-repository.php';

/*
 * Reportes de Ventas.
 * «Ventas» son las facturas de cliente registradas menos sus notas de crédito, en la fecha de cada documento.
 * Cada documento se convierte a la moneda elegida con la tasa conservada en él.
 */

function reportSellerOptions(PDO $db): array
{
    $q=$db->query('SELECT c.id,MAX(c.name) AS name FROM contacts c JOIN sales_quotations q ON q.salesperson_id=c.id WHERE '.permissionWhere('ventas.orders','q').' GROUP BY c.id ORDER BY name,c.id');
    return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}
function reportSalesCustomerOptions(PDO $db): array
{
    $q=$db->query("SELECT c.id,MAX(c.name) AS name FROM contacts c JOIN sales_quotations q ON q.customer_id=c.id WHERE ".permissionWhere('ventas.orders','q').' GROUP BY c.id ORDER BY name,c.id');
    return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}

function reportCatalogVentas(): array
{
    $currency=['type'=>'select','name'=>'currency','label'=>'Moneda','source'=>'reportMoneyCurrencies','required'=>true,'default'=>'first',
        'hint'=>'Cada documento se convierte con la tasa registrada en él.'];
    $orderCurrency=['type'=>'select','name'=>'currency','label'=>'Moneda','source'=>'reportMoneyCurrencies','required'=>true,'default'=>'first','hint'=>'Incluye las órdenes emitidas en esta moneda.'];
    $seller=['type'=>'select','name'=>'salesperson_id','label'=>'Vendedor','source'=>'reportSellerOptions','all'=>'Todos los vendedores'];
    $invoices=[['contabilidad.customer_invoices','read']];
    return [
        ['key'=>'sales_period','group'=>'Ventas','title'=>'Ventas por período','resource'=>'ventas.orders','requires'=>$invoices,
            'description'=>'Facturado por día, semana o mes, descontando las notas de crédito.',
            'filters'=>[['type'=>'date_range'],$currency,['type'=>'choice','name'=>'group','label'=>'Agrupar por','options'=>['day'=>'Día','week'=>'Semana','month'=>'Mes'],'default'=>'day'],$seller],
            'run'=>'reportSalesPeriod'],
        ['key'=>'sales_customer','group'=>'Ventas','title'=>'Ventas por cliente','resource'=>'ventas.orders','requires'=>$invoices,
            'description'=>'Clientes ordenados por lo facturado en el período y su participación en el total.',
            'filters'=>[['type'=>'date_range'],$currency,$seller],'run'=>'reportSalesCustomer'],
        ['key'=>'sales_product','group'=>'Ventas','title'=>'Ventas por producto','resource'=>'ventas.orders','requires'=>$invoices,
            'description'=>'Cantidad e importe vendido de cada producto; con permiso de costos, también el costo y el margen.',
            'filters'=>[['type'=>'date_range'],$currency,['type'=>'category'],$seller],'run'=>'reportSalesProduct'],
        ['key'=>'sales_seller','group'=>'Ventas','title'=>'Ventas por vendedor','resource'=>'ventas.orders','requires'=>$invoices,
            'description'=>'Facturado por cada vendedor, con sus clientes atendidos y la comisión incluida en los precios.',
            'filters'=>[['type'=>'date_range'],$currency],'run'=>'reportSalesSeller'],
        ['key'=>'pending_orders','group'=>'Seguimiento','title'=>'Órdenes pendientes','resource'=>'ventas.orders',
            'description'=>'Órdenes de venta confirmadas con productos por entregar o importes por facturar.',
            'filters'=>[['type'=>'choice','name'=>'pending','label'=>'Mostrar','options'=>['any'=>'Por entregar o por facturar','delivery'=>'Solo por entregar','invoice'=>'Solo por facturar'],'default'=>'any'],
                ['type'=>'select','name'=>'customer_id','label'=>'Cliente','source'=>'reportSalesCustomerOptions','all'=>'Todos los clientes'],$seller,$orderCurrency],
            'run'=>'reportSalesPendingOrders'],
        ['key'=>'quotations','group'=>'Seguimiento','title'=>'Cotizaciones','resource'=>'ventas.orders',
            'description'=>'Cotizaciones del período con su estado y la tasa de conversión en ventas.',
            'filters'=>[['type'=>'date_range'],['type'=>'choice','name'=>'state','label'=>'Estado','options'=>['all'=>'Todas','open'=>'Abiertas (borrador y enviadas)','won'=>'Confirmadas como venta','lost'=>'Canceladas'],'default'=>'all'],$seller,$orderCurrency],
            'run'=>'reportSalesQuotations'],
        ['key'=>'returns','group'=>'Seguimiento','title'=>'Devoluciones y notas de crédito','resource'=>'ventas.orders','requires'=>$invoices,
            'description'=>'Notas de crédito de clientes del período con su motivo y la factura que corrigen.',
            'filters'=>[['type'=>'date_range'],$currency,$seller],'run'=>'reportSalesReturns'],
    ];
}

/* ---------- Ventas facturadas ---------- */

/** Líneas facturadas del período por factura y producto, convertidas y con signo (las notas de crédito restan). */
function reportSalesLines(PDO $db,array $f): array { return reportInvoiceLines($db,$f,'customer'); }
/** Líneas de facturas registradas de clientes o proveedores, por factura y producto, convertidas y con signo. */
function reportInvoiceLines(PDO $db,array $f,string $type): array
{
    $args=[$type,$f['from'],$f['to']];$seller='';
    if(($f['salesperson_id']??'')!==''){$seller=' AND i.salesperson_id=?';$args[]=(int)$f['salesperson_id'];}
    if(($f['supplier_id']??'')!==''){$seller.=' AND i.contact_id=?';$args[]=(int)$f['supplier_id'];}
    if(($f['product_id']??'')!==''){$seller.=' AND l.product_id=?';$args[]=(int)$f['product_id'];}
    $q=$db->prepare("SELECT i.id,MAX(i.company_id) AS company_id,MAX(i.invoice_date) AS invoice_date,MAX(i.document_type) AS document_type,MAX(i.contact_id) AS contact_id,MAX(i.salesperson_id) AS salesperson_id,
            MAX(i.currency_code) AS currency_code,MAX(i.currency_primary_code) AS currency_primary_code,MAX(i.currency_alternate_code) AS currency_alternate_code,MAX(i.exchange_rate) AS exchange_rate,
            l.product_id,MAX(l.product_name) AS product_name,SUM(l.quantity) AS quantity,SUM(l.base_amount) AS base,SUM(l.tax_amount) AS tax,SUM(l.total_amount) AS total,
            SUM(COALESCE(l.unit_cost,0)*l.quantity) AS cost,SUM(COALESCE(l.commission_unit_amount,0)*l.quantity) AS commission
        FROM accounting_invoices i JOIN accounting_invoice_lines l ON l.invoice_id=i.id
        WHERE i.invoice_type=? AND i.status='posted' AND i.invoice_date BETWEEN ? AND ?$seller AND ".permissionWhere(permissionInvoiceResource($type),'i').'
        GROUP BY i.id,l.product_id ORDER BY i.id');
    $q->execute($args);$rows=[];
    foreach($q->fetchAll() as $line){
        $sign=$line['document_type']==='credit'?'-1':'1';$line['missing_rate']=false;
        foreach(['base','tax','total','cost','commission'] as $key){
            $value=reportConvertDocument(bcadd((string)$line[$key],'0',2),$line,$f['currency']);
            if($value===null){$line['missing_rate']=true;$value='0.00';}
            $line[$key]=bcmul($value,$sign,2);
        }
        $line['quantity']=bcmul((string)$line['quantity'],$sign,2);$rows[]=$line;
    }
    return $rows;
}
function reportSalesNotes(array $lines,array $extra=[]): array
{
    $missing=count(array_unique(array_column(array_filter($lines,static fn($l)=>$l['missing_rate']),'id')));
    return array_merge($missing?[$missing.' documento(s) en otra moneda no tienen tasa registrada y no suman importes.']:[],
        ['Facturas de cliente registradas menos notas de crédito, por la fecha de cada documento. Los importes no incluyen IVA salvo la columna Total.'],$extra);
}
/** Agrupa líneas por una clave; cuenta facturas y notas de crédito distintas. */
function reportSalesGroup(array $lines,callable $key,callable $init): array
{
    $groups=[];
    foreach($lines as $line){$k=$line['company_id'].':'.$key($line);
        $groups[$k]??=$init($line)+['company_id'=>$line['company_id'],'invoices'=>[],'credits'=>[],'quantity'=>'0.00','base'=>'0.00','tax'=>'0.00','total'=>'0.00','cost'=>'0.00','commission'=>'0.00','contacts'=>[]];
        $groups[$k][$line['document_type']==='credit'?'credits':'invoices'][$line['id']]=true;$groups[$k]['contacts'][$line['contact_id']]=true;
        foreach(['quantity','base','tax','total','cost','commission'] as $m)$groups[$k][$m]=bcadd($groups[$k][$m],$line[$m],2);
    }
    foreach($groups as &$g){$g['invoice_count']=count($g['invoices']);$g['credit_count']=count($g['credits']);$g['contact_count']=count($g['contacts']);unset($g['invoices'],$g['credits'],$g['contacts']);}
    unset($g);return array_values($groups);
}
/** $a / $b redondeado a dos decimales (mitad hacia arriba); '' si $b es cero. */
function reportDivide(string $a,string $b): string
{
    if(bccomp($b,'0',6)===0)return '';
    $value=bcdiv($a,$b,6);return bcadd($value,bccomp($value,'0',6)<0?'-0.005':'0.005',2);
}
/** Porcentaje de $part sobre $total redondeado a dos decimales; '0' si el total es cero. */
function reportPercent(string $part,string $total): string
{
    if(bccomp($total,'0',2)===0)return '0';
    $value=bcdiv(bcmul($part,'100',6),$total,6);
    return bcadd($value,bccomp($value,'0',6)<0?'-0.005':'0.005',2);
}
function reportShare(array &$rows,string $key='base'): void
{
    $total=reportSum($rows,$key);
    foreach($rows as &$row)$row['share']=reportPercent($row[$key],$total);unset($row);
}
function reportSalesPeriod(PDO $db,array $f,array $options,int $limit,string $type='customer'): array
{
    $lines=reportInvoiceLines($db,$f,$type);$net=$type==='customer'?'Ventas netas':'Compras netas';
    $label=static function(string $date)use($f): string {
        $d=new DateTimeImmutable($date);
        return match($f['group']){'month'=>$d->format('Y-m'),'week'=>$d->modify('monday this week')->format('Y-m-d'),default=>$date};
    };
    $rows=reportSalesGroup($lines,static fn($l)=>$label($l['invoice_date']),static fn($l)=>['period'=>$label($l['invoice_date'])]);
    usort($rows,static fn($a,$b)=>strcmp($a['period'],$b['period'])?:($a['company_id']<=>$b['company_id']));
    $months=['01'=>'enero','02'=>'febrero','03'=>'marzo','04'=>'abril','05'=>'mayo','06'=>'junio','07'=>'julio','08'=>'agosto','09'=>'septiembre','10'=>'octubre','11'=>'noviembre','12'=>'diciembre'];
    foreach($rows as &$row)$row['period_label']=match($f['group']){'month'=>ucfirst($months[substr($row['period'],5,2)]).' '.substr($row['period'],0,4),'week'=>'Semana del '.reportDisplayDate($row['period']),default=>reportDisplayDate($row['period'])};unset($row);
    $base=reportSum($rows,'base');
    return ['columns'=>[['key'=>'period_label','label'=>match($f['group']){'month'=>'Mes','week'=>'Semana',default=>'Día'},'type'=>'text'],
            ['key'=>'invoice_count','label'=>'Facturas','type'=>'number','decimals'=>0,'sum'=>true],['key'=>'credit_count','label'=>'Notas de crédito','type'=>'number','decimals'=>0,'sum'=>true],
            ['key'=>'base','label'=>$net,'type'=>'money','sum'=>true],['key'=>'tax','label'=>'IVA','type'=>'money','sum'=>true],['key'=>'total','label'=>'Total','type'=>'money','sum'=>true]],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],[$net,reportNumber($base)],['Promedio por período',reportNumber($rows?reportDivide($base,(string)count($rows)):'0')]],
        'notes'=>$type==='customer'?reportSalesNotes($lines):reportPurchaseNotes($lines)];
}
function reportSalesCustomer(PDO $db,array $f,array $options,int $limit): array
{
    $lines=reportSalesLines($db,$f);$contacts=[];
    if($lines){$ids=array_values(array_unique(array_map('intval',array_column($lines,'contact_id'))));
        $q=$db->prepare('SELECT c.id,c.name,c.tax_id,d.code AS document_code FROM contacts c LEFT JOIN contact_document_types d ON d.id=c.document_type_id WHERE c.id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$q->execute($ids);
        foreach($q->fetchAll() as $c)$contacts[(int)$c['id']]=$c;}
    $rows=reportSalesGroup($lines,static fn($l)=>$l['contact_id'],static fn($l)=>['contact_name'=>$contacts[(int)$l['contact_id']]['name']??'','tax_id'=>reportTaxId($contacts[(int)$l['contact_id']]??[])]);
    usort($rows,static fn($a,$b)=>bccomp($b['base'],$a['base'],2)?:strnatcasecmp($a['contact_name'],$b['contact_name']));reportShare($rows);
    return ['columns'=>[['key'=>'contact_name','label'=>'Cliente','type'=>'text'],['key'=>'tax_id','label'=>'RIF / C.I.','type'=>'text'],
            ['key'=>'invoice_count','label'=>'Facturas','type'=>'number','decimals'=>0,'sum'=>true],['key'=>'base','label'=>'Ventas netas','type'=>'money','sum'=>true],
            ['key'=>'total','label'=>'Total con IVA','type'=>'money','sum'=>true],['key'=>'share','label'=>'% del total','type'=>'number']],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],['Clientes',(string)count($rows)],['Ventas netas',reportNumber(reportSum($rows,'base'))]],'notes'=>reportSalesNotes($lines)];
}
function reportSalesProduct(PDO $db,array $f,array $options,int $limit): array
{
    $lines=reportSalesLines($db,$f);$products=[];
    if($lines){$ids=array_values(array_unique(array_map('intval',array_column($lines,'product_id'))));
        $q=$db->prepare('SELECT id,category_id FROM inventory_products WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$q->execute($ids);$products=$q->fetchAll(PDO::FETCH_KEY_PAIR);}
    if($f['category_id']!==''){$allowed=reportCategoryIds($db,(int)$f['category_id']);$lines=array_values(array_filter($lines,static fn($l)=>in_array((int)($products[(int)$l['product_id']]??0),$allowed,true)));}
    $categories=$options['category']??[];
    $rows=reportSalesGroup($lines,static fn($l)=>$l['product_id'],static fn($l)=>['product_name'=>$l['product_name'],'category'=>$categories[(int)($products[(int)$l['product_id']]??0)]??'']);
    $costs=permissionHas('inventario.products','view_cost');
    foreach($rows as &$row){$row['margin']=bcsub($row['base'],$row['cost'],2);$row['margin_pct']=reportPercent($row['margin'],$row['base']);}unset($row);
    usort($rows,static fn($a,$b)=>bccomp($b['base'],$a['base'],2)?:strnatcasecmp($a['product_name'],$b['product_name']));reportShare($rows);
    $columns=[['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'category','label'=>'Categoría','type'=>'text'],['key'=>'quantity','label'=>'Cantidad','type'=>'number','sum'=>true],
        ['key'=>'base','label'=>'Ventas netas','type'=>'money','sum'=>true],['key'=>'share','label'=>'% del total','type'=>'number']];
    if($costs)array_push($columns,['key'=>'cost','label'=>'Costo','type'=>'money','sum'=>true],['key'=>'margin','label'=>'Margen','type'=>'money','sum'=>true],['key'=>'margin_pct','label'=>'Margen %','type'=>'number']);
    $summary=[['Moneda',$f['currency']],['Productos',(string)count($rows)],['Ventas netas',reportNumber(reportSum($rows,'base'))]];
    if($costs){$base=reportSum($rows,'base');$margin=reportSum($rows,'margin');$summary[]=['Margen',reportNumber($margin).(bccomp($base,'0',2)?' ('.reportNumber(reportPercent($margin,$base)).' %)':'')];}
    return ['columns'=>$columns,'rows'=>$rows,'summary'=>$summary,
        'notes'=>reportSalesNotes($lines,$costs?['El costo es el conservado en cada factura (costo de referencia del producto al vender).']:[])];
}
function reportSalesSeller(PDO $db,array $f,array $options,int $limit): array
{
    $lines=reportSalesLines($db,$f);$names=[];
    $ids=array_values(array_filter(array_unique(array_map('intval',array_column($lines,'salesperson_id')))));
    if($ids){$q=$db->prepare('SELECT id,name FROM contacts WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$q->execute($ids);$names=$q->fetchAll(PDO::FETCH_KEY_PAIR);}
    $rows=reportSalesGroup($lines,static fn($l)=>(int)$l['salesperson_id'],static fn($l)=>['seller'=>$l['salesperson_id']?($names[(int)$l['salesperson_id']]??''):'Sin vendedor']);
    usort($rows,static fn($a,$b)=>bccomp($b['base'],$a['base'],2)?:strnatcasecmp($a['seller'],$b['seller']));reportShare($rows);
    return ['columns'=>[['key'=>'seller','label'=>'Vendedor','type'=>'text'],['key'=>'invoice_count','label'=>'Facturas','type'=>'number','decimals'=>0,'sum'=>true],
            ['key'=>'contact_count','label'=>'Clientes','type'=>'number','decimals'=>0],['key'=>'base','label'=>'Ventas netas','type'=>'money','sum'=>true],
            ['key'=>'share','label'=>'% del total','type'=>'number'],['key'=>'commission','label'=>'Comisión incluida','type'=>'money','sum'=>true]],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],['Ventas netas',reportNumber(reportSum($rows,'base'))]],
        'notes'=>reportSalesNotes($lines,['La comisión es la incluida en los precios facturados; su pago se consulta en Comisiones.'])];
}
function reportSalesReturns(PDO $db,array $f,array $options,int $limit): array
{
    $args=[$f['from'],$f['to']];$seller='';
    if($f['salesperson_id']!==''){$seller=' AND i.salesperson_id=?';$args[]=(int)$f['salesperson_id'];}
    $q=$db->prepare("SELECT i.id,i.company_id,i.name,i.invoice_date,i.control_number,i.credit_reason,i.payment_state,i.total_amount,i.base_amount,i.currency_code,i.currency_primary_code,i.currency_alternate_code,i.exchange_rate,
            c.name AS contact_name,o.name AS original_name
        FROM accounting_invoices i JOIN contacts c ON c.id=i.contact_id LEFT JOIN accounting_invoices o ON o.id=i.reversal_of_id
        WHERE i.invoice_type='customer' AND i.document_type='credit' AND i.status='posted' AND i.invoice_date BETWEEN ? AND ?$seller AND ".permissionWhere('contabilidad.customer_invoices','i').'
        ORDER BY i.invoice_date,i.id');
    $q->execute($args);$rows=[];$missing=0;
    foreach($q->fetchAll() as $r){
        $base=reportConvertDocument($r['base_amount'],$r,$f['currency']);$total=reportConvertDocument($r['total_amount'],$r,$f['currency']);
        if($base===null||$total===null){$missing++;$base=$total='0.00';}
        $rows[]=['company_id'=>$r['company_id'],'invoice_date'=>$r['invoice_date'],'name'=>$r['name'],'control_number'=>$r['control_number'],'original_name'=>$r['original_name'],
            'contact_name'=>$r['contact_name'],'reason'=>$r['credit_reason'],'refund'=>$r['payment_state']==='paid'?'Reembolsada':'','base'=>$base,'total'=>$total];
    }
    $sales=reportSum(reportSalesLines($db,$f+['salesperson_id'=>'']),'base');$returns=reportSum($rows,'base');
    $gross=bcadd($sales,$returns,2);
    return ['columns'=>[['key'=>'invoice_date','label'=>'Fecha','type'=>'date'],['key'=>'name','label'=>'Nota de crédito','type'=>'text'],['key'=>'control_number','label'=>'N.º de control','type'=>'text'],
            ['key'=>'original_name','label'=>'Factura corregida','type'=>'text'],['key'=>'contact_name','label'=>'Cliente','type'=>'text'],['key'=>'reason','label'=>'Motivo','type'=>'text'],
            ['key'=>'base','label'=>'Base','type'=>'money','sum'=>true],['key'=>'total','label'=>'Total con IVA','type'=>'money','sum'=>true]],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],['Notas de crédito',(string)count($rows)],['Devuelto sobre lo facturado',bccomp($gross,'0',2)>0?reportNumber(reportPercent($returns,$gross)).' %':'—']],
        'notes'=>array_merge($missing?[$missing.' nota(s) sin tasa registrada no suman importes.']:[],['Una nota de crédito corrige el importe de una factura; la mercancía devuelta se registra aparte en Inventario.'])];
}

/* ---------- Órdenes y cotizaciones ---------- */

function reportSalesOrderWhere(array $f,array &$args): string
{
    $where=' AND q.currency_code=?';$args[]=$f['currency'];
    if(($f['salesperson_id']??'')!==''){$where.=' AND q.salesperson_id=?';$args[]=(int)$f['salesperson_id'];}
    if(($f['customer_id']??'')!==''){$where.=' AND q.customer_id=?';$args[]=(int)$f['customer_id'];}
    return $where.' AND '.permissionWhere('ventas.orders','q');
}
function reportSalesPendingOrders(PDO $db,array $f,array $options,int $limit): array
{
    $args=[];$where=reportSalesOrderWhere($f,$args);
    $q=$db->prepare("SELECT q.id,q.company_id,q.name,q.order_date,q.total_amount,c.name AS contact_name,COALESCE(s.name,'') AS seller
        FROM sales_quotations q JOIN contacts c ON c.id=q.customer_id LEFT JOIN contacts s ON s.id=q.salesperson_id
        WHERE q.status='sale'$where ORDER BY q.order_date,q.id");
    $q->execute($args);$rows=[];
    foreach($q->fetchAll() as $order){
        $deliver='0.00';$invoice='0.00';$goods=false;
        foreach(commerceLineProgress($db,'sale',(int)$order['id']) as $line){
            if($line['product_type']==='goods'){$goods=true;$deliver=bcadd($deliver,$line['pending'],2);}
            // Por facturar: lo ya facturable más lo que falta entregar (se facturará al entregar).
            $remaining=bcsub($line['quantity'],(string)$line['invoiced'],2);if(bccomp($remaining,'0',2)>0)$invoice=bcadd($invoice,commerceAmounts($remaining,$line['unit_price'],(string)($line['tax_rate']??'0'))['total_amount'],2);
        }
        if($f['pending']==='delivery'&&bccomp($deliver,'0',2)<=0)continue;
        if($f['pending']==='invoice'&&bccomp($invoice,'0',2)<=0)continue;
        if(bccomp($deliver,'0',2)<=0&&bccomp($invoice,'0',2)<=0)continue;
        $rows[]=['company_id'=>$order['company_id'],'name'=>$order['name'],'order_date'=>$order['order_date'],'contact_name'=>$order['contact_name'],'seller'=>$order['seller'],
            'total'=>$order['total_amount'],'deliver'=>$goods?$deliver:'','invoice'=>$invoice,'days'=>(int)(new DateTimeImmutable($order['order_date']))->diff(new DateTimeImmutable(reportToday()))->format('%a')];
        if(count($rows)>$limit)break;
    }
    return ['columns'=>[['key'=>'name','label'=>'Orden','type'=>'text'],['key'=>'order_date','label'=>'Fecha','type'=>'date'],['key'=>'days','label'=>'Días','type'=>'number','decimals'=>0],
            ['key'=>'contact_name','label'=>'Cliente','type'=>'text'],['key'=>'seller','label'=>'Vendedor','type'=>'text'],['key'=>'total','label'=>'Total de la orden','type'=>'money','sum'=>true],
            ['key'=>'deliver','label'=>'Unidades por entregar','type'=>'number','sum'=>true],['key'=>'invoice','label'=>'Por facturar (con IVA)','type'=>'money','sum'=>true]],
        'rows'=>$rows,'summary'=>[['Moneda',$f['currency']],['Órdenes',(string)count($rows)]],
        'notes'=>['Órdenes confirmadas a hoy. Por entregar considera las entregas validadas y sus devoluciones; por facturar, las facturas no canceladas y las notas de crédito registradas.']];
}
function reportSalesQuotations(PDO $db,array $f,array $options,int $limit): array
{
    $args=[$f['from'],$f['to']];$where=reportSalesOrderWhere($f,$args);
    $q=$db->prepare("SELECT q.id,q.company_id,q.name,q.order_date,q.status,q.total_amount,c.name AS contact_name,COALESCE(s.name,'') AS seller
        FROM sales_quotations q JOIN contacts c ON c.id=q.customer_id LEFT JOIN contacts s ON s.id=q.salesperson_id
        WHERE q.order_date BETWEEN ? AND ?$where ORDER BY q.order_date,q.id");
    $q->execute($args);$all=$q->fetchAll();
    $labels=['draft'=>'Borrador','sent'=>'Enviada','sale'=>'Confirmada como venta','cancel'=>'Cancelada'];
    $states=match($f['state']){'open'=>['draft','sent'],'won'=>['sale'],'lost'=>['cancel'],default=>array_keys($labels)};
    $rows=[];foreach($all as $r)if(in_array($r['status'],$states,true))$rows[]=['company_id'=>$r['company_id'],'name'=>$r['name'],'order_date'=>$r['order_date'],'contact_name'=>$r['contact_name'],
        'seller'=>$r['seller'],'state'=>$labels[$r['status']]??$r['status'],'total'=>$r['total_amount']];
    $count=static fn(array $s)=>count(array_filter($all,static fn($r)=>in_array($r['status'],$s,true)));
    $won=$count(['sale']);$decided=$won+$count(['cancel']);
    return ['columns'=>[['key'=>'name','label'=>'Documento','type'=>'text'],['key'=>'order_date','label'=>'Fecha','type'=>'date'],['key'=>'contact_name','label'=>'Cliente','type'=>'text'],
            ['key'=>'seller','label'=>'Vendedor','type'=>'text'],['key'=>'state','label'=>'Estado','type'=>'text'],['key'=>'total','label'=>'Total','type'=>'money','sum'=>true]],
        'rows'=>$rows,
        'summary'=>[['Moneda',$f['currency']],['Cotizaciones del período',(string)count($all)],['Abiertas',(string)$count(['draft','sent'])],['Confirmadas',(string)$won],['Canceladas',(string)$count(['cancel'])],
            ['Conversión',$decided?reportNumber(reportPercent((string)$won,(string)$decided)).' % de las cerradas':'—']],
        'notes'=>['La fecha es la de la orden. La conversión compara las confirmadas con las confirmadas más las canceladas.']];
}
