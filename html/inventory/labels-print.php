<?php $format=$page['format'];$showPrice=$page['showPrice'];$css=dirname(__DIR__,2).'/css/product-labels.css'; ?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Etiquetas de productos</title>
    <link rel="stylesheet" href="../../css/product-labels.css?v=<?= filemtime($css) ?>">
    <style>@page{<?= $format==='a4'?'size:A4;margin:0':'size:50mm 25mm;margin:0' ?>}</style>
</head>
<body class="labels-print labels-<?= $format ?>">
    <header class="labels-toolbar">
        <div><strong><?= count($page['labels']) ?> <?= count($page['labels'])===1?'etiqueta':'etiquetas' ?></strong> · <?= inventoryEscape(INVENTORY_LABEL_FORMATS[$format]) ?></div>
        <div class="labels-toolbar-actions"><button type="button" onclick="window.print()" <?= $page['labels']?'':'disabled' ?>>Imprimir</button><a href="etiquetas.php">Volver</a></div>
        <?php if($page['missing']): ?><p class="labels-warning">Sin código, no se imprimen: <?= inventoryEscape(implode(', ',$page['missing'])) ?>. Genera su código desde Etiquetas.</p><?php endif; ?>
        <p class="labels-hint">En la ventana de impresión elige escala 100 % (tamaño real) y sin márgenes<?= $format==='thermal'?', con el papel de 50 × 25 mm de tu impresora térmica':'' ?>.</p>
    </header>
    <main class="labels-sheet">
        <?php foreach($page['labels'] as $label): ?><article class="label">
            <p class="label-name"><?= inventoryEscape($label['name']) ?></p>
            <?= $label['svg'] ?>
            <p class="label-code"><?= inventoryEscape($label['barcode']) ?></p>
            <?php if($showPrice): ?><p class="label-price"><?= inventoryEscape($label['price'].' '.$label['currency_code']) ?></p><?php endif; ?>
        </article><?php endforeach; ?>
        <?php if(!$page['labels']): ?><p class="labels-empty">No hay etiquetas para imprimir. Vuelve, indica cantidades y comprueba que los productos tengan código.</p><?php endif; ?>
    </main>
</body>
</html>
