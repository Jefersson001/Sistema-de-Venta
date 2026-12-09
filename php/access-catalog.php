<?php
declare(strict_types=1);

function accessModules(): array
{
    return ['dashboard'=>'Dashboard','contactos'=>'Contactos','ventas'=>'Ventas','venta_directa'=>'Ventas Directas',
        'compras'=>'Compras','compra_directa'=>'Compras Directas','inventario'=>'Inventario',
        'produccion'=>'Producción','contabilidad'=>'Contabilidad','restaurante'=>'Restaurante','ajustes'=>'Ajustes'];
}

function accessActions(): array
{
    return ['read'=>'Consultar','create'=>'Crear','edit'=>'Editar','archive'=>'Archivar','delete'=>'Eliminar borradores o registros sin uso','duplicate'=>'Duplicar factura en borrador',
        'confirm'=>'Confirmar','send'=>'Marcar enviada','cancel'=>'Cancelar',
        'create_delivery'=>'Generar entrega','create_receipt'=>'Generar recepción','create_invoice'=>'Generar factura',
        'reserve'=>'Comprobar disponibilidad','validate'=>'Validar movimiento','return'=>'Crear devolución',
        'credit'=>'Crear nota de crédito','register_payment'=>'Registrar pago','settle_payment'=>'Confirmar pago',
        'allocate'=>'Aplicar a factura','unallocate'=>'Retirar aplicación','pay'=>'Pagar comisión','reverse'=>'Revertir',
        'configure'=>'Configurar','view_cost'=>'Consultar costos','set_commission'=>'Configurar comisión',
        'password'=>'Restablecer contraseña','assign_groups'=>'Asignar grupos'];
}

