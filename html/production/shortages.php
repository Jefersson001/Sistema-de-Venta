<?php $page=$modulePageData; ?>
<?php if($page['flash']): ?><p class="notice notice-success" role="status"><?= inventoryEscape($page['flash']) ?></p><?php endif; ?>
<?php if($page['errors']): ?><div class="notice notice-error" role="alert"><strong>Revisa la siguiente información</strong><ul><?php foreach($page['errors'] as $error): ?><li><?= inventoryEscape($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if($page['available']): ?><?php $canResolve=!$page['resolved']&&permissionHas('produccion.orders','edit')&&$page['shortages']; ?>
<section aria-labelledby="shortages-title">
    <div class="contact-toolbar"><div><p class="eyebrow">PRODUCCIÓN</p><h1 id="shortages-title">Faltantes de kits</h1><p class="section-subtitle"><?= (int)$page['total'] ?> <?= $page['resolved']?($page['total']===1?'revisado':'revisados'):($page['total']===1?'pendiente':'pendientes') ?> · Ingredientes que no había al vender un kit</p></div></div>
    <p class="section-subtitle">Al entregar un kit se descuenta lo disponible de cada ingrediente y la venta nunca se bloquea. Lo que faltó aparece aquí: suele indicar una compra o un traslado sin registrar. Corrige las existencias con un ajuste o una recepción y márcalo como revisado.</p>
    <form class="contact-filters" method="get" action="faltantes.php"><label>Mostrar<select name="resolved"><option value="">Pendientes</option><option value="1" <?= $page['resolved']?'selected':'' ?>>Revisados</option></select></label><button class="contact-button" type="submit">Ver</button></form>
    <form method="post" action="faltantes.php"><input type="hidden" name="csrf" value="<?= inventoryEscape($page['csrf']) ?>">
    <div class="contact-table-wrap" role="region" aria-label="Faltantes de kits" tabindex="0"><table class="contact-table"><thead><tr><?php if($canResolve): ?><th scope="col"><span class="visually-hidden">Seleccionar</span></th><?php endif; ?><th scope="col">Fecha</th><th scope="col">Entrega</th><th scope="col">Kit</th><th scope="col">Ingrediente</th><th scope="col">Faltó</th><th scope="col">Ubicación</th><?php if($page['resolved']): ?><th scope="col">Revisado</th><?php endif; ?></tr></thead><tbody>
        <?php foreach($page['shortages'] as $row): ?><tr>
            <?php if($canResolve): ?><td><input type="checkbox" name="ids[]" value="<?= (int)$row['id'] ?>" aria-label="Seleccionar faltante de <?= inventoryEscape($row['product_name']) ?>"></td><?php endif; ?>
            <td><?= inventoryEscape(substr((string)$row['created_at'],0,16)) ?></td>
            <td><?php if(permissionHas(permissionOperationResource((string)$row['operation_type']))): ?><a class="contact-name" href="../inventario/operaciones.php?type=<?= inventoryEscape($row['operation_type']) ?>&amp;id=<?= (int)$row['operation_id'] ?>"><?= inventoryEscape($row['operation_name']) ?></a><?php else: ?><?= inventoryEscape($row['operation_name']) ?><?php endif; ?></td>
            <td><?= inventoryEscape($row['kit_name']) ?></td><td><?= inventoryEscape($row['product_name']) ?></td>
            <td class="production-short"><?= inventoryEscape($row['quantity'].' '.$row['uom_name']) ?></td><td><?= inventoryEscape($row['location_name']) ?></td>
            <?php if($page['resolved']): ?><td><?= inventoryEscape(substr((string)$row['resolved_at'],0,16).($row['resolved_name']?' · '.$row['resolved_name']:'')) ?></td><?php endif; ?>
        </tr><?php endforeach; ?>
        <?php if(!$page['shortages']): ?><tr><td colspan="7" class="contact-empty"><?= $page['resolved']?'Aún no hay faltantes revisados.':'No hay faltantes pendientes. Todas las ventas de kits descontaron sus ingredientes.' ?></td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if($canResolve): ?><div class="contact-form-actions"><button class="contact-button contact-button-primary" name="action" value="resolve_shortage" type="submit">Marcar como revisados</button><?php if(permissionHas('inventario.adjustments')): ?><a class="contact-button" href="../inventario/ajustes.php">Ir a ajustes de inventario</a><?php endif; ?></div><?php endif; ?>
    </form>
    <nav class="contact-pagination" aria-label="Páginas de faltantes"><span>Página <?= $page['currentPage'] ?> de <?= $page['pages'] ?></span><?php foreach(['Anterior'=>$page['currentPage']-1,'Siguiente'=>$page['currentPage']+1] as $label=>$number): ?><?php if($number>=1&&$number<=$page['pages']): ?><a class="contact-button" href="faltantes.php?<?= inventoryEscape(http_build_query(['resolved'=>$page['resolved']?'1':'','page'=>$number])) ?>"><?= $label ?></a><?php endif; ?><?php endforeach; ?></nav>
</section>
<?php endif; ?>
