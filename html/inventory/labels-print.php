<?php $format=$page['format'];$showPrice=$page['showPrice'];$css=dirname(__DIR__,2).'/css/product-labels.css';$count=count($page['labels']); ?>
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
        <form class="labels-toolbar-options" method="get" action="etiquetas.php" data-labels-options>
            <?php foreach($page['ids'] as $id): ?><input type="hidden" name="ids[]" value="<?= (int)$id ?>"><?php endforeach; ?>
            <input type="hidden" name="source" value="<?= inventoryEscape($page['return']) ?>">
            <label>Formato <select name="format"><?php foreach(INVENTORY_LABEL_FORMATS as $key=>$label): ?><option value="<?= $key ?>" <?= $format===$key?'selected':'' ?>><?= inventoryEscape($label) ?></option><?php endforeach; ?></select></label>
            <label>Copias de cada una <input type="number" name="copies" min="1" max="<?= INVENTORY_LABEL_COPIES ?>" value="<?= (int)$page['copies'] ?>"></label>
            <label class="labels-check"><input type="checkbox" name="price" value="1" <?= $showPrice?'checked':'' ?>> Precio</label>
            <button type="submit" class="labels-secondary" data-labels-apply>Aplicar</button>
        </form>
        <div class="labels-toolbar-actions"><strong><?= $count ?> <?= $count===1?'etiqueta':'etiquetas' ?></strong><button type="button" data-labels-print <?= $count?'':'disabled' ?>>Imprimir</button><a href="<?= inventoryEscape($page['return']) ?>">Volver</a></div>
        <?php if($page['missing']): ?><p class="labels-warning">Sin código de barras, no se imprimen: <?= inventoryEscape(implode(', ',$page['missing'])) ?>. Usa «Generar códigos de barras» en ⚙ Opciones.</p><?php endif; ?>
        <p class="labels-hint">En la ventana de impresión elige escala 100 % (tamaño real) y sin márgenes<?= $format==='thermal'?', con el papel de 50 × 25 mm de tu impresora térmica':'' ?>.</p>
    </header>
    <main class="labels-sheet">
        <?php foreach($page['labels'] as $label): ?><article class="label">
            <p class="label-name"><?= inventoryEscape($label['name']) ?></p>
            <?= $label['svg'] ?>
            <p class="label-code"><?= inventoryEscape($label['barcode']) ?></p>
            <?php if($showPrice): ?><p class="label-price"><?= inventoryEscape($label['price'].' '.$label['currency_code']) ?></p><?php endif; ?>
        </article><?php endforeach; ?>
        <?php if(!$count): ?><p class="labels-empty">Ningún producto seleccionado tiene código de barras.</p><?php endif; ?>
    </main>
    <script>
        document.querySelector('[data-labels-print]').addEventListener('click',()=>window.print());
        const options=document.querySelector('[data-labels-options]');
        options.addEventListener('change',event=>{if(event.target.name!=='copies')options.requestSubmit();});
    </script>
</body>
</html>