function accessResources(): array
{
    $specs = [
        ['dashboard','business','Resumen del negocio','read',true],
        ['dashboard','inventory','Alertas de inventario','read',false],
        ['dashboard','tasks','Tareas pendientes','read',true],
        ['dashboard','cash_flow','Ingresos y egresos','read',false],
        ['dashboard','commissions','Comisiones por vendedor','read',true],
        ['contactos','contacts','Contactos','read,create,edit,archive',true],
        ['contactos','configuration','Localización, tipos de contacto y documento','read,configure',false],
        ['ventas','orders','Órdenes de venta','read,create,edit,send,confirm,cancel,create_delivery,create_invoice',true],
        ['ventas','commissions','Comisiones','read,pay,reverse',true],
        ['ventas','commission_payments','Pagos de comisiones','read',true],
        ['ventas','configuration','Impuestos de venta','read,configure',false],
        ['venta_directa','sales','Ventas directas','read,create,register_payment',true],
        ['venta_directa','stock','Inventario para abastecer vendedores','read',false],
        ['venta_directa','requests','Solicitudes y retornos de mercancía','read,create,confirm,validate,cancel',true],
        ['venta_directa','returns','Devoluciones de clientes','read,create,confirm,cancel',true],
        ['venta_directa','closing','Cierre del vendedor','read,create,confirm',true],
        ['venta_directa','configuration','Control de crédito de clientes','read,configure',false],
        ['restaurante','tables','Mapa y estado de mesas','read,edit',false],
        ['restaurante','accounts','Cuentas del restaurante','read,create,edit,cancel,confirm,pay',true],
        ['restaurante','configuration','Áreas y mesas del restaurante','read,configure',false],
        ['compras','orders','Solicitudes y órdenes de compra','read,create,edit,send,confirm,cancel,create_receipt,create_invoice',false],
        ['compras','configuration','Impuestos de compra','read,configure',false],
        ['compra_directa','purchases','Compras directas','read,create,register_payment,return',false],
        ['inventario','products','Productos y variantes','read,create,edit,view_cost,set_commission',false],
        ['inventario','lots','Lotes y números de serie','read,create,edit',false],
        ['inventario','deliveries','Entregas','read,create,edit,confirm,reserve,validate,cancel,return,create_invoice,send',true],
        ['inventario','receipts','Recepciones','read,create,edit,confirm,reserve,validate,cancel,return,create_invoice,send',false],
        ['inventario','internal','Movimientos internos','read,create,edit,confirm,reserve,validate,cancel',false],
        ['inventario','adjustments','Ajustes de inventario (conteo físico)','read,create,edit,validate,cancel',false],
        ['inventario','stock','Existencias por ubicación','read',false],
        ['inventario','movements','Historial de movimientos','read',false],
        ['inventario','configuration','Categorías, almacenes y ubicaciones','read,configure',false],
        ['produccion','boms','Listas de materiales','read,create,edit,archive',false],
        ['produccion','orders','Órdenes de producción','read,create,edit,confirm,reserve,validate,cancel',false],
        ['contabilidad','customer_invoices','Facturas y notas de crédito de clientes','read,edit,confirm,send,cancel,credit,register_payment,settle_payment,unallocate',true],
        ['contabilidad','supplier_invoices','Facturas y notas de crédito de proveedores','read,edit,confirm,send,cancel,credit,register_payment,settle_payment,unallocate',false],
        ['contabilidad','customer_payments','Pagos de clientes','read,create,edit,confirm,settle_payment,cancel,allocate,unallocate,reverse',false],
        ['contabilidad','supplier_payments','Pagos de proveedores','read,create,edit,confirm,settle_payment,cancel,allocate,unallocate,reverse',false],
        ['contabilidad','income','Otros ingresos','read,create,edit,confirm,cancel,reverse',false],
        ['contabilidad','expense','Otros egresos','read,create,edit,confirm,cancel,reverse',false],
        ['contabilidad','transfer','Transferencias internas','read,create,edit,confirm,cancel,reverse',false],
        ['contabilidad','opening','Saldos iniciales','read,create,edit,confirm,cancel,reverse',false],
        ['contabilidad','cash_flow','Saldos e historial de cajas y bancos','read',false],
        ['contabilidad','configuration','Monedas, cuentas, medios, conceptos y términos de pago','read,configure',false],
        ['ajustes','general','Ajustes generales','read',false],
        ['ajustes','company','Empresa','read,edit',false],
        ['ajustes','mail','Correo saliente por empresa','read,configure',false],
        ['ajustes','whatsapp','WhatsApp y enlaces de documentos','read,configure',false],
        ['ajustes','groups','Grupos de acceso','read,create,edit,archive',false],
        ['ajustes','users','Usuarios','read,create,edit,archive,password,assign_groups',false],
    ];
    $result = [];
    foreach ($specs as [$module,$key,$label,$actions,$own]) {
        if(in_array($module.'.'.$key,['contactos.contacts','inventario.products','ventas.orders','compras.orders','inventario.deliveries','inventario.receipts','inventario.internal','contabilidad.customer_invoices','contabilidad.supplier_invoices','contabilidad.customer_payments','contabilidad.supplier_payments','contabilidad.income','contabilidad.expense','contabilidad.transfer','contabilidad.opening','ajustes.groups'],true))$actions.=',delete';
        if(in_array($key,['customer_invoices','supplier_invoices'],true))$actions.=',duplicate';
        $resource = $module.'.'.$key;
        $result[$resource] = ['module'=>$module,'label'=>$label,'actions'=>explode(',',$actions),'allows_own'=>$own];
    }
    return $result;
}

