<?php
declare(strict_types=1);
require_once __DIR__.'/reports-sales.php';

/*
 * Reportes de Producción. Los costos solo se muestran con el permiso de consultar costos de productos.
 * La producción realizada se fecha por su validación (done_at).
 */

function reportProducedProductOptions(PDO $db): array
{
    return $db->query('SELECT p.id,MAX(p.name) AS name FROM inventory_products p JOIN production_orders o ON o.product_id=p.id GROUP BY p.id ORDER BY name,p.id')->fetchAll(PDO::FETCH_KEY_PAIR);
}

function reportCatalogProduccion(): array
{
    $product=['type'=>'select','name'=>'product_id','label'=>'Producto fabricado','source'=>'reportProducedProductOptions','all'=>'Todos los productos'];
    return [
        ['key'=>'production_done','group'=>'Producción','title'=>'Producción realizada','resource'=>'produccion.orders',
            'description'=>'Órdenes terminadas en el período: cantidad producida y, con permiso de costos, su costo total y unitario.',
            'filters'=>[['type'=>'date_range'],$product,['type'=>'choice','name'=>'group','label'=>'Mostrar','options'=>['order'=>'Detalle por orden','product'=>'Total por producto'],'default'=>'order']],
            'run'=>'reportProductionDone'],
        ['key'=>'consumption','group'=>'Producción','title'=>'Consumo de materiales','resource'=>'produccion.orders',
            'description'=>'Materiales usados por las órdenes terminadas: cantidad planificada contra consumida y su diferencia.',
            'filters'=>[['type'=>'date_range'],$product,['type'=>'category']],'run'=>'reportProductionConsumption'],
        ['key'=>'pending_production','group'=>'Seguimiento','title'=>'Órdenes de producción pendientes','resource'=>'produccion.orders',
            'description'=>'Órdenes en borrador o confirmadas, con su fecha programada y los días de atraso.',
            'filters'=>[['type'=>'choice','name'=>'state','label'=>'Estado','options'=>['all'=>'Borrador y confirmadas','draft'=>'Solo borrador','confirmed'=>'Solo confirmadas','late'=>'Solo atrasadas'],'default'=>'all'],$product],
            'run'=>'reportProductionPending'],
        ['key'=>'kit_shortages','group'=>'Seguimiento','title'=>'Faltantes de kits','resource'=>'produccion.orders',
            'description'=>'Componentes que faltaron al entregar kits o platos, con su ubicación y si ya se resolvieron.',
            'filters'=>[['type'=>'date_range'],['type'=>'choice','name'=>'state','label'=>'Mostrar','options'=>['pending'=>'Sin resolver','resolved'=>'Resueltos','all'=>'Todos'],'default'=>'pending']],
            'run'=>'reportProductionShortages'],
    ];
}

function reportProductionCosts(): bool { return permissionHas('inventario.products','view_cost'); }

