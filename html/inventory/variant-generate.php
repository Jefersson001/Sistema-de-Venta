<?php $selected=array_flip($page['selectedValues']); ?>
<section aria-labelledby="generate-title">
    <div class="contact-toolbar"><div><a class="overview-link" href="variantes.php<?= $page['parentId']?'?parent_id='.(int)$page['parentId']:'' ?>">← Variantes del producto</a><p class="eyebrow">INVENTARIO · VARIANTES</p><h1 id="generate-title">Generar variantes</h1><p class="section-subtitle">Marca los valores de cada atributo. Se crea una variante por cada combinación que el producto aún no tiene; copia precios, impuestos y seguimiento del producto principal.</p></div></div>
    <?php if(!$page['attributes']): ?><p class="notice">Primero crea atributos y sus valores. <a class="inline-link" href="variantes.php?attributes=1&amp;new_attribute=1">Crear atributo</a></p><?php else: ?>
    <form class="contact-sheet" method="post" action="variantes.php?generate=1<?= $page['parentId']?'&amp;parent_id='.(int)$page['parentId']:'' ?>" data-variant-generate>
        <input type="hidden" name="csrf" value="<?= inventoryEscape($page['csrf']) ?>"><input type="hidden" name="action" value="generate_variants">
        <div class="contact-form-grid"><label class="contact-full">Producto principal *<select name="parent_id" required data-variant-parent><option value="">Selecciona un producto</option><?php foreach($page['generateParents'] as $parent): ?><option value="<?= (int)$parent['id'] ?>" <?= $page['parentId']===(int)$parent['id']?'selected':'' ?>><?= inventoryEscape($parent['name']).((int)$parent['variants']?' · '.(int)$parent['variants'].' variantes':'') ?></option><?php endforeach; ?></select><small>Un producto con existencias u operaciones abiertas no puede recibir su primera variante.</small></label></div>
        <?php foreach($page['attributes'] as $attribute): ?><fieldset class="variant-attribute-values"><legend><?= inventoryEscape($attribute['name']) ?></legend><?php foreach($attribute['values'] as $value): ?><label class="variant-value"><input type="checkbox" name="values[]" value="<?= (int)$value['id'] ?>" data-attribute="<?= (int)$attribute['id'] ?>" <?= isset($selected[(int)$value['id']])?'checked':'' ?>> <?= inventoryEscape($value['name']) ?></label><?php endforeach; ?></fieldset><?php endforeach; ?>
        <p class="section-subtitle" data-variant-count aria-live="polite"></p>
        <div class="contact-form-actions"><button class="contact-button contact-button-primary" type="submit">Generar variantes</button><a class="contact-button" href="variantes.php?attributes=1">Administrar atributos</a></div>
    </form>
    <script>
    (()=>{const form=document.querySelector('[data-variant-generate]');if(!form)return;const out=form.querySelector('[data-variant-count]');
        const update=()=>{const groups={};for(const box of form.querySelectorAll('input[name="values[]"]:checked'))groups[box.dataset.attribute]=(groups[box.dataset.attribute]||0)+1;
            const counts=Object.values(groups);const total=counts.length?counts.reduce((a,b)=>a*b,1):0;
            out.textContent=total?'Combinaciones seleccionadas: '+total+(total><?= INVENTORY_VARIANT_GENERATION_LIMIT ?>?' (máximo <?= INVENTORY_VARIANT_GENERATION_LIMIT ?> por vez)':'')+'. Las que ya existen se omiten.':'Marca al menos un valor.';};
        form.addEventListener('change',update);update();
        form.querySelector('[data-variant-parent]').addEventListener('change',event=>{const url=new URL(form.action,location.href);url.searchParams.set('parent_id',event.target.value);form.action=url.pathname+url.search;});
    })();
    </script>
    <?php endif; ?>
</section>