function accessActionLabel(string $resource,string $action): string
{
    if($resource==='inventario.deliveries'&&$action==='send')return 'Enviar por correo';
    if($resource==='venta_directa.requests')return match($action){'confirm'=>'Aprobar solicitud','validate'=>'Entregar o recibir mercancía','cancel'=>'Rechazar o cancelar',default=>accessActions()[$action]};
    if($resource==='produccion.orders'&&$action==='validate')return 'Terminar producción';
    if($resource==='restaurante.accounts')return match($action){'confirm'=>'Facturar','pay'=>'Cobrar','cancel'=>'Cerrar sin consumo',default=>accessActions()[$action]};
    return accessActions()[$action];
}
function accessResourceHelp(string $resource): string
{
    return match($resource){
        'venta_directa.sales'=>'Consultar permite revisar ventas realizadas. Crear es exclusivo para operar desde el contacto vendedor propio y genera orden, entrega y factura, sin confirmar cobros. Administrador no incluye Crear; puede agregarse expresamente mediante un grupo vendedor.',
        'compra_directa.purchases'=>'Consultar muestra compras directas de la empresa activa. Crear confirma orden, recepción física y factura del proveedor sin pagarla; requiere crear y confirmar órdenes de compra, generar recepción/factura y consultar costos. Registrar pago requiere además ese permiso en facturas de proveedor. Devolver requiere crear y confirmar notas de crédito, y devolver y validar recepciones. Los pagos quedan en proceso; las devoluciones no generan reembolsos automáticos.',
        'venta_directa.stock'=>'Consulta independiente del inventario para abastecimiento, sin ser vendedor. Incluye solo almacenes de la empresa activa no asignados a contactos vendedores, con reservas y disponibilidad. Se requiere también para aprobar solicitudes.',
        'venta_directa.requests'=>'Crear solicita mercancía o retorno de sobrantes sin mover stock. Aprobar con Todos autoriza cantidades y almacén central sin transferir ni reservar; Validar con Todos confirma la entrega o recepción física y genera la transferencia. Ambas requieren consultar inventario para abastecimiento. Cancelar con Propios cancela solicitudes propias; con Todos permite rechazarlas con motivo.',
        'venta_directa.returns'=>'Crear solicita devolución de una venta propia sin modificar documentos. Confirmar con Todos recibe las cantidades y registra devolución de inventario y nota de crédito vinculadas, sin reembolso automático. Cancelar con Todos rechaza la solicitud.',
        'venta_directa.closing'=>'Consultar muestra jornada y cierres autorizados. Crear envía un cierre propio con efectivo declarado y snapshot; Confirmar con Todos valida su revisión, sin confirmar cobros ni mover dinero.',
        'venta_directa.configuration'=>'Define por cliente un límite en moneda principal y política Advertir y permitir o Bloquear. El control considera deuda sin cobro confirmado y vencimientos; solo se aplica al crédito nuevo en Ventas Directas.',
        'inventario.products'=>'Productos principales y variantes comparten estos permisos. Costos y comisiones conservan sus permisos específicos.',
        'inventario.configuration'=>'Incluye categorías y la casilla Es para restaurante, además de almacenes y ubicaciones.',
        'produccion.boms'=>'Recetas o fórmulas: qué componentes y cuánto de cada uno se necesitan para fabricar un producto. Archivar oculta la lista para órdenes nuevas.',
        'produccion.orders'=>'Crear y Editar preparan órdenes en borrador. Confirmar reserva los componentes disponibles y Comprobar disponibilidad reserva lo que falte. Terminar producción consume los componentes y agrega el producto terminado y sus subproductos al inventario, con su costo. Editar también revisa los faltantes de ingredientes de los kits.',
        'restaurante.tables'=>'Consultar muestra el mapa. Editar permite marcar mesas libres, reservadas o por limpiar.',
        'restaurante.accounts'=>'Crear y Editar permiten tomar pedidos y gestionar mesas. Facturar y Cobrar se necesitan juntos para completar el cobro, incluidos pagos combinados, reparto y comprobante. Cerrar sin consumo descarta el pedido sin facturar.',
        'restaurante.configuration'=>'Crear y editar áreas y mesas. No concede permisos para cobrar.',
        'contabilidad.configuration'=>'Incluye monedas, tasas, cajas, bancos, medios de pago y Permitir vuelto. El cambio requiere un medio habilitado y una cuenta de tipo Caja.',
        default=>'',
    };
}

