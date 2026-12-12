<?php
declare(strict_types=1);
require_once __DIR__.'/reports.php';

/* Reportes del módulo Inventario. Las existencias se leen solo de ubicaciones internas. */

function reportIds(array $ids): string { $ids=array_values(array_unique(array_map('intval',$ids)));return $ids?implode(',',$ids):'0'; }
function reportLocationName(array $storage,?int $location): string
{
    if(!$location)return '';$record=storageRecord($storage['locations'],$location);
    return $record?storageLabel($storage,$record['warehouse_id']!==null?(int)$record['warehouse_id']:null,$location):'';
}
function reportOperationKind(array $o): string
{
    return match($o['operation_type']){
        'adjustment'=>'Ajuste de inventario',
        'production'=>!empty($o['kit_origin_id'])?'Armado de kit':'Producción',
        'internal'=>match($o['intercompany_role']??null){'out'=>'Transferencia a otra empresa','in'=>'Transferencia de otra empresa',default=>'Traslado interno'},
        'receipt'=>!empty($o['return_of_id'])?'Devolución de cliente':'Recepción',
        'delivery'=>!empty($o['return_of_id'])?'Devolución a proveedor':'Entrega',
        default=>$o['operation_type'],
    };
}
/** Condiciones comunes de producto (producto, categoría) sobre el alias indicado. */
function reportProductWhere(PDO $db,array $f,string $alias,array &$params): array
{
    $where=[];
    if(($f['product_id']??'')!==''){$where[]=$alias.'.id=:product_filter';$params['product_filter']=(int)$f['product_id'];}
    if(($f['category_id']??'')!=='')$where[]=$alias.'.category_id IN ('.reportIds(reportCategoryIds($db,(int)$f['category_id'])).')';
    return $where;
}
function reportLocationWhere(array $f,array $options,string $column): array
{
    return ($f['location']??'')!==''?[$column.' IN ('.reportIds(reportLocationIds($options['storage'],$f['location'])).')']:[];
}
/**
 * Existencias por producto y ubicación interna a una fecha de corte.
 * Hoy se leen de la tabla de existencias; antes se reconstruyen con los movimientos.
 */
function reportStockRows(PDO $db,array $f,array $options): array
{
    $params=[];$where=array_merge(["loc.location_type='internal'"],reportProductWhere($db,$f,'p',$params),reportLocationWhere($f,$options,'loc.id'));
    $today=$f['cutoff']>=reportToday();
    if($today) {
        $from=' FROM inventory_stock s JOIN inventory_products p ON p.id=s.product_id JOIN inventory_locations loc ON loc.id=s.location_id';
        $sql='SELECT s.company_id,s.product_id,s.location_id,s.quantity'.$from.' WHERE '.implode(' AND ',$where).' AND s.quantity<>0';
    } else {
        $where[]='m.created_at<:cutoff_next';$params['cutoff_next']=reportNextDay($f['cutoff']);
        $sql='SELECT MAX(m.company_id) AS company_id,m.product_id,m.location_id,SUM(m.quantity) AS quantity FROM inventory_stock_moves m JOIN inventory_products p ON p.id=m.product_id JOIN inventory_locations loc ON loc.id=m.location_id WHERE '
            .implode(' AND ',$where).' GROUP BY m.product_id,m.location_id HAVING SUM(m.quantity)<>0';
    }
    $q=$db->prepare($sql);$q->execute($params);$rows=$q->fetchAll();
    if(!$rows)return [];
    $products=reportProductInfo($db,array_column($rows,'product_id'));
    $reserved=[];
    if($today) {
        foreach($db->query('SELECT product_id,location_id,SUM(quantity) AS quantity FROM inventory_reservations GROUP BY product_id,location_id')->fetchAll() as $r)$reserved[$r['product_id'].':'.$r['location_id']]=$r['quantity'];
    }
    foreach($rows as &$row) {
        $row+=$products[(int)$row['product_id']]??[];
        $row['location_name']=reportLocationName($options['storage'],(int)$row['location_id']);
        if($today){$row['reserved']=$reserved[$row['product_id'].':'.$row['location_id']]??'0';$row['available']=bcsub((string)$row['quantity'],(string)$row['reserved'],2);}
    }unset($row);
    return $rows;
}
function reportProductInfo(PDO $db,array $ids): array
{
    $categories=reportCategoryLabels($db);
    $q=$db->query('SELECT p.id,p.name AS product_name,p.barcode,p.category_id,p.cost_price,p.currency_code,COALESCE(u.name,\'Unidades\') AS uom FROM inventory_products p LEFT JOIN inventory_uoms u ON u.id=p.uom_id WHERE p.id IN ('.reportIds($ids).')');
    $info=[];foreach($q->fetchAll() as $p){$p['category']=$categories[(int)$p['category_id']]??'';$info[(int)$p['id']]=$p;}return $info;
}

