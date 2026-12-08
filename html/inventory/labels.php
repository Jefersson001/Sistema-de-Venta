<?php $page=$modulePageData; ?>
<?php if($page['flash']): ?><p class="notice notice-success" role="status"><?= inventoryEscape($page['flash']) ?></p><?php endif; ?>
<?php if($page['errors']): ?><div class="notice notice-error" role="alert"><strong>Revisa la siguiente información</strong><ul><?php foreach($page['errors'] as $error): ?><li><?= inventoryEscape($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if($page['available']): ?>
<section aria-labelledby="labels-title" data-labels>
    <div class="contact-toolbar"><div><p class="eyebrow">INVENTARIO · PRODUCTOS</p><h1 id="labels-title">Etiquetas y códigos de barras</h1><p class="section-subtitle">Indica cuántas etiquetas quieres de cada producto y ábrelas para imprimir. A los productos sin código de fábrica se les puede generar un código interno (EAN-13 que empieza por 20), que leen el lector y la cámara de Ventas directas.</p></div></div>
    <form class="contact-search labels-search" method="get" action="etiquetas.php"><label><span class="visually-hidden">Buscar producto</span><input type="search" name="q" value="<?= inventoryEscape($page['search']) ?>" placeholder="Buscar por nombre o código…"></label><button class="contact-button" type="submit">Buscar</button></form>
    <form method="get" action="etiquetas.php" target="_blank" id="labels-form" data-labels-form>
        <input type="hidden" name="print" value="1">
        <div class="labels-options">
            <label>Formato<select name="format"><?php foreach(INVENTORY_LABEL_FORMATS as $key=>$label): ?><option value="<?= $key ?>" <?= $page['format']===$key?'selected':'' ?>><?= inventoryEscape($label) ?></option><?php endforeach; ?></select></label>
            <label class="contact-check"><input type="checkbox" name="price" value="1" <?= $page['showPrice']?'checked':'' ?>> Mostrar precio (con impuesto)</label>
            <button class="contact-button" type="button" data-labels-fill>Poner 1 a los mostrados</button>
            <button class="contact-button" type="button" data-labels-clear>Vaciar cantidades</button>
            <button class="contact-button contact-button-primary" type="submit" data-labels-print>Imprimir etiquetas</button>
        </div>
        <p class="section-subtitle" data-labels-total aria-live="polite"></p>
        <div class="contact-table-wrap" role="region" aria-label="Productos para etiquetar" tabindex="0"><table class="contact-table labels-table"><thead><tr><th scope="col">Producto</th><th scope="col">Código de barras</th><th scope="col">Precio</th><th scope="col">Etiquetas</th></tr></thead><tbody>
            <?php foreach($page['products'] as $product): ?><tr><td><a class="contact-name" href="index.php?id=<?= (int)$product['id'] ?>"><?= inventoryEscape($product['name']) ?></a></td><td><?= ($product['barcode']??'')!==''?'<code>'.inventoryEscape($product['barcode']).'</code>':'<span class="labels-missing">Sin código</span>' ?></td><td><?= inventoryEscape($product['sale_price'].' '.$product['currency_code']) ?></td><td><input class="labels-qty" name="qty[<?= (int)$product['id'] ?>]" type="number" min="0" max="<?= INVENTORY_LABEL_LIMIT ?>" step="1" inputmode="numeric" value="<?= (int)($page['quantities'][(int)$product['id']]??0)?:'' ?>" aria-label="Etiquetas de <?= inventoryEscape($product['name']) ?>" data-labels-qty data-has-code="<?= ($product['barcode']??'')!==''?'1':'0' ?>"></td></tr><?php endforeach; ?>
            <?php if(!$page['products']): ?><tr><td colspan="4" class="contact-empty">No hay productos de mercancía que coincidan con la búsqueda.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php if(count($page['products'])>=200): ?><p class="section-subtitle">Se muestran los primeros 200 productos. Usa el buscador para encontrar otros.</p><?php endif; ?>
    </form>
    <?php if($page['canGenerate']): ?>
    <div class="labels-generate">
        <button class="contact-button" type="submit" form="labels-generate-form" name="scope" value="selected" data-labels-generate>Generar código a los marcados sin código</button>
        <?php if($page['missingCount']): ?><button class="contact-button" type="submit" form="labels-generate-form" name="scope" value="all" data-labels-generate-all>Generar código a todos los productos sin código (<?= (int)$page['missingCount'] ?>)</button><?php endif; ?>
        <p class="section-subtitle">Los productos que ya tienen código, de fábrica o interno, no cambian.</p>
    </div>
    <form method="post" action="etiquetas.php" id="labels-generate-form" hidden><input type="hidden" name="csrf" value="<?= inventoryEscape($page['csrf']) ?>"><input type="hidden" name="action" value="generate_barcodes"><input type="hidden" name="q" value="<?= inventoryEscape($page['search']) ?>"></form>
    <?php endif; ?>
</section>
<script src="../../js/product-labels.js?v=<?= filemtime(dirname(__DIR__,2).'/js/product-labels.js') ?>" defer></script>
<?php endif; ?>
