<?php
$lineAvailable=$line['available']??null;
$lineShort=$lineAvailable!==null&&($line['quantity']??'')!==''&&is_numeric((string)$line['quantity'])&&bccomp((string)$lineAvailable,(string)$line['quantity'],2)<0;
?>
<tr data-production-line>
    <td><?php if($editable): ?><select name="lines[<?= $lineKey ?>][product_id]" aria-label="Componente" data-production-component><option value="">Selecciona un componente</option><?php foreach($page['products'] as $product): ?><option value="<?= (int)$product['id'] ?>" data-uom="<?= inventoryEscape($product['uom_name']) ?>" <?= (int)($line['product_id']??0)===(int)$product['id']?'selected':'' ?>><?= inventoryEscape($product['name']) ?><?= $product['consumable']?' (consumible)':'' ?></option><?php endforeach; ?></select><?php else: ?><a class="contact-name" href="../inventario/index.php?id=<?= (int)$line['product_id'] ?>"><?= inventoryEscape($line['product_name']) ?></a><?php if(!empty($line['consumable'])): ?> <small class="section-subtitle">consumible</small><?php endif; ?><?php endif; ?></td>
    <td><?php if($editable): ?><input name="lines[<?= $lineKey ?>][quantity]" aria-label="Cantidad" inputmode="decimal" maxlength="12" value="<?= inventoryEscape($line['quantity']??'') ?>" placeholder="0.00"><?php else: ?><?= inventoryEscape(($record['status']??'')==='done'?($line['consumed_quantity']??$line['quantity']):$line['quantity']) ?><?php endif; ?></td>
    <td data-production-uom><?= inventoryEscape($line['uom_name']??'') ?></td>
    <?php if($showAvailable): ?><td class="<?= $lineShort?'production-short':'' ?>"><?= $lineAvailable===null?(!empty($line['consumable'])?'No aplica':'—'):inventoryEscape($lineAvailable).($lineShort?' · falta '.inventoryEscape(bcsub((string)$line['quantity'],(string)$lineAvailable,2)):'') ?></td><?php endif; ?>
    <?php if($showCost): ?><td><?= inventoryEscape(($record['status']??'')==='done'?($line['unit_cost']??'—'):($line['cost_price']??'')) ?></td><?php endif; ?>
    <?php if($editable): ?><td class="contact-row-action"><button class="contact-button contact-icon-button" type="button" data-production-remove aria-label="Quitar componente" title="Quitar componente"><?php require dirname(__DIR__).'/partials/remove-icon.php'; ?></button></td><?php endif; ?>
</tr>
