<?php $storableLines=array_values(array_filter($record['lines'],static fn(array $line)=>!$line['consumable'])); ?>
<form class="contact-sheet" method="post" action="index.php?id=<?= $id ?>" data-production-action data-production-finish data-planned="<?= inventoryEscape($record['quantity']) ?>" aria-labelledby="production-finish-title">
    <input type="hidden" name="csrf" value="<?= inventoryEscape($page['csrf']) ?>"><input type="hidden" name="version" value="<?= (int)$record['version'] ?>">
    <h2 class="workspace-section-title" id="production-finish-title">Registrar producción</h2>
    <p class="section-subtitle">Indica lo que realmente se fabricó y consumió. Los campos vacíos usan la cantidad planificada, ajustada a lo producido.</p>
    <div class="contact-form-grid">
        <label>Cantidad producida<span class="production-quantity"><input name="produced_quantity" inputmode="decimal" maxlength="12" placeholder="<?= inventoryEscape($record['quantity']) ?>" data-production-produced><span><?= inventoryEscape($record['uom_name']) ?></span></span></label>
        <label class="production-check" data-production-backorder><input type="checkbox" name="create_backorder" value="1" checked> Si produces menos, crear una orden con el resto</label>
    </div>
    <?php if($storableLines||$record['byproducts']): ?><div class="contact-table-wrap" role="region" aria-label="Cantidades reales" tabindex="0"><table class="contact-table production-table"><thead><tr><th scope="col">Producto</th><th scope="col">Real</th><th scope="col">Unidad</th><th scope="col">Planificado</th></tr></thead><tbody>
        <?php foreach($storableLines as $line): ?><tr><td><?= inventoryEscape($line['product_name']) ?> <small class="section-subtitle">consumo</small></td><td><input name="consumed[<?= (int)$line['id'] ?>]" aria-label="Consumo real de <?= inventoryEscape($line['product_name']) ?>" inputmode="decimal" maxlength="12" placeholder="<?= inventoryEscape($line['quantity']) ?>" data-production-scaled="<?= inventoryEscape($line['quantity']) ?>"></td><td><?= inventoryEscape($line['uom_name']) ?></td><td><?= inventoryEscape($line['quantity']) ?></td></tr><?php endforeach; ?>
        <?php foreach($record['byproducts'] as $line): ?><tr><td><?= inventoryEscape($line['product_name']) ?> <small class="section-subtitle">subproducto</small></td><td><input name="byproduct[<?= (int)$line['id'] ?>]" aria-label="Cantidad real de <?= inventoryEscape($line['product_name']) ?>" inputmode="decimal" maxlength="12" placeholder="<?= inventoryEscape($line['quantity']) ?>" data-production-scaled="<?= inventoryEscape($line['quantity']) ?>"></td><td><?= inventoryEscape($line['uom_name']) ?></td><td><?= inventoryEscape($line['quantity']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
    <p class="section-subtitle">Si consumes más de lo planificado, la diferencia queda registrada como merma y suma al costo del producto. Los lotes reservados se usan primero.</p>
    <div class="contact-form-actions"><button class="contact-button contact-button-primary" name="action" value="finish_production" type="submit">Terminar producción</button></div>
</form>