/** Suggestions only: no group or user receives these permissions automatically. */
function accessRestaurantTemplates(): array
{
    $specs=[
        'waiter'=>['Mesero','Toma pedidos en sus propias cuentas, sin facturar ni cobrar.',[
            'restaurante.tables'=>['all','read'],'restaurante.accounts'=>['own','read,create,edit'],'inventario.products'=>['all','read']]],
        'cashier'=>['Caja de restaurante','Consulta y cobra cuentas de cualquier mesero; puede actualizar el estado de las mesas.',[
            'restaurante.tables'=>['all','read,edit'],'restaurante.accounts'=>['all','read,confirm,pay'],
            'inventario.products'=>['all','read'],'contactos.contacts'=>['all','read']]],
        'manager'=>['Encargado de restaurante','Gestiona todas las cuentas, cierres sin consumo, áreas, mesas y cobros.',[
            'restaurante.tables'=>['all','read,edit'],'restaurante.accounts'=>['all','read,create,edit,cancel,confirm,pay'],
            'restaurante.configuration'=>['all','read,configure'],'inventario.products'=>['all','read'],
            'inventario.stock'=>['all','read'],'contactos.contacts'=>['all','read']]],
    ];
    $result=[];
    foreach($specs as $key=>[$name,$description,$resources]){
        $permissions=[];
        foreach($resources as $resource=>[$scope,$actions])foreach(explode(',',$actions) as $action)$permissions[$resource.'.'.$action]=$scope;
        $result[$key]=compact('name','description','permissions');
    }
    return $result;
}
function accessPermissionCatalog(): array
{
    $catalog = [];
    foreach (accessResources() as $resource=>$definition) {
        foreach ($definition['actions'] as $action) $catalog[$resource.'.'.$action] = [
            'resource'=>$resource,'module'=>$definition['module'],'action'=>$action,'allows_own'=>$definition['allows_own'],
            'label'=>$definition['label'].' · '.accessActionLabel($resource,$action),
        ];
    }
    return $catalog;
}

function accessAdministratorMinimum(): array
{
    return array_keys(array_filter(accessPermissionCatalog(),static fn($permission)=>$permission['module']==='ajustes'));
}