function reportCatalogInventario(): array
{
    $location=['type'=>'location'];$category=['type'=>'category'];$product=['type'=>'product'];
    return [
        ['key'=>'stock','group'=>'Existencias','title'=>'Existencias por almacén','resource'=>'inventario.stock',
            'description'=>'Cantidad de cada producto en cada almacén o ubicación, hoy o a una fecha anterior.',
            'filters'=>[['type'=>'cutoff'],$location,$category,$product,
                ['type'=>'choice','name'=>'group','label'=>'Mostrar','options'=>['location'=>'Detalle por ubicación','product'=>'Total por producto'],'default'=>'location']],
            'run'=>'reportInventoryStock'],
        ['key'=>'valuation','group'=>'Existencias','title'=>'Valorización del inventario','resource'=>'inventario.stock','requires'=>[['inventario.products','view_cost']],
            'description'=>'Valor del inventario: cantidad por costo unitario, por producto, categoría o ubicación.',
            'filters'=>[['type'=>'cutoff'],$location,$category,
                ['type'=>'choice','name'=>'group','label'=>'Agrupar por','options'=>['product'=>'Producto','category'=>'Categoría','location'=>'Ubicación'],'default'=>'product']],
            'run'=>'reportInventoryValuation'],
        ['key'=>'kardex','group'=>'Movimientos','title'=>'Kardex por producto','resource'=>'inventario.movements',
            'description'=>'Entradas, salidas y saldo de un producto en un período, con su saldo inicial.',
            'filters'=>[['type'=>'product','required'=>true],['type'=>'date_range'],$location],
            'run'=>'reportInventoryKardex'],
        ['key'=>'movements','group'=>'Movimientos','title'=>'Historial de movimientos','resource'=>'inventario.movements',
            'description'=>'Todas las operaciones validadas: recepciones, entregas, traslados, ajustes y producción.',
            'filters'=>[['type'=>'date_range'],
                ['type'=>'choice','name'=>'kind','label'=>'Tipo de movimiento','options'=>['all'=>'Todos','receipt'=>'Recepciones','delivery'=>'Entregas','return'=>'Devoluciones','internal'=>'Traslados internos','intercompany'=>'Transferencias entre empresas','adjustment'=>'Ajustes de inventario','production'=>'Producción'],'default'=>'all'],
                $location,$category,$product],
            'run'=>'reportInventoryMovements'],
        ['key'=>'adjustments','group'=>'Movimientos','title'=>'Ajustes de inventario','resource'=>'inventario.adjustments',
            'description'=>'Pérdidas y sobrantes de los conteos aplicados, con su valor al costo.',
            'filters'=>[['type'=>'date_range'],$location,$category,$product,['type'=>'check','name'=>'only_differences','label'=>'Solo líneas con diferencia','default'=>true]],
            'run'=>'reportInventoryAdjustments'],
        ['key'=>'intercompany','group'=>'Movimientos','title'=>'Transferencias entre empresas','resource'=>'inventario.internal',
            'description'=>'Mercancía enviada a otras empresas del grupo o recibida de ellas.',
            'filters'=>[['type'=>'date_range'],['type'=>'choice','name'=>'direction','label'=>'Dirección','options'=>['all'=>'Enviadas y recibidas','out'=>'Enviadas','in'=>'Recibidas'],'default'=>'all'],$product],
            'run'=>'reportInventoryIntercompany'],
        ['key'=>'lots','group'=>'Control','title'=>'Lotes por vencer','resource'=>'inventario.lots',
            'description'=>'Lotes y números de serie con existencia, su fecha de vencimiento y los días que les quedan.',
            'filters'=>[['type'=>'choice','name'=>'state','label'=>'Mostrar','options'=>['expiring'=>'Vencidos y por vencer','expired'=>'Solo vencidos','all'=>'Todos con existencia'],'default'=>'expiring'],
                ['type'=>'days','name'=>'days','label'=>'Por vencer en los próximos (días)','default'=>30],$location,$product],
            'run'=>'reportInventoryLots'],
        ['key'=>'idle','group'=>'Control','title'=>'Productos sin movimiento','resource'=>'inventario.stock',
            'description'=>'Productos que no se han movido en un número de días: mercancía de baja rotación.',
            'filters'=>[['type'=>'days','name'=>'days','label'=>'Sin movimiento desde hace (días)','default'=>90],$location,$category,
                ['type'=>'check','name'=>'only_stock','label'=>'Solo productos con existencia','default'=>true]],
            'run'=>'reportInventoryIdle'],
        ['key'=>'low_stock','group'=>'Control','title'=>'Productos bajo mínimo','resource'=>'inventario.stock',
            'description'=>'Productos cuya existencia disponible está por debajo de la existencia mínima indicada en su ficha.',
            'filters'=>[$location,$category,['type'=>'check','name'=>'include_ok','label'=>'Incluir también los que están en el mínimo o por encima','default'=>false]],
            'run'=>'reportInventoryLowStock'],
    ];
}

