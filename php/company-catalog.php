<?php
declare(strict_types=1);

/** Business data is private to a company; identities and reference vocabularies are shared. */
function companyTables(): array
{
    return [
        'accounting_cash_concepts','accounting_currencies','accounting_currency_rates','accounting_currency_settings',
        'accounting_invoice_lines','accounting_invoice_payments','accounting_invoice_reversals','accounting_invoices',
        'accounting_payment_accounts','accounting_payment_methods','accounting_payment_terms','accounting_payments',
        'accounting_treasury_documents','accounting_treasury_entries','business_taxes','contacts',
        'inventory_categories','inventory_locations','inventory_operation_lines','inventory_operations',
        'inventory_products','inventory_reservations','inventory_stock','inventory_stock_moves','inventory_warehouses',
        'product_supplier_prices','purchase_order_lines','purchase_orders','sales_commission_payments',
        'sales_quotation_lines','sales_quotations',
    ];
}

function companySharedTables(): array
{
    return ['platform_organizations','platform_licenses','platform_license_history','business_company','company_user_access','company_schema_tables','company_schema_state',
        'auth_users','auth_user_groups','auth_state','auth_login_limits','access_groups','access_permissions',
        'access_group_permissions','contact_countries','contact_states','contact_cities','contact_municipalities','contact_types','contact_document_types'];
}

function companyResourceTable(string $resource): ?string
{
    return match($resource){
        'compra_directa.purchases'=>'direct_purchase_checkouts',
        'restaurante.accounts'=>'restaurant_accounts','restaurante.tables'=>'restaurant_tables',
        'venta_directa.sales'=>'direct_sale_checkouts','venta_directa.requests'=>'direct_stock_requests',
        'venta_directa.returns'=>'direct_sale_actions','venta_directa.closing'=>'direct_day_closings',
        'contactos.contacts'=>'contacts','inventario.products'=>'inventory_products',
        'inventario.lots'=>'inventory_lots','inventario.adjustments'=>'inventory_adjustments',
        'produccion.orders'=>'production_orders','produccion.boms'=>'production_boms',
        'ventas.orders'=>'sales_quotations','compras.orders'=>'purchase_orders',
        'inventario.deliveries','inventario.receipts','inventario.internal'=>'inventory_operations',
        'contabilidad.customer_invoices','contabilidad.supplier_invoices','ventas.commissions'=>'accounting_invoices',
        'contabilidad.customer_payments','contabilidad.supplier_payments'=>'accounting_payments',
        'contabilidad.income','contabilidad.expense','contabilidad.transfer','contabilidad.opening'=>'accounting_treasury_documents',
        'ventas.commission_payments'=>'sales_commission_payments',default=>null,
    };
}

function companyTableLabel(string $table): string
{
    return [
        'contacts'=>'Contactos','contact_attachments'=>'Fotos y documentos de contactos','inventory_products'=>'Productos','inventory_categories'=>'Categorías',
        'inventory_warehouses'=>'Almacenes','inventory_locations'=>'Ubicaciones','inventory_operations'=>'Operaciones de inventario',
        'inventory_operation_lines'=>'Líneas de inventario','inventory_stock'=>'Existencias','inventory_stock_moves'=>'Movimientos de existencias',
        'inventory_reservations'=>'Reservas','product_supplier_prices'=>'Precios de proveedores','business_taxes'=>'Impuestos',
        'sales_quotations'=>'Órdenes de venta','sales_quotation_lines'=>'Líneas de ventas',
        'purchase_orders'=>'Compras','purchase_order_lines'=>'Líneas de compras','accounting_invoices'=>'Facturas y notas de crédito',
        'accounting_invoice_lines'=>'Líneas de facturas','accounting_invoice_payments'=>'Aplicaciones de pagos',
        'accounting_invoice_reversals'=>'Reversiones de facturas','accounting_payments'=>'Pagos',
        'accounting_payment_accounts'=>'Cajas y bancos','accounting_payment_methods'=>'Medios de pago','accounting_payment_terms'=>'Plazos de pago',
        'accounting_cash_concepts'=>'Conceptos de tesorería','accounting_treasury_documents'=>'Documentos de tesorería',
        'accounting_treasury_entries'=>'Movimientos de tesorería','accounting_currencies'=>'Monedas',
        'accounting_currency_rates'=>'Tasas de cambio','accounting_currency_settings'=>'Configuración de monedas',
        'sales_commission_payments'=>'Pagos de comisiones','payment_proofs'=>'Comprobantes de pagos',
        'inventory_adjustments'=>'Ajustes de inventario','inventory_adjustment_lines'=>'Líneas de ajustes de inventario',
        'inventory_uoms'=>'Unidades de medida',
    ][$table]??'Registros adicionales';
}

function companyRouteTable(string $path,array $query): ?string
{
    $route=implode('/',array_slice(explode('/',$path),-2));
    if(basename($path)==='configuracion.php')return match($query['section']??''){
        'restaurant_areas'=>'restaurant_areas','restaurant_tables'=>'restaurant_tables',
        'categories'=>'inventory_categories','warehouses'=>'inventory_warehouses','locations'=>'inventory_locations',
        'payment_terms'=>'accounting_payment_terms','accounts'=>'accounting_payment_accounts','methods'=>'accounting_payment_methods',
        'concepts'=>'accounting_cash_concepts','currencies'=>'accounting_currencies','taxes'=>'business_taxes',default=>null,
    };
    return match($route){
        'restaurante/cuenta.php','restaurante/comprobante.php'=>'restaurant_accounts','restaurante/mesa.php'=>'restaurant_tables',
        'contactos/index.php','contactos/archivo.php','contactos/direcciones.php'=>'contacts','inventario/index.php','inventario/variantes.php','inventario/etiquetas.php','ventas/producto.php'=>'inventory_products',
        'ventas/index.php'=>'sales_quotations','compras/index.php','compras/orden.php'=>'purchase_orders',
        'inventario/operaciones.php'=>'inventory_operations','contabilidad/index.php','ventas/comisiones.php'=>'accounting_invoices',
        'inventario/lotes.php'=>'inventory_lots','inventario/ajustes.php'=>'inventory_adjustments','inventario/unidades.php'=>'inventory_uoms',
        'contabilidad/pagos.php'=>'accounting_payments','contabilidad/tesoreria.php'=>'accounting_treasury_documents',
        'ventas/pagos-comisiones.php'=>'sales_commission_payments',
        'produccion/index.php'=>'production_orders','produccion/listas.php'=>'production_boms',default=>null,
    };
}