function accessInitialGroups(): array
{
    $specs = [
        'administrator'=>['Administrador','Administración del sistema y supervisión; vender y solicitar mercancía en Ventas Directas requiere un rol vendedor adicional.',[]],
        'direct_sales'=>['Vendedor de venta directa','Venta móvil y de escritorio desde su ubicación; solicita mercancía y registra cobros pendientes.',[
            'venta_directa.sales'=>['own','read,create,register_payment'],'venta_directa.requests'=>['own','read,create,cancel'],
            'venta_directa.returns'=>['own','read,create'],'venta_directa.closing'=>['own','read,create'],
            'contactos.contacts'=>['own','read,create'],'inventario.products'=>['all','read'],
            'ventas.orders'=>['own','read'],'inventario.deliveries'=>['own','read'],
            'contabilidad.customer_invoices'=>['own','read,register_payment'],
        ]],
        'direct_sales_manager'=>['Supervisor de venta directa','Consulta ventas y aprueba o rechaza solicitudes con transferencia interna.',[
            'venta_directa.sales'=>['all','read'],'venta_directa.requests'=>['all','read,confirm,validate,cancel'],
            'venta_directa.returns'=>['all','read,confirm,cancel'],'venta_directa.closing'=>['all','read,confirm'],
            'venta_directa.stock'=>['all','read'],
            'inventario.internal'=>['all','read'],
        ]],
        'sales'=>['Ventas','Ventas asignadas, clientes relacionados y consulta de sus comisiones.',[
            'dashboard.business'=>['own','read'],'dashboard.tasks'=>['own','read'],'dashboard.commissions'=>['own','read'],
            'contactos.contacts'=>['own','read,create,edit'], 'inventario.products'=>['all','read'],
            'inventario.configuration'=>['all','read'], 'ventas.configuration'=>['all','read'],
            'ventas.orders'=>['own','read,create,edit,send,confirm,cancel,create_delivery,create_invoice'],
            'ventas.commissions'=>['own','read'],'ventas.commission_payments'=>['own','read'],
            'inventario.deliveries'=>['own','read,send'],'contabilidad.customer_invoices'=>['own','read'],
        ]],
        'purchases'=>['Compras','Compras y proveedores; generación de recepciones y facturas de proveedor.',[
            'compra_directa.purchases'=>['all','read,create'],
            'dashboard.business'=>['all','read'],'dashboard.tasks'=>['all','read'],
            'contactos.contacts'=>['all','read,create,edit'], 'inventario.products'=>['all','read,view_cost'],
            'inventario.configuration'=>['all','read'],'compras.configuration'=>['all','read'],
            'compras.orders'=>['all','read,create,edit,send,confirm,cancel,create_receipt,create_invoice'],
            'inventario.receipts'=>['all','read'],'contabilidad.supplier_invoices'=>['all','read'],
        ]],
        'inventory'=>['Inventario','Productos, existencias, operaciones y configuración de almacenes.',[
            'dashboard.inventory'=>['all','read'],'dashboard.tasks'=>['all','read'],
            'contactos.contacts'=>['all','read'], 'inventario.products'=>['all','read,create,edit'],
            'inventario.deliveries'=>['all','read,create,edit,confirm,reserve,validate,cancel,return,send'],
            'inventario.receipts'=>['all','read,create,edit,confirm,reserve,validate,cancel,return'],
            'inventario.internal'=>['all','*'],'inventario.adjustments'=>['all','*'],'inventario.stock'=>['all','read'],
            'inventario.movements'=>['all','read'],'inventario.configuration'=>['all','read,configure'],
        ]],
        'accounting'=>['Contabilidad','Facturas, cobros, pagos, Tesorería y pagos de comisiones.',[
            'dashboard.business'=>['all','read'],'dashboard.tasks'=>['all','read'],'dashboard.cash_flow'=>['all','read'],
            'dashboard.commissions'=>['all','read'],'contactos.contacts'=>['all','read'],
            'inventario.products'=>['all','read,view_cost'],'ventas.orders'=>['all','read'],
            'compras.orders'=>['all','read'],'ventas.commissions'=>['all','*'],'ventas.commission_payments'=>['all','read'],
            'contabilidad.customer_invoices'=>['all','*'],'contabilidad.supplier_invoices'=>['all','*'],
            'contabilidad.customer_payments'=>['all','*'],'contabilidad.supplier_payments'=>['all','*'],
            'contabilidad.income'=>['all','*'],'contabilidad.expense'=>['all','*'],'contabilidad.transfer'=>['all','*'],
            'contabilidad.opening'=>['all','*'],'contabilidad.cash_flow'=>['all','read'],'contabilidad.configuration'=>['all','*'],
        ]],
        'readonly'=>['Consulta','Consulta operativa de productos, contactos y órdenes, sin permisos financieros iniciales.',[
            'dashboard.business'=>['all','read'],'dashboard.inventory'=>['all','read'],'dashboard.tasks'=>['all','read'],
            'contactos.contacts'=>['all','read'],'ventas.orders'=>['all','read'],'compras.orders'=>['all','read'],
            'inventario.products'=>['all','read'],'inventario.deliveries'=>['all','read'],'inventario.receipts'=>['all','read'],
            'inventario.internal'=>['all','read'],'inventario.adjustments'=>['all','read'],'inventario.stock'=>['all','read'],'inventario.movements'=>['all','read'],
        ]],
    ];
    $resources=accessResources(); $result=[];
    foreach ($specs as $key=>[$name,$description,$rows]) {
        $permissions=[];
        if ($key==='administrator') {
            $permissions=array_fill_keys(array_keys(accessPermissionCatalog()),'all');
            unset($permissions['venta_directa.sales.create'],$permissions['venta_directa.requests.create']);
            unset($permissions['venta_directa.sales.register_payment'],$permissions['venta_directa.returns.create'],$permissions['venta_directa.closing.create']);
        }
        else foreach ($rows as $resource=>[$scope,$actions]) {
            foreach ($actions==='*'?$resources[$resource]['actions']:explode(',',$actions) as $action) $permissions[$resource.'.'.$action]=$scope;
        }
        $result[$key]=['name'=>$name,'description'=>$description,'permissions'=>$permissions];
    }
    return $result;
}


