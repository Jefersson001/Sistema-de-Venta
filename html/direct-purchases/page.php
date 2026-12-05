<?php $e=static fn($v)=>htmlspecialchars((string)($v??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');$detail=$page['detail'];$catalogs=$page['catalogs'];$history=($_GET['view']??'')==='history'; ?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Compras Directas | Konta</title>
<?php require dirname(__DIR__).'/partials/favicon.php'; ?>
<link rel="stylesheet" href="../../css/app.css"><link rel="stylesheet" href="../../css/modules.css"><link rel="stylesheet" href="../../css/direct-sales.css"><link rel="stylesheet" href="../../css/searchable-select.css">
<script src="../../js/app.js?v=<?= filemtime(dirname(__DIR__,2).'/js/app.js') ?>" defer></script><script src="../../js/searchable-select.js" defer></script>
<?php require dirname(__DIR__).'/partials/theme.php'; ?>
<link rel="stylesheet" href="../../css/direct-purchases.css?v=<?= filemtime(dirname(__DIR__,2).'/css/direct-purchases.css') ?>"><script src="../../js/direct-purchases.js?v=<?= filemtime(dirname(__DIR__,2).'/js/direct-purchases.js') ?>" defer></script>
</head><body class="module-workspace direct-workspace" data-module="compra_directa"><div class="app-shell">
<?php require dirname(__DIR__).'/partials/top-navigation.php'; ?>
<main class="direct-main" data-purchase-scope="<?= companyActiveId().'-'.(int)permissionUser()['id'] ?>" data-purchase-completed="<?= $e($detail['request_key']??'') ?>"><header class="direct-heading"><div><a class="overview-link" href="../../index.php">← Módulos</a><h1>Compras Directas</h1><p>Compra, recibe mercancía y registra la factura en un paso.</p></div></header>
<nav class="direct-tabs" aria-label="Compras Directas"><?php if(permissionHas('compra_directa.purchases','create')): ?><a href="index.php" <?= !$history&&!$detail?'aria-current="page"':'' ?>>Comprar</a><?php endif; ?><a href="index.php?view=history" <?= $history?'aria-current="page"':'' ?>>Historial</a></nav>
<?php foreach($page['errors'] as $error): ?><p class="notice notice-error" role="alert"><?= $e($error) ?></p><?php endforeach; ?>
<?php if($detail): ?>
<?php require __DIR__.'/detail.php'; ?>
<?php elseif($history): ?>
<?php require __DIR__.'/history.php'; ?>
<?php elseif(permissionHas('compra_directa.purchases','create')): ?>
<form method="post" data-purchase-checkout>
<input type="hidden" name="action" value="direct_purchase"><input type="hidden" name="csrf" value="<?= $e($_SESSION['auth_csrf']) ?>"><input type="hidden" name="request_key" value="<?= $e($page['input']['request_key']??$page['key']) ?>"><input type="hidden" name="lines_json" data-purchase-lines value="<?= $e($page['input']['lines_json']??'[]') ?>">
<section class="contact-sheet"><h2>Datos de la compra</h2><?php if(permissionHas('contactos.contacts','create')&&permissionHas('contactos.contacts','read')): ?><div class="sales-new-customer"><label><input type="checkbox" data-unregistered-customer> Proveedor no registrado</label><button type="button" class="contact-button" data-create-sales-customer hidden>Crear proveedor</button></div><?php endif; ?><div class="contact-form-grid">
<label>Proveedor *<select name="supplier_id" required data-partner-phone-source data-purchase-supplier><option value="">Selecciona o busca un proveedor</option><?php foreach($catalogs['customers'] as $supplier): ?><option value="<?= (int)$supplier['id'] ?>" data-phone="<?= $e($supplier['phone']) ?>" <?= (string)($page['input']['supplier_id']??'')===(string)$supplier['id']?'selected':'' ?>><?= $e($supplier['name']) ?></option><?php endforeach; ?></select></label><?php require dirname(__DIR__).'/partials/partner-phone.php'; ?>
<label>Recibir en *<select name="destination_location_id" required><option value="">Selecciona almacén / ubicación</option><?php foreach($catalogs['destinations'] as $location): ?><option value="<?= (int)$location['id'] ?>" <?= (string)($page['input']['destination_location_id']??'')===(string)$location['id']?'selected':'' ?>><?= $e($location['warehouse_name'].' / '.$location['name']) ?></option><?php endforeach; ?></select></label>
<label>Términos de pago *<select name="payment_term_id" required><option value="">Selecciona un plazo</option><?php foreach($catalogs['terms'] as $term): ?><option value="<?= (int)$term['id'] ?>" <?= (string)($page['input']['payment_term_id']??'')===(string)$term['id']?'selected':'' ?>><?= $e($term['name']) ?></option><?php endforeach; ?></select></label>
<label>Moneda<select name="currency_code"><?php foreach(accountingCurrencyCodes($catalogs['settings']) as $code): ?><option <?= ($page['input']['currency_code']??$catalogs['settings']['primary_code'])===$code?'selected':'' ?>><?= $e($code) ?></option><?php endforeach; ?></select></label>
<label>Fecha de compra *<input type="date" name="order_date" required value="<?= $e($page['input']['order_date']??commerceToday()) ?>"></label>
</div><p class="section-subtitle">Confirma cuando hayas recibido la mercancía. La factura se registra pendiente de pago; podrás registrar el pago desde el detalle de esta compra.</p></section>
<div class="purchase-workspace"><section class="contact-sheet"><h2>Productos</h2><label>Buscar producto<input type="search" data-purchase-search placeholder="Nombre del producto…"></label><div class="purchase-catalog" data-purchase-catalog></div><nav class="purchase-catalog-pager"><button class="contact-button" type="button" data-purchase-prev>Anterior</button><button class="contact-button" type="button" data-purchase-more>Siguiente</button></nav><p role="status" data-purchase-search-status></p></section>
<section class="contact-sheet purchase-cart" id="purchase-cart"><h2>Carrito de compra</h2><div data-purchase-cart></div><p data-purchase-total role="status"></p><p class="section-subtitle">El total incluye los impuestos seleccionados.</p><button class="contact-button contact-button-primary" type="submit">Confirmar compra y recepción</button><p role="alert" data-purchase-error></p></section></div>
<a href="#purchase-cart" class="contact-button purchase-cart-shortcut">Ver carrito <span data-purchase-count>0</span></a>
</form>
<?php if(permissionHas('contactos.contacts','create')&&permissionHas('contactos.contacts','read')){ob_start();require dirname(__DIR__).'/partials/customer-dialog.php';echo str_replace('Crear cliente','Crear proveedor',ob_get_clean());} ?>
<script type="application/json" data-purchase-data><?= json_encode(['products'=>$catalogs['products'],'taxes'=>$catalogs['taxes'],'supplierPrices'=>$catalogs['supplierPrices'],'settings'=>$catalogs['settings']],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<?php else: ?><p class="notice">Puedes consultar las compras en el historial.</p><?php endif; ?>
</main></div></body></html>
