<?php $page=$modulePageData;$record=$page['record'];$id=(int)($record['id']??0);$showCost=permissionHas('inventario.products','view_cost');$showAvailable=false; ?>
<?php if($page['flash']): ?><p class="notice notice-success" role="status"><?= inventoryEscape($page['flash']) ?></p><?php endif; ?>
<?php if($page['errors']): ?><div class="notice notice-error" role="alert"><strong>Revisa la siguiente información</strong><ul><?php foreach($page['errors'] as $error): ?><li><?= inventoryEscape($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if($page['available']&&$page['view']==='list'): ?>
<section aria-labelledby="boms-title">
    <div class="contact-toolbar"><div><p class="eyebrow">PRODUCCIÓN</p><h1 id="boms-title">Listas de materiales</h1><p class="section-subtitle"><?= (int)$page['total'] ?> <?= $page['archived']?'archivadas':'activas' ?> · Componentes necesarios para fabricar cada producto</p></div><?php if(permissionHas('produccion.boms','create')): ?><a class="contact-button contact-button-primary" href="listas.php?new=1">+ Nueva lista</a><?php endif; ?></div>
    <form class="contact-filters" method="get" action="listas.php"><label>Buscar<input type="search" name="q" maxlength="160" value="<?= inventoryEscape($page['search']) ?>" placeholder="Producto o referencia"></label>
        <label>Mostrar<select name="archived"><option value="">Activas</option><option value="1" <?= $page['archived']?'selected':'' ?>>Archivadas</option></select></label>
        <button class="contact-button" type="submit">Buscar</button><a class="contact-button" href="listas.php">Limpiar</a></form>
    <div class="contact-table-wrap" role="region" aria-label="Listado de listas de materiales" tabindex="0"><table class="contact-table"><thead><tr><th scope="col">Producto</th><th scope="col">Referencia</th><th scope="col">Rinde</th><th scope="col">Componentes</th><?php if(permissionHas('produccion.orders','create')): ?><th scope="col">Acción</th><?php endif; ?></tr></thead><tbody>
        <?php foreach($page['boms'] as $bom): ?><tr><td><a class="contact-name" href="listas.php?id=<?= (int)$bom['id'] ?>"><?= inventoryEscape($bom['product_name']) ?></a></td><td><?= inventoryEscape($bom['reference']!==''?$bom['reference']:'—') ?></td><td><?= inventoryEscape($bom['quantity'].' '.$bom['uom_name']) ?></td><td><?= (int)$bom['line_count'] ?></td><?php if(permissionHas('produccion.orders','create')): ?><td><?php if($bom['active']): ?><a class="contact-button" href="index.php?new=1&amp;bom_id=<?= (int)$bom['id'] ?>">Producir</a><?php endif; ?></td><?php endif; ?></tr><?php endforeach; ?>
        <?php if(!$page['boms']): ?><tr><td colspan="5" class="contact-empty"><?= $page['search']!==''||$page['archived']?'No hay listas que coincidan.':'Aún no hay listas de materiales. Crea una para indicar qué componentes lleva cada producto que fabricas.' ?></td></tr><?php endif; ?>
    </tbody></table></div>
    <nav class="contact-pagination" aria-label="Páginas de listas"><span>Página <?= $page['currentPage'] ?> de <?= $page['pages'] ?></span><?php foreach(['Anterior'=>$page['currentPage']-1,'Siguiente'=>$page['currentPage']+1] as $label=>$number): ?><?php if($number>=1&&$number<=$page['pages']): ?><a class="contact-button" href="listas.php?<?= inventoryEscape(http_build_query(['q'=>$page['search'],'archived'=>$page['archived']?'1':'','page'=>$number])) ?>"><?= $label ?></a><?php endif; ?><?php endforeach; ?></nav>
</section>
<?php elseif($page['available']): ?>
<?php $editable=permissionHas('produccion.boms',$id?'edit':'create');$finishedProduct=storageRecord($page['products'],(int)($record['product_id']??0)); ?>
<section aria-labelledby="bom-title">
    <div class="contact-toolbar"><div><a class="overview-link" href="listas.php">← Listas de materiales</a><h1 id="bom-title"><?= inventoryEscape($id?$record['product_name'].($record['reference']!==''?' · '.$record['reference']:''):'Nueva lista de materiales') ?></h1><?php if($id&&!$record['active']): ?><p class="section-subtitle">Archivada: no aparece en órdenes nuevas.</p><?php endif; ?></div>
    <?php if($id): ?><div class="document-actions" role="group" aria-label="Acciones de la lista">
        <?php if($record['active']&&permissionHas('produccion.orders','create')): ?><a class="contact-button contact-button-primary" href="index.php?new=1&amp;bom_id=<?= $id ?>">Producir</a><?php endif; ?>
        <?php if(permissionHas('produccion.boms','archive')): ?><form method="post" action="listas.php?id=<?= $id ?>"><input type="hidden" name="csrf" value="<?= inventoryEscape($page['csrf']) ?>"><input type="hidden" name="version" value="<?= (int)$record['version'] ?>"><button class="contact-button" name="action" value="toggle_active"><?= $record['active']?'Archivar':'Restaurar' ?></button></form><?php endif; ?>
    </div><?php endif; ?></div>
    <?php if($id&&$showCost): ?><dl class="production-summary"><div><dt>Costo estimado de la lista</dt><dd><?= inventoryEscape($record['estimated_cost']) ?></dd></div><div><dt>Costo unitario estimado</dt><dd><?= inventoryEscape($record['estimated_unit_cost']) ?></dd></div><div><dt>Órdenes que la usan</dt><dd><?= (int)$record['order_count'] ?></dd></div></dl><?php endif; ?>
    <form class="contact-sheet" method="post" action="listas.php?<?= $id?'id='.$id:'new=1' ?>" data-production-form>
        <input type="hidden" name="csrf" value="<?= inventoryEscape($page['csrf']) ?>"><input type="hidden" name="version" value="<?= (int)$record['version'] ?>">
        <fieldset <?= $editable?'':'disabled' ?> class="quotation-fields"><div class="contact-form-grid">
            <label>Producto que se fabrica *<select name="product_id" required data-production-product><option value="">Selecciona un producto</option><?php foreach($page['products'] as $product): ?><?php if($product['consumable']&&(int)$product['id']!==(int)($record['product_id']??0))continue; ?><option value="<?= (int)$product['id'] ?>" data-uom="<?= inventoryEscape($product['uom_name']) ?>" <?= (int)($record['product_id']??0)===(int)$product['id']?'selected':'' ?>><?= inventoryEscape($product['name']) ?></option><?php endforeach; ?></select></label>
            <label>Cantidad que rinde *<span class="production-quantity"><input name="quantity" required inputmode="decimal" maxlength="12" value="<?= inventoryEscape($record['quantity']) ?>"><span data-production-product-uom><?= inventoryEscape($finishedProduct['uom_name']??'') ?></span></span></label>
            <label class="contact-full">Referencia<input name="reference" maxlength="64" value="<?= inventoryEscape($record['reference']) ?>" placeholder="Receta estándar, versión 2, tamaño grande…"></label>
        </div>
        <h2 class="workspace-section-title">Componentes</h2>
        <div class="contact-table-wrap" role="region" aria-label="Componentes" tabindex="0"><table class="contact-table production-table"><thead><tr><th scope="col">Componente</th><th scope="col">Cantidad</th><th scope="col">Unidad</th><?php if($showCost): ?><th scope="col">Costo unitario</th><?php endif; ?><?php if($editable): ?><th scope="col">Acción</th><?php endif; ?></tr></thead><tbody data-production-lines>
            <?php $displayLines=$record['lines']?:($editable?[[]]:[]);foreach($displayLines as $lineKey=>$line): ?><?php require __DIR__.'/component-line.php'; ?><?php endforeach; ?>
            <?php if(!$displayLines): ?><tr data-production-empty><td colspan="5" class="contact-empty">Esta lista no tiene componentes.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php if($editable): ?><div class="document-controls"><button class="contact-button contact-button-link" type="button" data-production-add hidden>+ Agregar componente</button></div><template data-production-template><?php $lineKey='__INDEX__';$line=[];require __DIR__.'/component-line.php'; ?></template><?php endif; ?>
        <p class="section-subtitle">Indica cuánto de cada componente se necesita para fabricar la cantidad que rinde la lista, en la unidad de cada componente. Por ejemplo: 1 torta rinde con 0.50 kg de harina y 6 huevos. Las órdenes escalan estas cantidades a lo que vas a producir.</p>
        <label>Notas internas<textarea name="notes" rows="3" maxlength="5000"><?= inventoryEscape($record['notes']) ?></textarea></label>
        </fieldset>
        <div class="contact-form-actions"><?php if($editable): ?><button class="contact-button contact-button-primary" name="action" value="save_bom" type="submit">Guardar</button><?php endif; ?><a class="contact-button" href="listas.php">Volver al listado</a></div>
    </form>
</section>
<script src="../../js/production.js?v=<?= filemtime(dirname(__DIR__,2).'/js/production.js') ?>" defer></script>
<?php endif; ?>