function reportInventoryLowStock(PDO $db,array $f,array $options,int $limit): array
{
    $columns=[['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'barcode','label'=>'Código de barras','type'=>'text'],['key'=>'category','label'=>'Categoría','type'=>'text'],
        ['key'=>'uom','label'=>'Unidad','type'=>'text'],['key'=>'min_quantity','label'=>'Mínimo','type'=>'number'],['key'=>'quantity','label'=>'Existencia','type'=>'number'],
        ['key'=>'reserved','label'=>'Reservado','type'=>'number'],['key'=>'available','label'=>'Disponible','type'=>'number'],['key'=>'missing','label'=>'Faltante','type'=>'number'],['key'=>'state','label'=>'Estado','type'=>'text']];
    if(!$db->query("SHOW COLUMNS FROM inventory_products LIKE 'min_quantity'")->fetch())return ['columns'=>$columns,'rows'=>[],'notes'=>['Falta aplicar la migración de existencia mínima.']];
    $params=[];$where=array_merge(['p.min_quantity IS NOT NULL',"p.product_type='goods'"],reportProductWhere($db,['category_id'=>$f['category_id']??''],'p',$params));
    $q=$db->prepare('SELECT p.id,p.company_id,p.min_quantity FROM inventory_products p WHERE '.implode(' AND ',$where));$q->execute($params);$products=$q->fetchAll();
    if(!$products)return ['columns'=>$columns,'rows'=>[],'notes'=>['Ningún producto tiene existencia mínima. Indícala en la pestaña Características de la ficha del producto.']];
    $stock=[];
    foreach(reportStockRows($db,['cutoff'=>reportToday(),'location'=>$f['location']??'','category_id'=>$f['category_id']??''],$options) as $row){
        $id=(int)$row['product_id'];$stock[$id]??=['quantity'=>'0','reserved'=>'0'];
        $stock[$id]['quantity']=bcadd($stock[$id]['quantity'],(string)$row['quantity'],2);$stock[$id]['reserved']=bcadd($stock[$id]['reserved'],(string)($row['reserved']??'0'),2);
    }
    $info=reportProductInfo($db,array_column($products,'id'));$rows=[];$below=0;
    foreach($products as $p){
        $id=(int)$p['id'];$quantity=$stock[$id]['quantity']??'0.00';$reserved=$stock[$id]['reserved']??'0.00';$available=bcsub($quantity,$reserved,2);
        $missing=bcsub($p['min_quantity'],$available,2);$low=bccomp($missing,'0',2)>0;
        if($low)$below++;elseif(empty($f['include_ok']))continue;
        $rows[]=($info[$id]??[])+['company_id'=>$p['company_id'],'min_quantity'=>$p['min_quantity'],'quantity'=>$quantity,'reserved'=>$reserved,'available'=>$available,
            'missing'=>$low?$missing:'0.00','state'=>$low?(bccomp($available,'0',2)<=0?'Sin existencia':'Bajo mínimo'):'Suficiente'];
    }
    usort($rows,static fn($a,$b)=>bccomp((string)$b['missing'],(string)$a['missing'],2)?:strcmp((string)($a['product_name']??''),(string)($b['product_name']??'')));
    return ['columns'=>$columns,'rows'=>$rows,'summary'=>[['Productos con mínimo',(string)count($products)],['Bajo mínimo',(string)$below]],
        'notes'=>['Disponible = existencia actual en ubicaciones internas menos lo reservado. Faltante = mínimo menos disponible.']];
}

function reportInventoryStock(PDO $db,array $f,array $options,int $limit): array
{
    $rows=reportStockRows($db,$f,$options);$today=$f['cutoff']>=reportToday();
    $quantity=['key'=>'quantity','label'=>'Cantidad','type'=>'number','sum'=>true];
    $extra=$today?[['key'=>'reserved','label'=>'Reservado','type'=>'number','sum'=>true],['key'=>'available','label'=>'Disponible','type'=>'number','sum'=>true]]:[];
    if($f['group']==='product') {
        $totals=[];
        foreach($rows as $row) {
            $id=(int)$row['product_id'];
            if(!isset($totals[$id]))$totals[$id]=$row+['locations'=>0];
            else foreach(['quantity','reserved','available'] as $k)if(isset($row[$k]))$totals[$id][$k]=bcadd((string)$totals[$id][$k],(string)$row[$k],2);
            $totals[$id]['locations']++;
        }
        $rows=array_values($totals);reportSort($rows,['product_name']);
        $columns=[['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'barcode','label'=>'Código de barras','type'=>'text'],['key'=>'category','label'=>'Categoría','type'=>'text'],
            ['key'=>'uom','label'=>'Unidad','type'=>'text'],['key'=>'locations','label'=>'Ubicaciones','type'=>'number','decimals'=>0],$quantity,...$extra];
    } else {
        reportSort($rows,['location_name','product_name']);
        $columns=[['key'=>'location_name','label'=>'Ubicación','type'=>'text'],['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'barcode','label'=>'Código de barras','type'=>'text'],
            ['key'=>'category','label'=>'Categoría','type'=>'text'],['key'=>'uom','label'=>'Unidad','type'=>'text'],$quantity,...$extra];
    }
    $notes=$today?['Existencias actuales. «Reservado» es lo apartado para entregas y traslados ya comprobados.']:['Existencias reconstruidas con los movimientos validados hasta el '.reportDisplayDate($f['cutoff']).' a las 23:59.'];
    $notes[]='Los totales suman cantidades de distintas unidades de medida; úsalos como referencia cuando filtres por producto o categoría.';
    return ['columns'=>$columns,'rows'=>$rows,'notes'=>$notes];
}

function reportInventoryValuation(PDO $db,array $f,array $options,int $limit): array
{
    $rows=reportStockRows($db,$f,$options);
    foreach($rows as &$row){$row['value']=bcmul((string)$row['quantity'],(string)$row['cost_price'],4);}unset($row);
    $groups=[];
    foreach($rows as $row) {
        $key=match($f['group']){'category'=>$row['category_id'].'|'.$row['currency_code'],'location'=>$row['location_id'].'|'.$row['currency_code'],default=>$row['product_id']};
        if(!isset($groups[$key])){$groups[$key]=$row+['products'=>[]];$groups[$key]['value']='0';$groups[$key]['quantity']='0';}
        $groups[$key]['value']=bcadd($groups[$key]['value'],$row['value'],4);$groups[$key]['quantity']=bcadd((string)$groups[$key]['quantity'],(string)$row['quantity'],2);
        $groups[$key]['products'][$row['product_id']]=true;
    }
    $rows=array_values($groups);$currencies=[];
    foreach($rows as &$row){$row['value']=bcadd($row['value'],'0',2);$row['product_count']=count($row['products']);$row['category']=$row['category']?:'Sin categoría';$currencies[$row['currency_code']]=bcadd($currencies[$row['currency_code']]??'0',$row['value'],2);}unset($row);
    $single=count($currencies)<=1;$value=['key'=>'value','label'=>'Valor','type'=>'money','sum'=>$single];$currency=['key'=>'currency_code','label'=>'Moneda','type'=>'text'];
    if($f['group']==='category'){reportSort($rows,['category','currency_code']);$columns=[['key'=>'category','label'=>'Categoría','type'=>'text'],['key'=>'product_count','label'=>'Productos','type'=>'number','decimals'=>0],$currency,$value];}
    elseif($f['group']==='location'){reportSort($rows,['location_name','currency_code']);$columns=[['key'=>'location_name','label'=>'Ubicación','type'=>'text'],['key'=>'product_count','label'=>'Productos','type'=>'number','decimals'=>0],$currency,$value];}
    else{reportSort($rows,['product_name']);$columns=[['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'category','label'=>'Categoría','type'=>'text'],['key'=>'uom','label'=>'Unidad','type'=>'text'],
        ['key'=>'quantity','label'=>'Cantidad','type'=>'number'],['key'=>'cost_price','label'=>'Costo unitario','type'=>'money'],$currency,$value];}
    ksort($currencies);$summary=[];foreach($currencies as $code=>$total)$summary[]=['Valor total '.$code,reportNumber($total)];
    return ['columns'=>$columns,'rows'=>$rows,'summary'=>$summary,'notes'=>['Valor calculado con el costo unitario actual de la ficha de cada producto, en su moneda.']];
}

function reportInventoryKardex(PDO $db,array $f,array $options,int $limit): array
{
    $product=(int)$f['product_id'];$params=['product'=>$product];
    $where=array_merge(['m.product_id=:product',"loc.location_type='internal'"],reportLocationWhere($f,$options,'loc.id'));
    $base=' FROM inventory_stock_moves m JOIN inventory_locations loc ON loc.id=m.location_id';
    $q=$db->prepare('SELECT COALESCE(SUM(m.quantity),0)'.$base.' WHERE '.implode(' AND ',$where).' AND m.created_at<:opening_before');
    $q->execute($params+['opening_before'=>$f['from']]);$balance=bcadd((string)$q->fetchColumn(),'0',2);$opening=$balance;
    $q=$db->prepare('SELECT MAX(m.company_id) AS company_id,MIN(m.created_at) AS moved_at,m.operation_id,m.line_id,
        SUM(CASE WHEN m.quantity>0 THEN m.quantity ELSE 0 END) AS quantity_in,SUM(CASE WHEN m.quantity<0 THEN -m.quantity ELSE 0 END) AS quantity_out,
        MAX(o.name) AS reference,MAX(o.operation_type) AS operation_type,MAX(o.return_of_id) AS return_of_id,MAX(o.kit_origin_id) AS kit_origin_id,MAX(o.intercompany_role) AS intercompany_role,MAX(c.name) AS contact_name,MAX(o.notes) AS notes'
        .$base.' JOIN inventory_operations o ON o.id=m.operation_id LEFT JOIN contacts c ON c.id=o.contact_id WHERE '.implode(' AND ',$where)
        .' AND m.created_at>=:from_date AND m.created_at<:to_next AND '.permissionWhere('inventario.movements','o')
        .' GROUP BY m.operation_id,m.line_id ORDER BY moved_at,m.line_id');
    $q->execute($params+['from_date'=>$f['from'],'to_next'=>reportNextDay($f['to'])]);
    $rows=[['moved_at'=>$f['from'],'reference'=>'','kind'=>'Saldo inicial','detail'=>'','quantity_in'=>null,'quantity_out'=>null,'balance'=>$opening]];
    foreach($q->fetchAll() as $row) {
        $balance=bcsub(bcadd($balance,(string)$row['quantity_in'],2),(string)$row['quantity_out'],2);
        $rows[]=['company_id'=>$row['company_id'],'moved_at'=>$row['moved_at'],'reference'=>$row['reference'],'kind'=>reportOperationKind($row),'detail'=>$row['contact_name']??'',
            'quantity_in'=>(float)$row['quantity_in']?$row['quantity_in']:null,'quantity_out'=>(float)$row['quantity_out']?$row['quantity_out']:null,'balance'=>$balance];
    }
    $rows[0]['company_id']=$rows[1]['company_id']??null;
    $info=reportProductInfo($db,[$product])[$product]??['uom'=>''];
    return ['columns'=>[['key'=>'moved_at','label'=>'Fecha','type'=>'datetime'],['key'=>'reference','label'=>'Referencia','type'=>'text'],['key'=>'kind','label'=>'Movimiento','type'=>'text'],
            ['key'=>'detail','label'=>'Contacto','type'=>'text'],['key'=>'quantity_in','label'=>'Entrada','type'=>'number','sum'=>true],['key'=>'quantity_out','label'=>'Salida','type'=>'number','sum'=>true],['key'=>'balance','label'=>'Saldo','type'=>'number']],
        'rows'=>$rows,'summary'=>[['Saldo inicial',reportNumber($opening).' '.$info['uom']],['Saldo final',reportNumber($balance).' '.$info['uom']]],
        'notes'=>['Un traslado entre dos ubicaciones incluidas en el reporte aparece como entrada y salida a la vez: no cambia el saldo.']];
}

function reportMovementKindWhere(string $kind): ?string
{
    return match($kind){
        'receipt'=>"o.operation_type='receipt' AND o.return_of_id IS NULL",'delivery'=>"o.operation_type='delivery' AND o.return_of_id IS NULL",
        'return'=>"o.operation_type IN ('receipt','delivery') AND o.return_of_id IS NOT NULL",
        'internal'=>"o.operation_type='internal' AND o.intercompany_role IS NULL",'intercompany'=>"o.operation_type='internal' AND o.intercompany_role IS NOT NULL",
        'adjustment'=>"o.operation_type='adjustment'",'production'=>"o.operation_type='production'",default=>null};
}
function reportInventoryMovements(PDO $db,array $f,array $options,int $limit): array
{
    $params=['from_date'=>$f['from'],'to_next'=>reportNextDay($f['to'])];
    $where=array_merge(["o.status='done'",'mm.moved_at>=:from_date','mm.moved_at<:to_next',permissionWhere('inventario.movements','o')],reportProductWhere($db,$f,'p',$params));
    if($kind=reportMovementKindWhere($f['kind']))$where[]=$kind;
    if($f['location']!==''){$ids=reportIds(reportLocationIds($options['storage'],$f['location']));$where[]="(o.source_location_id IN ($ids) OR o.destination_location_id IN ($ids))";}
    $q=$db->prepare('SELECT o.company_id,mm.moved_at,o.name AS reference,o.operation_type,o.return_of_id,o.kit_origin_id,o.intercompany_role,o.source_location_id,o.destination_location_id,
        p.name AS product_name,COALESCE(u.name,\'Unidades\') AS uom,l.quantity,c.name AS contact_name
        FROM inventory_operation_lines l JOIN inventory_operations o ON o.id=l.operation_id JOIN inventory_products p ON p.id=l.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id LEFT JOIN contacts c ON c.id=o.contact_id
        JOIN (SELECT line_id,MIN(created_at) AS moved_at FROM inventory_stock_moves GROUP BY line_id) mm ON mm.line_id=l.id
        WHERE '.implode(' AND ',$where).' ORDER BY mm.moved_at DESC,l.id DESC LIMIT '.($limit+1));
    $q->execute($params);$rows=$q->fetchAll();
    foreach($rows as &$row){$row['kind']=reportOperationKind($row);$row['source']=reportLocationName($options['storage'],(int)$row['source_location_id']);$row['destination']=reportLocationName($options['storage'],(int)$row['destination_location_id']);}unset($row);
    return ['columns'=>[['key'=>'moved_at','label'=>'Fecha','type'=>'datetime'],['key'=>'reference','label'=>'Referencia','type'=>'text'],['key'=>'kind','label'=>'Movimiento','type'=>'text'],
        ['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'source','label'=>'Origen','type'=>'text'],['key'=>'destination','label'=>'Destino','type'=>'text'],
        ['key'=>'contact_name','label'=>'Contacto','type'=>'text'],['key'=>'quantity','label'=>'Cantidad','type'=>'number'],['key'=>'uom','label'=>'Unidad','type'=>'text']],'rows'=>$rows];
}

function reportInventoryAdjustments(PDO $db,array $f,array $options,int $limit): array
{
    $params=['from_date'=>$f['from'],'to_next'=>reportNextDay($f['to'])];
    $where=array_merge(["a.status='done'",'a.applied_at>=:from_date','a.applied_at<:to_next'],reportProductWhere($db,$f,'p',$params),reportLocationWhere($f,$options,'a.location_id'));
    if($f['only_differences']==='1')$where[]='l.difference<>0';
    $q=$db->prepare('SELECT a.company_id,a.applied_at,a.name AS reference,a.reason,a.location_id,p.name AS product_name,COALESCE(u.name,\'Unidades\') AS uom,l.lot_name,l.theoretical_quantity,l.counted_quantity,l.difference,p.cost_price,p.currency_code
        FROM inventory_adjustment_lines l JOIN inventory_adjustments a ON a.id=l.adjustment_id JOIN inventory_products p ON p.id=l.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id
        WHERE '.implode(' AND ',$where).' ORDER BY a.applied_at DESC,a.id DESC,l.position,l.id LIMIT '.($limit+1));
    $q->execute($params);$rows=$q->fetchAll();$currencies=[];$loss=[];$gain=[];
    foreach($rows as &$row) {
        $row['location_name']=reportLocationName($options['storage'],(int)$row['location_id']);$row['value']=bcmul((string)$row['difference'],(string)$row['cost_price'],2);
        $code=$row['currency_code'];$currencies[$code]=true;
        if(bccomp($row['value'],'0',2)<0)$loss[$code]=bcadd($loss[$code]??'0',$row['value'],2);else $gain[$code]=bcadd($gain[$code]??'0',$row['value'],2);
    }unset($row);
    $columns=[['key'=>'applied_at','label'=>'Fecha','type'=>'datetime'],['key'=>'reference','label'=>'Referencia','type'=>'text'],['key'=>'reason','label'=>'Motivo','type'=>'text'],
        ['key'=>'location_name','label'=>'Ubicación','type'=>'text'],['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'lot_name','label'=>'Lote o serie','type'=>'text'],
        ['key'=>'theoretical_quantity','label'=>'Teórico','type'=>'number'],['key'=>'counted_quantity','label'=>'Contado','type'=>'number'],['key'=>'difference','label'=>'Diferencia','type'=>'number']];
    $summary=[];
    if(permissionHas('inventario.products','view_cost')) {
        array_push($columns,['key'=>'currency_code','label'=>'Moneda','type'=>'text'],['key'=>'value','label'=>'Valor de la diferencia','type'=>'money','sum'=>count($currencies)<=1]);
        foreach(array_keys($currencies) as $code){$summary[]=['Pérdidas '.$code,reportNumber($loss[$code]??'0')];$summary[]=['Sobrantes '.$code,reportNumber($gain[$code]??'0')];}
    }
    return ['columns'=>$columns,'rows'=>$rows,'summary'=>$summary,'notes'=>permissionHas('inventario.products','view_cost')?['El valor usa el costo unitario actual del producto.']:[]];
}

function reportInventoryIntercompany(PDO $db,array $f,array $options,int $limit): array
{
    $params=['from_date'=>$f['from'],'to_next'=>reportNextDay($f['to'])];
    $where=array_merge(["o.status='done'","o.operation_type='internal'",'o.intercompany_role IS NOT NULL','mm.moved_at>=:from_date','mm.moved_at<:to_next'],reportProductWhere($db,$f,'p',$params));
    if($f['direction']!=='all'){$where[]='o.intercompany_role=:direction';$params['direction']=$f['direction'];}
    $q=$db->prepare('SELECT o.company_id,mm.moved_at,o.name AS reference,o.intercompany_role,o.intercompany_company_id,o.intercompany_operation_id,o.source_location_id,o.destination_location_id,p.name AS product_name,COALESCE(u.name,\'Unidades\') AS uom,l.quantity
        FROM inventory_operation_lines l JOIN inventory_operations o ON o.id=l.operation_id JOIN inventory_products p ON p.id=l.product_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id
        JOIN (SELECT line_id,MIN(created_at) AS moved_at FROM inventory_stock_moves GROUP BY line_id) mm ON mm.line_id=l.id
        WHERE '.implode(' AND ',$where).' ORDER BY mm.moved_at DESC,l.id DESC LIMIT '.($limit+1));
    $q->execute($params);$rows=$q->fetchAll();
    // Nombres de la otra empresa y de su documento: solo lectura del enlace guardado.
    $raw=createDatabaseConnection(true);$companies=[];$documents=[];
    $companyIds=array_filter(array_map('intval',array_column($rows,'intercompany_company_id')));$documentIds=array_filter(array_map('intval',array_column($rows,'intercompany_operation_id')));
    if($companyIds)$companies=$raw->query('SELECT id,name FROM business_company WHERE id IN ('.reportIds($companyIds).')')->fetchAll(PDO::FETCH_KEY_PAIR);
    if($documentIds)$documents=$raw->query('SELECT id,name FROM inventory_operations WHERE id IN ('.reportIds($documentIds).')')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach($rows as &$row) {
        $out=$row['intercompany_role']==='out';
        $row['direction']=$out?'Enviada':'Recibida';$row['counterpart']=$companies[(int)$row['intercompany_company_id']]??'';
        $row['linked']=$documents[(int)$row['intercompany_operation_id']]??'';
        $row['location_name']=reportLocationName($options['storage'],(int)($out?$row['source_location_id']:$row['destination_location_id']));
    }unset($row);
    return ['columns'=>[['key'=>'moved_at','label'=>'Fecha','type'=>'datetime'],['key'=>'reference','label'=>'Referencia','type'=>'text'],['key'=>'direction','label'=>'Dirección','type'=>'text'],
        ['key'=>'counterpart','label'=>'Otra empresa','type'=>'text'],['key'=>'linked','label'=>'Documento en la otra empresa','type'=>'text'],['key'=>'location_name','label'=>'Ubicación en esta empresa','type'=>'text'],
        ['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'quantity','label'=>'Cantidad','type'=>'number'],['key'=>'uom','label'=>'Unidad','type'=>'text']],'rows'=>$rows];
}

function reportInventoryLots(PDO $db,array $f,array $options,int $limit): array
{
    $today=reportToday();$limitDate=(new DateTimeImmutable($today))->modify('+'.(int)$f['days'].' days')->format('Y-m-d');$params=[];
    $where=array_merge(["loc.location_type='internal'",'s.quantity>0'],reportProductWhere($db,$f,'p',$params),reportLocationWhere($f,$options,'loc.id'));
    if($f['state']==='expired'){$where[]='lot.expiration_date<:today_date';$params['today_date']=$today;}
    elseif($f['state']==='expiring'){$where[]='lot.expiration_date<=:limit_date';$params['limit_date']=$limitDate;}
    $q=$db->prepare('SELECT s.company_id,s.location_id,s.quantity,lot.name AS lot_name,lot.tracking_mode,lot.expiration_date,p.name AS product_name,COALESCE(u.name,\'Unidades\') AS uom
        FROM inventory_lot_stock s JOIN inventory_lots lot ON lot.id=s.lot_id JOIN inventory_products p ON p.id=s.product_id JOIN inventory_locations loc ON loc.id=s.location_id LEFT JOIN inventory_uoms u ON u.id=p.uom_id
        WHERE '.implode(' AND ',$where).' ORDER BY lot.expiration_date IS NULL,lot.expiration_date,p.name,lot.name LIMIT '.($limit+1));
    $q->execute($params);$rows=$q->fetchAll();$now=new DateTimeImmutable($today);
    foreach($rows as &$row) {
        $row['location_name']=reportLocationName($options['storage'],(int)$row['location_id']);$row['kind']=$row['tracking_mode']==='serial'?'Serie':'Lote';
        if(!$row['expiration_date']){$row['days_left']=null;$row['state']='Sin vencimiento';continue;}
        $days=(int)$now->diff(new DateTimeImmutable($row['expiration_date']))->format('%r%a');$row['days_left']=$days;
        $row['state']=$days<0?'Vencido':($row['expiration_date']<=$limitDate?'Por vencer':'Vigente');
    }unset($row);
    return ['columns'=>[['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'kind','label'=>'Tipo','type'=>'text'],['key'=>'lot_name','label'=>'Lote o serie','type'=>'text'],
        ['key'=>'location_name','label'=>'Ubicación','type'=>'text'],['key'=>'quantity','label'=>'Cantidad','type'=>'number','sum'=>true],['key'=>'uom','label'=>'Unidad','type'=>'text'],
        ['key'=>'expiration_date','label'=>'Vence','type'=>'date'],['key'=>'days_left','label'=>'Días restantes','type'=>'number','decimals'=>0],['key'=>'state','label'=>'Estado','type'=>'text']],
        'rows'=>$rows,'notes'=>['Los días restantes se cuentan desde hoy, '.reportDisplayDate($today).'. Un número negativo indica los días que lleva vencido.']];
}

function reportInventoryIdle(PDO $db,array $f,array $options,int $limit): array
{
    $since=(new DateTimeImmutable(reportToday()))->modify('-'.(int)$f['days'].' days')->format('Y-m-d');$params=['since_date'=>$since];
    $locations=reportLocationWhere($f,$options,'loc.id');$filter=$locations?' AND '.$locations[0]:'';
    $where=array_merge(["p.product_type='goods'",'(lm.last_move IS NULL OR lm.last_move<:since_date)'],reportProductWhere($db,$f,'p',$params));
    if($f['only_stock']==='1')$where[]='st.quantity>0';
    $q=$db->prepare("SELECT p.company_id,p.id AS product_id,p.name AS product_name,p.cost_price,p.currency_code,COALESCE(u.name,'Unidades') AS uom,COALESCE(st.quantity,0) AS quantity,lm.last_move
        FROM inventory_products p LEFT JOIN inventory_uoms u ON u.id=p.uom_id
        LEFT JOIN (SELECT s.product_id,SUM(s.quantity) AS quantity FROM inventory_stock s JOIN inventory_locations loc ON loc.id=s.location_id WHERE loc.location_type='internal'$filter GROUP BY s.product_id) st ON st.product_id=p.id
        LEFT JOIN (SELECT m.product_id,MAX(m.created_at) AS last_move FROM inventory_stock_moves m JOIN inventory_locations loc ON loc.id=m.location_id WHERE loc.location_type='internal'$filter GROUP BY m.product_id) lm ON lm.product_id=p.id
        WHERE ".implode(' AND ',$where).' ORDER BY lm.last_move IS NOT NULL,lm.last_move,p.name LIMIT '.($limit+1));
    $q->execute($params);$rows=$q->fetchAll();$categories=reportProductInfo($db,array_column($rows,'product_id'));$now=new DateTimeImmutable(reportToday());$currencies=[];
    foreach($rows as &$row) {
        $row['category']=$categories[(int)$row['product_id']]['category']??'';
        $row['idle_days']=$row['last_move']?(int)$now->diff(new DateTimeImmutable(substr($row['last_move'],0,10)))->format('%a'):null;
        $row['value']=bcmul((string)$row['quantity'],(string)$row['cost_price'],2);$currencies[$row['currency_code']]=bcadd($currencies[$row['currency_code']]??'0',$row['value'],2);
    }unset($row);
    $columns=[['key'=>'product_name','label'=>'Producto','type'=>'text'],['key'=>'category','label'=>'Categoría','type'=>'text'],['key'=>'quantity','label'=>'Existencia','type'=>'number'],['key'=>'uom','label'=>'Unidad','type'=>'text'],
        ['key'=>'last_move','label'=>'Último movimiento','type'=>'datetime'],['key'=>'idle_days','label'=>'Días sin movimiento','type'=>'number','decimals'=>0]];
    $summary=[];
    if(permissionHas('inventario.products','view_cost')) {
        array_push($columns,['key'=>'currency_code','label'=>'Moneda','type'=>'text'],['key'=>'value','label'=>'Valor inmovilizado','type'=>'money','sum'=>count($currencies)<=1]);
        ksort($currencies);foreach($currencies as $code=>$total)$summary[]=['Valor inmovilizado '.$code,reportNumber($total)];
    }
    return ['columns'=>$columns,'rows'=>$rows,'summary'=>$summary,'notes'=>['Se consideran los movimientos en ubicaciones internas. Sin fecha de último movimiento: el producto nunca se ha movido.']];
}
