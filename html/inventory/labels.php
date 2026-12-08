<?php $page=$modulePageData;$missing=$page['missing']; ?>
<?php if($page['errors']): ?><div class="notice notice-error" role="alert"><strong>Revisa la siguiente información</strong><ul><?php foreach($page['errors'] as $error): ?><li><?= inventoryEscape($error) ?></li><?php endforeach; ?></ul></div><p><a class="contact-button" href="<?= inventoryEscape($page['return']) ?>">Volver a productos</a></p><?php endif; ?>
<?php if($page['available']): ?>
<section class="contact-sheet labels-generate" aria-labelledby="labels-title">
    <h1 id="labels-title">Generar códigos de barras</h1>
    <?php if($missing): ?>
        <p>Se generará un código interno (EAN-13 que empieza por 20) a <strong><?= count($missing) ?> <?= count($missing)===1?'producto':'productos' ?></strong>:</p>
        <ul class="labels-generate-list"><?php foreach(array_slice($missing,0,30) as $name): ?><li><?= inventoryEscape($name) ?></li><?php endforeach; ?><?php if(count($missing)>30): ?><li>y <?= count($missing)-30 ?> más</li><?php endif; ?></ul>
    <?php else: ?>
        <p>Ningún producto seleccionado necesita código.</p>
    <?php endif; ?>
    <?php if($page['withCode']): ?><p class="section-subtitle"><?= (int)$page['withCode'] ?> <?= $page['withCode']===1?'producto ya tiene código y no cambia':'productos ya tienen código y no cambian' ?>.</p><?php endif; ?>
    <?php if($page['skipped']): ?><p class="section-subtitle"><?= (int)$page['skipped'] ?> <?= $page['skipped']===1?'servicio se omite':'servicios se omiten' ?>: los servicios no llevan código de barras.</p><?php endif; ?>
    <form method="post" action="etiquetas.php" class="labels-generate-actions">
        <input type="hidden" name="csrf" value="<?= inventoryEscape($page['csrf']) ?>"><input type="hidden" name="action" value="generate_barcodes"><input type="hidden" name="source" value="<?= inventoryEscape($page['return']) ?>">
        <?php foreach($page['ids'] as $id): ?><input type="hidden" name="ids[]" value="<?= (int)$id ?>"><?php endforeach; ?>
        <?php if($missing): ?><button class="contact-button contact-button-primary" type="submit" data-labels-generate>Generar <?= count($missing)===1?'código':count($missing).' códigos' ?></button><?php endif; ?>
        <a class="contact-button" href="<?= inventoryEscape($page['return']) ?>">Cancelar</a>
    </form>
</section>
<?php endif; ?>
