<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#00ad78">
    <title><?= $isConfiguration ? 'Configuración | ' : '' ?><?= htmlspecialchars($module['name'], ENT_QUOTES, 'UTF-8') ?> | Konta</title><?php require __DIR__.'/partials/favicon.php'; ?>
    <link rel="stylesheet" href="../../css/app.css?v=<?= filemtime(dirname(__DIR__) . '/css/app.css') ?>">
    <link rel="stylesheet" href="../../css/modules.css?v=<?= filemtime(dirname(__DIR__) . '/css/modules.css') ?>">
    <link rel="stylesheet" href="../../css/searchable-select.css?v=<?= filemtime(dirname(__DIR__) . '/css/searchable-select.css') ?>">
    <script src="../../js/app.js?v=<?= filemtime(dirname(__DIR__) . '/js/app.js') ?>" defer></script>
    <script src="../../js/modules.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules.js') ?>" defer></script>
    <script src="../../js/searchable-select.js?v=<?= filemtime(dirname(__DIR__) . '/js/searchable-select.js') ?>" defer></script>
    <script src="../../js/unsaved-changes.js?v=<?= filemtime(dirname(__DIR__) . '/js/unsaved-changes.js') ?>" defer></script>
    <script src="../../js/record-actions.js?v=<?= filemtime(dirname(__DIR__) . '/js/record-actions.js') ?>" defer></script>
    <script src="../../js/payment-proofs.js?v=<?= filemtime(dirname(__DIR__) . '/js/payment-proofs.js') ?>" defer></script>
    <script src="../../js/geolocation.js?v=<?= filemtime(dirname(__DIR__) . '/js/geolocation.js') ?>" defer></script>
    <?php if($moduleKey==='restaurante'): ?>
    <link rel="stylesheet" href="../../css/restaurant.css?v=<?= filemtime(dirname(__DIR__).'/css/restaurant.css') ?>">
    <script src="../../js/restaurant.js?v=<?= filemtime(dirname(__DIR__).'/js/restaurant.js') ?>" defer></script>
    <script src="../../js/restaurant-checkout.js?v=<?= filemtime(dirname(__DIR__).'/js/restaurant-checkout.js') ?>" defer></script>
    <?php endif; ?>
