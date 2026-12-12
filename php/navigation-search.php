<?php
declare(strict_types=1);
require_once __DIR__.'/permissions.php';

/** Searchable destinations are actual list/configuration pages, never actions. */
function navigationSearchCatalog(): array
{
    $entries=[];
    $add=static function(string $module,array $path,string $route,string $keywords='')use(&$entries):void{
        $entries[]=['module'=>$module,'segments'=>$path,'route'=>$route,'keywords'=>$keywords];
    };
    $add('dashboard',['Resumen general'],'index.php','panel indicadores negocio');
    $add('ajustes',['Correo saliente'],'correo.php','smtp correo remitente empresa Gmail');
    $add('ajustes',['WhatsApp'],'whatsapp.php','compartir enlaces documentos mensajes país vencimiento');
    $add('contactos',['Contactos'],'index.php','clientes proveedores vendedores personas empresas');
    $add('contactos',['Contactos archivados'],'index.php?status=archived','inactivos');
    foreach(['countries'=>'Países','states'=>'Estados','municipalities'=>'Municipios','cities'=>'Ciudades','types'=>'Tipos de contacto','document_types'=>'Tipos de documento'] as $section=>$label)$add('contactos',['Configuración',$label],'configuracion.php?section='.$section);
    $add('inventario',['Productos'],'index.php','artículos mercancía servicios catálogo');
    $add('inventario',['Productos','Variantes del producto'],'variantes.php','colores tallas');
    $add('inventario',['Configuración','Unidades de medida'],'unidades.php','unidad medida kilogramo gramo litro docena caja conversión compra');
    $add('inventario',['Productos','Atributos de variantes'],'variantes.php?attributes=1','talla color material valores combinaciones generar variantes');
    $add('inventario',['Productos','Lotes y números de serie'],'lotes.php','series seriales vencimientos caducidad trazabilidad');
    $add('inventario',['Operaciones','Ajustes de inventario'],'ajustes.php','conteo fisico inventario fisico ajuste merma perdida existencias diferencias');
    foreach(['delivery'=>'Entregas','receipt'=>'Recepciones','internal'=>'Movimientos internos'] as $type=>$label)$add('inventario',['Operaciones',$label],'operaciones.php?type='.$type);
    $add('inventario',['Reportes'],'reportes.php','informes reportes existencias kardex valorización lotes vencimiento');
    foreach(['stock'=>['Existencias por almacén','stock almacén existencias inventario'],'valuation'=>['Valorización del inventario','valor costo inventario'],'kardex'=>['Kardex por producto','kardex entradas salidas saldo'],
        'movements'=>['Historial de movimientos','movimientos operaciones'],'adjustments'=>['Ajustes de inventario','pérdidas sobrantes merma conteo'],'intercompany'=>['Transferencias entre empresas','empresas sucursales'],
        'lots'=>['Lotes por vencer','vencimiento caducidad lotes series'],'idle'=>['Productos sin movimiento','rotación inmovilizado'],'low_stock'=>['Productos bajo mínimo','existencia mínima reponer reorden faltante']] as $report=>[$label,$keywords])$add('inventario',['Reportes',$label],'reportes.php?report='.$report,$keywords);
    foreach(['categories'=>'Categorías','warehouses'=>'Almacenes','locations'=>'Ubicaciones'] as $section=>$label)$add('inventario',['Configuración',$label],'configuracion.php?section='.$section);
    $add('compras',['Órdenes de compra'],'index.php','solicitudes cotizaciones proveedores');
    $add('compra_directa',['Comprar'],'index.php','compras directas carrito proveedor recepción rápida');
    $add('compra_directa',['Historial'],'index.php?view=history','compras realizadas facturas proveedores');
    $add('compras',['Configuración','Impuestos de compra'],'configuracion.php?section=taxes');
    $add('compras',['Reportes'],'reportes.php','informes reportes compras estadísticas');
    foreach(['purchase_period'=>['Compras por período','mensuales facturado proveedores'],'purchase_supplier'=>['Compras por proveedor','principales proveedores'],'purchase_product'=>['Compras por producto','costo promedio'],
        'purchase_prices'=>['Precios de compra por producto','historial precios variación costo'],'pending_purchases'=>['Órdenes de compra pendientes','por recibir atrasadas'],
        'purchase_returns'=>['Devoluciones y notas de crédito de proveedores','devolución proveedor']] as $report=>[$label,$keywords])$add('compras',['Reportes',$label],'reportes.php?report='.$report,$keywords);
    $add('ventas',['Órdenes de venta'],'index.php','cotizaciones pedidos clientes');
    $add('venta_directa',['Vender'],'index.php','móvil celular carrito ventas directas contado crédito');
    $add('venta_directa',['Solicitudes de mercancía'],'solicitudes.php','aprobar reposición almacén vendedor');
    $add('venta_directa',['Inventario para abastecimiento'],'inventario.php','almacenes disponibles supervisor existencias');
    $add('venta_directa',['Devoluciones de clientes'],'devoluciones.php','devolver nota crédito retorno');
    $add('venta_directa',['Control de crédito'],'configuracion.php','límites advertir vencimiento clientes');
    $add('ventas',['Comisiones','Comisiones'],'comisiones.php','vendedores');
    $add('ventas',['Comisiones','Pagos de comisiones'],'pagos-comisiones.php','pagar vendedores');
    $add('ventas',['Configuración','Impuestos de venta'],'configuracion.php?section=taxes');
    $add('ventas',['Reportes'],'reportes.php','informes reportes ventas estadísticas');
    foreach(['sales_period'=>['Ventas por período','diarias mensuales semanales facturado'],'sales_customer'=>['Ventas por cliente','mejores clientes'],'sales_product'=>['Ventas por producto','más vendidos margen rentabilidad'],
        'sales_seller'=>['Ventas por vendedor','vendedores desempeño'],'pending_orders'=>['Órdenes pendientes','por entregar por facturar pedidos'],'quotations'=>['Cotizaciones','presupuestos conversión'],
        'returns'=>['Devoluciones y notas de crédito','devoluciones clientes']] as $report=>[$label,$keywords])$add('ventas',['Reportes',$label],'reportes.php?report='.$report,$keywords);
    foreach(['customer'=>'Clientes','supplier'=>'Proveedores'] as $type=>$label){
        $add('contabilidad',[$label,'Facturas'],'index.php?type='.$type,'notas crédito');
        $add('contabilidad',[$label,'Pagos'],'pagos.php?type='.$type,$type==='customer'?'cobros cobrar':'pagar egresos');
    }
    $add('contabilidad',['Reportes','Ingresos y egresos'],'ingresos-egresos.php','saldos cajas bancos movimientos informes');
    $add('contabilidad',['Reportes','Cuentas por cobrar y por pagar'],'cuentas-pendientes.php','pendientes vencidos facturas informes');
    $add('contabilidad',['Reportes','Libros y listados'],'reportes.php','informes reportes libro ventas compras iva fiscal seniat');
    foreach(['sales_book'=>['Libro de ventas','fiscal iva débito seniat facturas'],'purchase_book'=>['Libro de compras','fiscal iva crédito seniat proveedores'],'vat_summary'=>['Resumen de IVA','débito crédito fiscal declaración'],
        'receivables'=>['Cuentas por cobrar por antigüedad','vencidas antigüedad clientes'],'payables'=>['Cuentas por pagar por antigüedad','vencidas antigüedad proveedores'],
        'customer_statement'=>['Estado de cuenta de cliente','saldo movimientos cliente'],'supplier_statement'=>['Estado de cuenta de proveedor','saldo movimientos proveedor'],
        'cash_book'=>['Libro de caja y bancos','caja banco saldo movimientos'],'payment_methods'=>['Cobros y pagos por medio de pago','efectivo transferencia pago móvil zelle'],
        'concepts'=>['Ingresos y egresos por concepto','gastos conceptos'],'vat_withholdings'=>['Retenciones de IVA','retención comprobante agente seniat'],
        'islr_withholdings'=>['Retenciones de ISLR','retención impuesto sobre la renta comprobante concepto'],'igtf'=>['IGTF','impuesto grandes transacciones financieras divisas']] as $report=>[$label,$keywords])$add('contabilidad',['Reportes',$label],'reportes.php?report='.$report,$keywords);
    foreach(['income'=>'Otros ingresos','expense'=>'Otros egresos','transfer'=>'Transferencias internas','opening'=>'Saldos iniciales'] as $kind=>$label)$add('contabilidad',['Tesorería',$label],'tesoreria.php?kind='.$kind);
    foreach(['currencies'=>'Monedas','currency_settings'=>'Moneda principal y alterna','accounts'=>'Cajas y bancos','methods'=>'Medios de pago','concepts'=>'Conceptos de ingresos y egresos','payment_terms'=>'Términos de pago','fiscal'=>'Numeración fiscal','withholding'=>'Retenciones e IGTF'] as $section=>$label){
        $keywords=match($section){'fiscal'=>'número de control serie talonario imprenta factura','withholding'=>'retención retenciones iva islr igtf agente contribuyente especial comprobante','currencies','currency_settings'=>'tasa tasas cambio BCV dólar bolívar divisas','methods'=>'métodos pagos','payment_terms'=>'plazos pagos',default=>''};
        $add('contabilidad',['Configuración',$label],'configuracion.php?section='.$section,$keywords);
    }
    $add('produccion',['Órdenes de producción'],'index.php','fabricar fabricación manufactura elaborar');
    $add('produccion',['Listas de materiales'],'listas.php','receta fórmula componentes ingredientes insumos kit plato subproductos');
    $add('produccion',['Faltantes de kits'],'faltantes.php','ingredientes faltantes restaurante platos inventario');
    $add('produccion',['Reportes'],'reportes.php','informes reportes producción');
    foreach(['production_done'=>['Producción realizada','producido costo fabricación'],'consumption'=>['Consumo de materiales','merma desperdicio insumos'],
        'pending_production'=>['Órdenes de producción pendientes','atrasadas programadas'],'kit_shortages'=>['Faltantes de kits','faltantes componentes']] as $report=>[$label,$keywords])$add('produccion',['Reportes',$label],'reportes.php?report='.$report,$keywords);
    $add('restaurante',['Mapa de mesas'],'index.php','salón atención');
    $add('restaurante',['Cuentas'],'cuentas.php','pedidos consumo comensales');
    $add('restaurante',['Configuración','Áreas'],'configuracion.php?section=restaurant_areas');
    $add('restaurante',['Configuración','Mesas'],'configuracion.php?section=restaurant_tables');
    foreach(['index.php'=>'Ajustes generales','empresa.php'=>'Empresa','usuarios.php'=>'Usuarios','grupos.php'=>'Grupos de acceso'] as $route=>$label)$add('ajustes',[$label],$route,$route==='grupos.php'?'roles permisos':'');
    return $entries;
}

function navigationSearchEntries(): array
{
    $modules=accessModules();$result=[];
    foreach(navigationSearchCatalog() as $entry){
        $url=authBasePath().'/modules/'.$entry['module'].'/'.$entry['route'];
        if(!permissionUrlAllowed($url))continue;
        // The sale screen redirects users who cannot sell from it (no create permission or no linked salesperson).
        if($entry['module']==='venta_directa'&&$entry['route']==='index.php'&&(!permissionHas('venta_directa.sales','create')||!permissionContact()))continue;
        // The module breadcrumb omits a first segment equal to the module name, so the search path does too.
        $segments=$entry['segments'];if(($segments[0]??null)===$modules[$entry['module']])array_shift($segments);
        $result[]=['title'=>$entry['segments'][count($entry['segments'])-1],
            'path'=>implode(' / ',[$modules[$entry['module']],...$segments]),
            'module'=>$entry['module'],'url'=>$url,'keywords'=>$entry['keywords']];
    }
    return $result;
}
