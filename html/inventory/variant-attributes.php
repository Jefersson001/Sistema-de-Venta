<?php $attribute=$page['attributeRecord'];$draft=$page['attributeDraft']??null;$canSave=permissionHas('inventario.products',$attribute?'edit':'create');$editing=$attribute||isset($_GET['new_attribute'])||$draft; ?>
<section aria-labelledby="attributes-title">
    <div class="contact-toolbar"><div><a class="overview-link" href="variantes.php">← Variantes del producto</a><p class="eyebrow">INVENTARIO · VARIANTES</p><h1 id="attributes-title">Atributos de variantes</h1><p class="section-subtitle">Define características como Talla o Color y sus valores. Luego usa «Generar variantes» para crear todas las combinaciones de un producto.</p></div><?php if($canSave&&!$editing): ?><a class="contact-button contact-button-primary" href="variantes.php?attributes=1&amp;new_attribute=1">+ Nuevo atributo</a><?php endif; ?></div>
    <?php if($editing): ?>
    <form class="contact-sheet" method="post" action="variantes.php?attributes=1<?= $attribute?'&amp;attribute='.(int)$attribute['id']:'&amp;new_attribute=1' ?>">
        <input type="hidden" name="csrf" value="<?= inventoryEscape($page['csrf']) ?>"><input type="hidden" name="action" value="save_attribute"><input type="hidden" name="version" value="<?= (int)($attribute['version']??0) ?>">
        <fieldset <?= $canSave?'':'disabled' ?>><div class="contact-form-grid">
            <label>Atributo *<input name="name" required maxlength="80" value="<?= inventoryEscape($draft['name']??$attribute['name']??'') ?>" placeholder="Talla, Color, Material…"></label>
            <label class="contact-full">Valores *<textarea name="values" rows="6" required placeholder="Uno por línea: S, M, L…"><?= inventoryEscape($draft['values']??implode("\n",array_column($attribute['values']??[],'name'))) ?></textarea><small>Uno por línea, en el orden en que deben aparecer. Los valores que ya usa una variante no se pueden quitar.</small></label>
        </div></fieldset>
        <div class="contact-form-actions"><?php if($canSave): ?><button class="contact-button contact-button-primary" type="submit">Guardar atributo</button><?php endif; ?><a class="contact-button" href="variantes.php?attributes=1">Volver a atributos</a></div>
    </form>
    <?php endif; ?>
    <div class="contact-table-wrap" role="region" aria-label="Listado de atributos" tabindex="0"><table class="contact-table"><thead><tr><th scope="col">Atributo</th><th scope="col">Valores</th><th scope="col">Acción</th></tr></thead><tbody>
        <?php foreach($page['attributes'] as $row): ?><tr><td><a class="contact-name" href="variantes.php?attributes=1&amp;attribute=<?= (int)$row['id'] ?>"><?= inventoryEscape($row['name']) ?></a></td><td><?= inventoryEscape(implode(', ',array_column($row['values'],'name'))) ?></td><td><a class="inline-link" href="variantes.php?attributes=1&amp;attribute=<?= (int)$row['id'] ?>"><?= permissionHas('inventario.products','edit')?'Editar':'Ver' ?><span class="visually-hidden"> <?= inventoryEscape($row['name']) ?></span></a></td></tr><?php endforeach; ?>
        <?php if(!$page['attributes']): ?><tr><td colspan="3" class="contact-empty">Todavía no hay atributos. Crea, por ejemplo, «Talla» con S, M y L, o «Color» con Rojo y Azul.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>