<?php require __DIR__.'/partials/theme.php'; ?></head>
<body class="module-workspace<?= !empty($modulePageData['salesWizard']) ? ' contact-sales-wizard' : '' ?>" data-module="<?= htmlspecialchars($moduleKey,ENT_QUOTES,'UTF-8') ?>">
    <div class="app-shell">
        <?php $homeHref = '../../index.php'; $isHomePage = false; require __DIR__ . '/partials/top-navigation.php'; ?>
        <main class="main-area">
            <div class="page-content module-page">
                <?php if ($moduleKey !== 'dashboard'): ?><nav class="module-navigation" aria-label="Secciones de <?= htmlspecialchars($module['name'], ENT_QUOTES, 'UTF-8') ?>">
                    <?php if ($moduleKey === 'restaurante'): ?>
                        <a class="module-navigation-link <?= ($modulePageData['area']??'')==='map'?'module-navigation-active':'' ?>" href="index.php">Mapa de mesas</a>
                        <a class="module-navigation-link <?= ($modulePageData['area']??'')==='accounts'?'module-navigation-active':'' ?>" href="cuentas.php">Cuentas</a>
                    <?php elseif ($moduleKey === 'produccion'): ?>
                        <?php if (permissionHas('produccion.orders')): ?><a class="module-navigation-link <?= ($modulePageData['area']??'')==='orders'?'module-navigation-active':'' ?>" href="index.php" <?= ($modulePageData['area']??'')==='orders'?'aria-current="page"':'' ?>>Órdenes de producción</a><?php endif; ?>
                        <?php if (permissionHas('produccion.orders')): ?><a class="module-navigation-link <?= ($modulePageData['area']??'')==='shortages'?'module-navigation-active':'' ?>" href="faltantes.php" <?= ($modulePageData['area']??'')==='shortages'?'aria-current="page"':'' ?>>Faltantes de kits</a><?php endif; ?>
                        <?php if (permissionHas('produccion.boms')): ?><a class="module-navigation-link <?= ($modulePageData['area']??'')==='boms'?'module-navigation-active':'' ?>" href="listas.php" <?= ($modulePageData['area']??'')==='boms'?'aria-current="page"':'' ?>>Listas de materiales</a><?php endif; ?>
                        <?php if (permissionHas('produccion.orders')): ?><a class="module-navigation-link <?= ($modulePageData['area']??'')==='module_reports'?'module-navigation-active':'' ?>" href="reportes.php" <?= ($modulePageData['area']??'')==='module_reports'?'aria-current="page"':'' ?>>Reportes</a><?php endif; ?>
                    <?php elseif ($moduleKey === 'ajustes'): ?>
                        <a class="module-navigation-link <?= ($modulePageData['area']??'')==='licenses'?'module-navigation-active':'' ?>" href="licencias.php" <?= ($modulePageData['area']??'')==='licenses'?'aria-current="page"':'' ?>>Licencias</a>
                        <a class="module-navigation-link <?= ($modulePageData['area']??'')==='settings'?'module-navigation-active':'' ?>" href="index.php" <?= ($modulePageData['area']??'')==='settings'?'aria-current="page"':'' ?>>Ajustes generales</a>
                        <a class="module-navigation-link <?= ($modulePageData['area']??'')==='company'?'module-navigation-active':'' ?>" href="empresa.php" <?= ($modulePageData['area']??'')==='company'?'aria-current="page"':'' ?>>Empresa</a>
                        <a class="module-navigation-link <?= ($modulePageData['area']??'')==='groups'?'module-navigation-active':'' ?>" href="grupos.php" <?= ($modulePageData['area']??'')==='groups'?'aria-current="page"':'' ?>>Grupos de acceso</a>
                        <a class="module-navigation-link <?= ($modulePageData['area']??'')==='users'?'module-navigation-active':'' ?>" href="usuarios.php" <?= ($modulePageData['area']??'')==='users'?'aria-current="page"':'' ?>>Usuarios</a>
                    <?php elseif (in_array($moduleKey, ['ventas', 'compras'], true)): ?>
                        <?php $isOrderArea = !$isConfiguration && !in_array($modulePageData['area']??'', ['commissions','commission_payments','module_reports'], true); ?>
                        <details class="module-menu"><summary class="module-navigation-link <?= $isOrderArea ? 'module-navigation-active' : '' ?>">Órdenes <span aria-hidden="true">▾</span></summary><div class="module-menu-options"><a href="index.php" <?= $isOrderArea ? 'aria-current="page"' : '' ?>><?= $moduleKey === 'ventas' ? 'Órdenes de venta' : 'Solicitudes de cotización' ?></a></div></details>
                        <?php if($moduleKey==='ventas'): ?><details class="module-menu"><summary class="module-navigation-link <?= in_array($modulePageData['area']??'', ['commissions','commission_payments'], true)?'module-navigation-active':'' ?>">Comisiones <span aria-hidden="true">▾</span></summary><div class="module-menu-options"><a href="comisiones.php" <?= ($modulePageData['area']??'')==='commissions'?'aria-current="page"':'' ?>>Comisiones</a><a href="pagos-comisiones.php" <?= ($modulePageData['area']??'')==='commission_payments'?'aria-current="page"':'' ?>>Pagos de comisiones</a></div></details><?php endif; ?>
                        <?php if(permissionHas($moduleKey.'.orders')): ?><a class="module-navigation-link <?= ($modulePageData['area']??'')==='module_reports' ? 'module-navigation-active' : '' ?>" href="reportes.php" <?= ($modulePageData['area']??'')==='module_reports' ? 'aria-current="page"' : '' ?>>Reportes</a><?php endif; ?>
                    <?php elseif ($moduleKey === 'contabilidad'): ?>
                        <?php foreach (['customer' => 'Clientes', 'supplier' => 'Proveedores'] as $invoiceType => $invoiceLabel): ?><details class="module-menu"><summary class="module-navigation-link <?= ! $isConfiguration && ($modulePageData['type'] ?? '') === $invoiceType ? 'module-navigation-active' : '' ?>"><?= $invoiceLabel ?> <span aria-hidden="true">▾</span></summary><div class="module-menu-options"><a href="index.php?type=<?= $invoiceType ?>">Facturas</a><a href="pagos.php?type=<?= $invoiceType ?>">Pagos</a></div></details><?php endforeach; ?>
                        <details class="module-menu"><summary class="module-navigation-link <?= in_array($modulePageData['area']??'',['cash_flow','outstanding','module_reports'],true) ? 'module-navigation-active' : '' ?>">Reportes <span aria-hidden="true">▾</span></summary><div class="module-menu-options"><a href="reportes.php" <?= ($modulePageData['area'] ?? '') === 'module_reports' ? 'aria-current="page"' : '' ?>>Libros y listados</a><a href="ingresos-egresos.php" <?= ($modulePageData['area'] ?? '') === 'cash_flow' ? 'aria-current="page"' : '' ?>>Ingresos y egresos</a><a href="cuentas-pendientes.php" <?= ($modulePageData['area']??'')==='outstanding'?'aria-current="page"':'' ?>>Cuentas por cobrar y por pagar</a></div></details>
                        <details class="module-menu"><summary class="module-navigation-link <?= ($modulePageData['area']??'')==='treasury'?'module-navigation-active':'' ?>">Tesorería <span aria-hidden="true">▾</span></summary><div class="module-menu-options"><a href="tesoreria.php">Movimientos de dinero</a><a href="tesoreria.php?kind=transfer">Transferencias internas</a><a href="tesoreria.php?kind=opening">Saldos iniciales</a><a href="tesoreria.php?kind=income">Otros ingresos</a><a href="tesoreria.php?kind=expense">Otros egresos</a></div></details>
                    <?php elseif ($moduleKey === 'inventario'): ?>
                        <?php $isProductArea=!$isConfiguration&&!in_array($modulePageData['area']??'',['operations','reports','module_reports','lots','adjustments','uoms'],true); ?>
                        <details class="module-menu"><summary class="module-navigation-link <?= ($isProductArea||($modulePageData['area']??'')==='lots')?'module-navigation-active':'' ?>">Productos <span aria-hidden="true">▾</span></summary><div class="module-menu-options"><a href="index.php" <?= $isProductArea&&!in_array($modulePageData['area']??'',['variants','variant_form','labels'],true)?'aria-current="page"':'' ?>>Productos</a><a href="lotes.php" <?= ($modulePageData['area']??'')==='lots'?'aria-current="page"':'' ?>>Lotes y números de serie</a><a href="variantes.php" <?= in_array($modulePageData['area']??'',['variants','variant_form'],true)?'aria-current="page"':'' ?>>Variantes del producto</a></div></details>
                    <?php else: ?>
                        <?php $isOverview = ! $isConfiguration && ! in_array($modulePageData['area'] ?? '', ['operations', 'reports'], true); ?>
                        <a class="module-navigation-link <?= $isOverview ? 'module-navigation-active' : '' ?>" href="index.php" <?= $isOverview ? 'aria-current="page"' : '' ?>><?= $moduleKey === 'contactos' ? 'Contactos' : ($moduleKey === 'inventario' ? 'Productos' : 'Vista general') ?></a>
                    <?php endif; ?>
                    <?php if ($moduleKey === 'inventario'): ?>
                        <details class="module-menu"><summary class="module-navigation-link <?= in_array($modulePageData['area'] ?? '', ['operations','adjustments'], true) ? 'module-navigation-active' : '' ?>">Operaciones <span aria-hidden="true">▾</span></summary><div class="module-menu-options">
                            <?php foreach (['delivery' => 'Entregas', 'receipt' => 'Recepciones', 'internal' => 'Interno'] as $operationType => $operationLabel): ?><a href="operaciones.php?type=<?= $operationType ?>" <?= ($modulePageData['area'] ?? '') === 'operations' && ($modulePageData['type'] ?? '') === $operationType ? 'aria-current="page"' : '' ?>><?= $operationLabel ?></a><?php endforeach; ?>
                            <?php if (permissionHas('inventario.adjustments')): ?><a href="ajustes.php" <?= ($modulePageData['area'] ?? '') === 'adjustments' ? 'aria-current="page"' : '' ?>>Ajustes de inventario</a><?php endif; ?>
                        </div></details>
                        <?php $isReportArea=in_array($modulePageData['area']??'',['reports','module_reports'],true); ?><a class="module-navigation-link <?= $isReportArea ? 'module-navigation-active' : '' ?>" href="reportes.php" <?= ($modulePageData['area']??'')==='module_reports' ? 'aria-current="page"' : '' ?>>Reportes</a>
                    <?php endif; ?>
                    <?php if (!in_array($moduleKey,['dashboard','ajustes','produccion'],true)): ?><?php $isConfigurationArea=$isConfiguration||($modulePageData['area']??'')==='uoms'; ?><a class="module-navigation-link <?= $isConfigurationArea ? 'module-navigation-active' : '' ?>" href="configuracion.php" <?= $isConfigurationArea ? 'aria-current="page"' : '' ?>><span aria-hidden="true">⚙</span> Configuración</a><?php endif; ?>
                </nav><?php endif; ?>
                <?php if (empty($modulePageData['salesWizard'])) require __DIR__.'/partials/module-context.php'; ?>
                <?php if (($modulePageData['area'] ?? '') === 'module_reports'): ?>
                    <?php require __DIR__.'/reports/page.php'; ?>
                <?php elseif ($moduleKey === 'restaurante' && $modulePageData !== null): ?>
                    <?php require __DIR__.'/restaurant/page.php'; ?>
                <?php elseif ($moduleKey === 'ajustes' && $modulePageData !== null): ?>
                    <?php require __DIR__.'/settings/page.php'; ?>
                <?php elseif ($moduleKey === 'produccion' && ! $isConfiguration && $modulePageData !== null): ?>
                    <?php require __DIR__.'/production/'.match($modulePageData['area']??''){'boms'=>'boms.php','shortages'=>'shortages.php',default=>'orders.php'}; ?>
                <?php elseif ($moduleKey === 'dashboard' && ! $isConfiguration && $modulePageData !== null): ?>
                    <?php require __DIR__ . '/dashboard.php'; ?>
                <?php elseif ($moduleKey === 'contactos' && $modulePageData !== null): ?>
                    <?php require __DIR__ . '/contacts/page.php'; ?>
                <?php elseif ($moduleKey === 'inventario' && $modulePageData !== null): ?>
                    <?php require __DIR__ . ($isConfiguration ? '/inventory/configuration.php' : (match ($modulePageData['area'] ?? '') { 'lots' => '/inventory/lots.php', 'adjustments' => '/inventory/adjustments.php', 'operations' => '/inventory/operations.php', 'reports' => '/inventory/reports.php', 'variants' => '/inventory/variants.php', 'uoms' => '/inventory/uoms.php', 'labels' => '/inventory/labels.php', default => '/inventory/products.php' })); ?>
                <?php elseif ($moduleKey === 'ventas' && ! $isConfiguration && $modulePageData !== null): ?>
                    <?php require __DIR__ . (match ($modulePageData['area']??'') { 'commissions'=>'/sales/commissions.php', 'commission_payments'=>'/sales/commission-payments.php', default=>'/sales/page.php' }); ?>
                <?php elseif ($moduleKey === 'contabilidad' && $isConfiguration && $modulePageData !== null): ?>
                    <?php require __DIR__ . (match ($modulePageData['area'] ?? '') { 'currencies' => '/accounting/currencies.php', 'payment_configuration' => '/accounting/payment-configuration.php', default => '/accounting/configuration.php' }); ?>
                <?php elseif ($moduleKey === 'contabilidad' && ! $isConfiguration && $modulePageData !== null): ?>
                    <?php require __DIR__ . (match ($modulePageData['area']??'') { 'treasury'=>'/accounting/treasury.php', 'cash_flow'=>'/accounting/cash-flow.php','outstanding'=>'/accounting/outstanding.php', 'payments'=>'/accounting/payments.php', default=>'/accounting/invoices.php' }); ?>
                <?php elseif ($moduleKey === 'compras' && ! $isConfiguration && ($modulePageData['area'] ?? '') === 'purchase_order'): ?>
                    <?php require __DIR__ . '/purchases/page.php'; ?>
                <?php elseif ($isConfiguration && in_array($moduleKey, ['compras', 'ventas'], true) && $modulePageData !== null): ?>
                    <?php require __DIR__ . '/taxes/configuration.php'; ?>
                <?php elseif ($isConfiguration): ?>
                    <?php require __DIR__ . '/module-configuration.php'; ?>
                <?php else: ?>
                <section class="module-hero">
                    <span class="module-icon icon-<?= htmlspecialchars($module['color'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($module['initials'], ENT_QUOTES, 'UTF-8') ?></span>
                    <p class="eyebrow"><?= htmlspecialchars($module['category'], ENT_QUOTES, 'UTF-8') ?></p>
                    <h1><?= htmlspecialchars($module['name'], ENT_QUOTES, 'UTF-8') ?></h1>
                    <p class="welcome-description"><?= htmlspecialchars($module['description'], ENT_QUOTES, 'UTF-8') ?></p>
                    <span class="module-status"><span></span> Módulo en desarrollo</span>
                </section>
                <section class="module-plan">
                    <div><p class="eyebrow">PRÓXIMAMENTE</p><h2>Un espacio listo para construir</h2><p class="section-subtitle">Esta sección es el punto de partida. Sus funciones se irán agregando sin mezclar su código con otros módulos.</p></div>
                    <ul>
                        <?php foreach ($module['features'] as $feature): ?>
                            <li><span aria-hidden="true">✦</span><?= htmlspecialchars($feature, ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                </section>
                <?php endif; ?>
            </div>
        </main>
    </div>
</body>
</html>
