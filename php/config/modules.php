<?php

declare(strict_types=1);

return [
    'dashboard' => [
        'name' => 'Dashboard',
        'description' => 'Consulta el resumen del negocio, pendientes y alertas.',
        'category' => 'Panel de control',
        'initials' => 'DB',
        'color' => 'violet',
        'features' => ['Indicadores del negocio', 'Acciones rápidas', 'Pendientes y alertas'],
    ],
    'contactos' => [
        'name' => 'Contactos',
        'description' => 'Centraliza clientes, proveedores y sus datos.',
        'category' => 'Relaciones',
        'initials' => 'CO',
        'color' => 'blue',
        'features' => ['Clientes y proveedores', 'Datos de contacto', 'Historial de relaciones'],
    ],
    'inventario' => [
        'name' => 'Inventario',
        'description' => 'Organiza productos, existencias y movimientos.',
        'category' => 'Operaciones',
        'initials' => 'IN',
        'color' => 'emerald',
        'features' => ['Productos y categorías', 'Existencias', 'Movimientos de almacén'],
    ],
    'produccion' => [
        'name' => 'Producción',
        'description' => 'Fabrica productos a partir de sus componentes y actualiza el inventario.',
        'category' => 'Operaciones',
        'initials' => 'PR',
        'color' => 'amber',
        'features' => ['Listas de materiales', 'Órdenes de producción', 'Costo real de fabricación'],
    ],
    'compras' => [
        'name' => 'Compras',
        'description' => 'Da seguimiento a proveedores y órdenes de compra.',
        'category' => 'Operaciones',
        'initials' => 'CM',
        'color' => 'amber',
        'features' => ['Solicitudes de compra', 'Órdenes a proveedores', 'Recepción de productos'],
    ],
    'ventas' => [
        'name' => 'Ventas',
        'description' => 'Administra oportunidades, pedidos y ventas.',
        'category' => 'Operaciones',
        'initials' => 'VE',
        'color' => 'violet',
        'features' => ['Órdenes de venta', 'Pedidos de clientes', 'Seguimiento de ventas'],
    ],
    'contabilidad' => [
        'name' => 'Contabilidad',
        'description' => 'Prepara el control financiero y contable del negocio.',
        'category' => 'Contabilidad',
        'initials' => 'CT',
        'color' => 'rose',
        'features' => ['Ingresos y gastos', 'Cuentas por cobrar y pagar', 'Reportes financieros'],
    ],
    'restaurante' => [
        'name' => 'Restaurante',
        'description' => 'Organiza las áreas, mesas y cuentas de tu restaurante.',
        'category' => 'Operaciones',
        'initials' => 'RE',
        'color' => 'emerald',
        'features' => ['Mapa de mesas', 'Cuentas y atención', 'Áreas del restaurante'],
    ],
    'venta_directa' => [
        'name'=>'Ventas Directas','description'=>'Vende desde tu teléfono o computadora y solicita mercancía.',
        'category'=>'Operaciones','initials'=>'VD','color'=>'violet',
        'features'=>['Venta rápida','Mi inventario','Solicitudes de mercancía'],
    ],
    'compra_directa' => [
        'name'=>'Compras Directas','description'=>'Compra, recibe mercancía y genera la factura del proveedor en un paso.',
        'category'=>'Operaciones','initials'=>'CD','color'=>'emerald',
        'features'=>['Compra rápida','Recepción inmediata','Historial de compras'],
    ],
    'ajustes' => [
        'name' => 'Ajustes',
        'description' => 'Configura tu empresa y las opciones de cada módulo.',
        'category' => 'Administración',
        'initials' => 'AJ',
        'color' => 'blue',
        'features' => ['Ajustes generales', 'Datos de Empresa', 'Grupos de acceso', 'Usuarios'],
    ],
];
