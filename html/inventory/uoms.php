<?php $page=$modulePageData;$record=$page['record'];$draft=$page['draft'];$canSave=permissionHas('inventario.configuration','configure');$editing=$record||isset($_GET['new'])||$draft;$value=static fn(string $field,$default='')=>$draft[$field]??$record[$field]??$default; ?>
<?php if($page['flash']): ?><p class="notice notice-success" role="status"><?= inventoryEscape($page['flash']) ?></p><?php endif; ?>
<?php if($page['errors']): ?><div class="notice notice-error" role="alert"><strong>Revisa la siguiente información</strong><ul><?php foreach($page['errors'] as $error): ?><li><?= inventoryEscape($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if($page['available']): ?>
<section aria-labelledby="uoms-title">
    <div class="contact-toolbar"><div><a class="overview-link" href="configuracion.php">← Configuración</a><p class="eyebrow">INVENTARIO · CONFIGURACIÓN</p><h1 id="uoms-title">Unidades de medida</h1><p class="section-subtitle">Cada unidad pertenece a una categoría y tiene un factor respecto de la unidad de referencia (factor 1). Por ejemplo, en Peso: Kilogramo 1 y Gramo 0.001. Solo se convierte entre unidades de la misma categoría.</p></div><?php if($canSave&&!$editing): ?><a class="contact-button contact-button-primary" href="unidades.php?new=1">+ Nueva unidad</a><?php endif; ?></div>
    <?php if($editing): ?>
    <form class="contact-sheet" method="post" action="unidades.php<?= $record?'?id='.(int)$record['id']:'?new=1' ?>">
        <input type="hidden" name="csrf" value="<?= inventoryEscape($page['csrf']) ?>"><input type="hidden" name="action" value="save_uom"><input type="hidden" name="version" value="<?= (int)($record['version']??0) ?>">
        <fieldset <?= $canSave?'':'disabled' ?>><div class="contact-form-grid">
            <label>Unidad *<input name="name" required maxlength="60" value="<?= inventoryEscape($value('name')) ?>" placeholder="Caja, Paquete, Tonelada…"></label>
            <label>Categoría *<input name="category" required maxlength="40" list="uom-categories" value="<?= inventoryEscape($value('category')) ?>" placeholder="Unidades, Peso, Volumen…"><datalist id="uom-categories"><?php foreach(array_unique(array_column($page['uoms'],'category')) as $category): ?><option value="<?= inventoryEscape($category) ?>"><?php endforeach; ?></datalist></label>
            <label>Factor *<input name="factor" required inputmode="decimal" maxlength="16" value="<?= inventoryEscape($value('factor','1')) ?>"><small>Cuántas unidades de referencia contiene. Una caja de 24 unidades tiene factor 24 en la categoría Unidades.</small></label>
            <label class="contact-check"><input type="checkbox" name="active" value="1" <?= (int)$value('active',1)?'checked':'' ?>> Activa</label>
        </div></fieldset>
        <div class="contact-form-actions"><?php if($canSave): ?><button class="contact-button contact-button-primary" type="submit">Guardar unidad</button><?php endif; ?><a class="contact-button" href="unidades.php">Volver a unidades</a></div>
    </form>
    <?php endif; ?>
    <div class="contact-table-wrap" role="region" aria-label="Listado de unidades de medida" tabindex="0"><table class="contact-table"><thead><tr><th scope="col">Unidad</th><th scope="col">Categoría</th><th scope="col">Factor</th><th scope="col">Estado</th><th scope="col">Acción</th></tr></thead><tbody>
        <?php foreach($page['uoms'] as $row): ?><tr><td><a class="contact-name" href="unidades.php?id=<?= (int)$row['id'] ?>"><?= inventoryEscape($row['name']) ?></a></td><td><?= inventoryEscape($row['category']) ?></td><td><?= inventoryEscape(rtrim(rtrim((string)$row['factor'],'0'),'.')) ?><?= bccomp((string)$row['factor'],'1',6)===0?' · referencia':'' ?></td><td><?= $row['active']?'Activa':'Archivada' ?></td><td><a class="inline-link" href="unidades.php?id=<?= (int)$row['id'] ?>"><?= $canSave?'Editar':'Ver' ?><span class="visually-hidden"> <?= inventoryEscape($row['name']) ?></span></a></td></tr><?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>