function reportProductionDone(PDO $db,array $f,array $options,int $limit): array
{
    $args=[$f['from'].' 00:00:00',reportNextDay($f['to']).' 00:00:00'];$product='';
    if($f['product_id']!==''){$product=' AND o.product_id=?';$args[]=(int)$f['product_id'];}
    $q=$db->prepare("SELECT o.id,o.company_id,o.name,o.product_id,o.quantity,o.produced_quantity,o.total_cost,o.unit_cost,o.done_at,COALESCE(o.lot_name,'') AS lot,p.name AS product_name,COALESCE(u.name,'Unidades') AS uom
        FROM production_orders o JOIN inventory_products p ON p.id=o.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id
        WHERE o.status='done' AND o.done_at>=? AND o.done_at<?$product ORDER BY o.done_at,o.id");
    $q->execute($args);$orders=$q->fetchAll();$costs=reportProductionCosts();
    if($f['group']==='product'){
        $groups=[];
        foreach($orders as $o){$k=$o['company_id'].':'.$o['product_id'];
            $groups[$k]??=['company_id'=>$o['company_id'],'product_name'=>$o['product_name'],'uom'=>$o['uom'],'orders'=>0,'planned'=>'0.00','produced'=>'0.00','total_cost'=>'0.00'];
            $groups[$k]['orders']++;$groups[$k]['planned']=bcadd($groups[$k]['planned'],$o['quantity'],2);$groups[$k]['produced']=bcadd($groups[$k]['produced'],$o['produced_quantity'],2);
            $groups[$k]['total_cost']=bcadd($groups[$k]['total_cost'],(string)($o['total_cost']??'0'),2);}
        $rows=array_values($groups);foreach($rows as &$r)$r['unit_cost']=reportDivide($r['total_cost'],$r['produced']);unset($r);
        reportSort($rows,['product_name']);
        $columns=[['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'uom','label'=>'Unidad','type'=>'text'],['key'=>'orders','label'=>'Órdenes','type'=>'number','decimals'=>0,'sum'=>true],
            ['key'=>'planned','label'=>'Planificado','type'=>'number','sum'=>true],['key'=>'produced','label'=>'Producido','type'=>'number','sum'=>true]];
        if($costs)array_push($columns,['key'=>'total_cost','label'=>'Costo total','type'=>'money','sum'=>true],['key'=>'unit_cost','label'=>'Costo unitario promedio','type'=>'money']);
    } else {
        $rows=array_map(static fn($o)=>['company_id'=>$o['company_id'],'name'=>$o['name'],'done_at'=>$o['done_at'],'product_name'=>$o['product_name'],'uom'=>$o['uom'],'lot'=>$o['lot'],
            'planned'=>$o['quantity'],'produced'=>$o['produced_quantity'],'total_cost'=>$o['total_cost'],'unit_cost'=>$o['unit_cost']],$orders);
        $columns=[['key'=>'name','label'=>'Orden','type'=>'text'],['key'=>'done_at','label'=>'Terminada','type'=>'date'],['key'=>'product_name','label'=>'Producto','type'=>'text'],
            ['key'=>'lot','label'=>'Lote','type'=>'text'],['key'=>'uom','label'=>'Unidad','type'=>'text'],['key'=>'planned','label'=>'Planificado','type'=>'number','sum'=>true],['key'=>'produced','label'=>'Producido','type'=>'number','sum'=>true]];
        if($costs)array_push($columns,['key'=>'total_cost','label'=>'Costo total','type'=>'money','sum'=>true],['key'=>'unit_cost','label'=>'Costo unitario','type'=>'money']);
    }
    $planned='0.00';$produced='0.00';foreach($orders as $o){$planned=bcadd($planned,$o['quantity'],2);$produced=bcadd($produced,$o['produced_quantity'],2);}
    return ['columns'=>$columns,'rows'=>$rows,'summary'=>[['Órdenes terminadas',(string)count($orders)],['Cumplimiento',bccomp($planned,'0',2)?reportNumber(reportPercent($produced,$planned)).' % de lo planificado':'—']],
        'notes'=>array_merge(['Fecha de validación de cada orden. Las cantidades se suman solo cuando corresponden a la misma unidad.'],$costs?['El costo es el calculado al terminar la orden, en la moneda de costos de los productos.']:[])];
}
function reportProductionConsumption(PDO $db,array $f,array $options,int $limit): array
{
    $args=[$f['from'].' 00:00:00',reportNextDay($f['to']).' 00:00:00'];$where='';
    if($f['product_id']!==''){$where=' AND o.product_id=?';$args[]=(int)$f['product_id'];}
    if($f['category_id']!==''){$ids=reportCategoryIds($db,(int)$f['category_id']);$where.=' AND p.category_id IN ('.implode(',',array_fill(0,count($ids),'?')).')';array_push($args,...$ids);}
    $q=$db->prepare("SELECT o.company_id,l.product_id,MAX(p.name) AS product_name,MAX(COALESCE(u.name,'Unidades')) AS uom,COUNT(DISTINCT o.id) AS orders,
            SUM(l.quantity) AS planned,SUM(l.consumed_quantity) AS consumed,SUM(l.consumed_quantity*COALESCE(l.unit_cost,0)) AS cost
        FROM production_order_lines l JOIN production_orders o ON o.id=l.order_id JOIN inventory_products p ON p.id=l.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id
        WHERE o.status='done' AND o.done_at>=? AND o.done_at<?$where GROUP BY o.company_id,l.product_id");
    $q->execute($args);$rows=$q->fetchAll();
    foreach($rows as &$r){$r['difference']=bcsub($r['consumed'],$r['planned'],2);$r['difference_pct']=reportPercent($r['difference'],$r['planned']);$r['cost']=bcadd($r['cost'],'0',2);}unset($r);
    usort($rows,static fn($a,$b)=>strnatcasecmp($a['product_name'],$b['product_name']));
    $columns=[['key'=>'product_name','label'=>'Material','type'=>'text'],['key'=>'uom','label'=>'Unidad','type'=>'text'],['key'=>'orders','label'=>'Órdenes','type'=>'number','decimals'=>0],
        ['key'=>'planned','label'=>'Planificado','type'=>'number'],['key'=>'consumed','label'=>'Consumido','type'=>'number'],['key'=>'difference','label'=>'Diferencia','type'=>'number'],['key'=>'difference_pct','label'=>'Diferencia %','type'=>'number']];
    if(reportProductionCosts())$columns[]=['key'=>'cost','label'=>'Costo consumido','type'=>'money','sum'=>true];
    $over=count(array_filter($rows,static fn($r)=>bccomp($r['difference'],'0',2)>0));
    return ['columns'=>$columns,'rows'=>$rows,'summary'=>[['Materiales',(string)count($rows)],['Con consumo mayor al planificado',(string)$over]],
        'notes'=>['Una diferencia positiva es consumo por encima de la lista de materiales (merma o desperdicio); negativa, ahorro.']];
}
function reportProductionPending(PDO $db,array $f,array $options,int $limit): array
{
    $args=[];$where='';
    if($f['product_id']!==''){$where=' AND o.product_id=?';$args[]=(int)$f['product_id'];}
    $states=match($f['state']){'draft'=>"('draft')",'confirmed'=>"('confirmed')",default=>"('draft','confirmed')"};
    $q=$db->prepare("SELECT o.id,o.company_id,o.name,o.status,o.quantity,o.produced_quantity,o.scheduled_date,p.name AS product_name,COALESCE(u.name,'Unidades') AS uom
        FROM production_orders o JOIN inventory_products p ON p.id=o.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id
        WHERE o.status IN $states$where ORDER BY o.scheduled_date IS NULL,o.scheduled_date,o.id");
    $q->execute($args);$rows=[];$today=reportToday();
    foreach($q->fetchAll() as $o){
        $late=$o['scheduled_date']!==null&&$o['scheduled_date']<$today?(int)(new DateTimeImmutable($o['scheduled_date']))->diff(new DateTimeImmutable($today))->format('%a'):'';
        if($f['state']==='late'&&$late==='')continue;
        $rows[]=['company_id'=>$o['company_id'],'name'=>$o['name'],'state'=>$o['status']==='draft'?'Borrador':'Confirmada','product_name'=>$o['product_name'],'uom'=>$o['uom'],
            'quantity'=>$o['quantity'],'scheduled_date'=>$o['scheduled_date'],'late'=>$late];
    }
    return ['columns'=>[['key'=>'name','label'=>'Orden','type'=>'text'],['key'=>'state','label'=>'Estado','type'=>'text'],['key'=>'product_name','label'=>'Producto','type'=>'text'],
            ['key'=>'uom','label'=>'Unidad','type'=>'text'],['key'=>'quantity','label'=>'Cantidad','type'=>'number'],['key'=>'scheduled_date','label'=>'Fecha programada','type'=>'date'],
            ['key'=>'late','label'=>'Días de atraso','type'=>'number','decimals'=>0]],
        'rows'=>$rows,'summary'=>[['Órdenes',(string)count($rows)],['Atrasadas',(string)count(array_filter($rows,static fn($r)=>$r['late']!==''))]],
        'notes'=>['Una orden está atrasada si su fecha programada ya pasó y todavía no se termina.']];
}
function reportProductionShortages(PDO $db,array $f,array $options,int $limit): array
{
    $state=match($f['state']){'pending'=>' AND s.resolved_at IS NULL','resolved'=>' AND s.resolved_at IS NOT NULL',default=>''};
    $q=$db->prepare("SELECT s.company_id,s.created_at,s.quantity,s.resolved_at,COALESCE(op.name,'') AS operation,k.name AS kit,p.name AS component,COALESCE(l.name,'') AS location
        FROM production_kit_shortages s JOIN inventory_products k ON k.id=s.kit_product_id JOIN inventory_products p ON p.id=s.product_id
        LEFT JOIN inventory_operations op ON op.id=s.operation_id LEFT JOIN inventory_locations l ON l.id=s.location_id
        WHERE s.created_at>=? AND s.created_at<?$state ORDER BY s.created_at,s.id");
    $q->execute([$f['from'].' 00:00:00',reportNextDay($f['to']).' 00:00:00']);
    $rows=array_map(static fn($r)=>['company_id'=>$r['company_id'],'created_at'=>$r['created_at'],'operation'=>$r['operation'],'kit'=>$r['kit'],'component'=>$r['component'],
        'location'=>$r['location'],'quantity'=>$r['quantity'],'resolved'=>$r['resolved_at']?reportDisplayDate($r['resolved_at']):'Pendiente'],$q->fetchAll());
    return ['columns'=>[['key'=>'created_at','label'=>'Fecha','type'=>'date'],['key'=>'operation','label'=>'Entrega','type'=>'text'],['key'=>'kit','label'=>'Kit o plato','type'=>'text'],
            ['key'=>'component','label'=>'Componente faltante','type'=>'text'],['key'=>'location','label'=>'Ubicación','type'=>'text'],['key'=>'quantity','label'=>'Cantidad','type'=>'number'],
            ['key'=>'resolved','label'=>'Resuelto','type'=>'text']],
        'rows'=>$rows,'summary'=>[['Faltantes',(string)count($rows)]],
        'notes'=>['Componentes que no tenían existencia suficiente cuando se entregó el kit. Se resuelven desde Producción → Faltantes de kits.']];
}
