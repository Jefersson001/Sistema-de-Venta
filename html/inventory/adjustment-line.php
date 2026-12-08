<?php
$lineTracked=($line['tracking_mode']??'none')!=='none';
$lineCounted=$line['counted_quantity']??'';
$lineTheoretical=$line['theoretical_quantity']??'';
$lineDifference=$record['status']==='done'?($line['difference']??null):(($lineCounted!==''&&$lineCounted!==null&&$lineTheoretical!=='')?bcsub((string)$lineCounted,(string)$lineTheoretical,2):null);
?>
<tr data-adjustment-line>
    <td><?php if($editable): ?><select name="lines[<?= $lineKey ?>][product_id]" aria-label="Producto" data-adjustment-product><option value="">Selecciona un producto</option><?php foreach($page['products'] as $product): ?><option value="<?= (int)$product['id'] ?>" data-tracking-mode="<?= inventoryEscape($product['tracking_mode']) ?>" data-expiration="<?= (int)$product['expiration_enabled'] ?>" <?= (int)($line['product_id']??0)===(int)$product['id']?'selected':'' ?>><?= inventoryEscape($product['name']) ?></option><?php endforeach; ?></select><?php else: ?><a class="contact-name" href="index.php?id=<?= (int)$line['product_id'] ?>"><?= inventoryEscape($line['product_name']) ?></a><?php endif; ?></td>
    <td><?php if($editable): ?><input name="lines[<?= $lineKey ?>][lot_name]" aria-label="Lote o número de serie" maxlength="100" value="<?= inventoryEscape($line['lot_name']??'') ?>" data-adjustment-lot <?= $lineTracked?'':'disabled' ?> placeholder="<?= $lineTracked?'Lote o serie':'No aplica' ?>"><?php else: ?><?= inventoryEscape(($line['lot_name']??'')!==''?$line['lot_name']:'—') ?><?php endif; ?></td>
    <td><?php if($editable): ?><input type="date" name="lines[<?= $lineKey ?>][expiration_date]" aria-label="Vencimiento de un lote nuevo" value="<?= inventoryEscape($line['expiration_date']??'') ?>" data-adjustment-expiration <?= $lineTracked?'':'disabled' ?>><?php else: ?><?= inventoryEscape($line['expiration_date']??'—') ?><?php endif; ?></td>
    <td data-adjustment-theoretical><?= inventoryEscape($lineTheoretical) ?></td>
    <td><?php if($editable): ?><input name="lines[<?= $lineKey ?>][counted_quantity]" aria-label="Cantidad contada" inputmode="decimal" maxlength="12" value="<?= inventoryEscape($lineCounted) ?>" placeholder="Sin contar" data-adjustment-counted><?php else: ?><?= inventoryEscape($lineCounted!==''&&$lineCounted!==null?$lineCounted:'Sin contar') ?><?php endif; ?></td>
    <td data-adjustment-difference class="<?= $lineDifference!==null&&bccomp((string)$lineDifference,'0',2)<0?'adjustment-loss':($lineDifference!==null&&bccomp((string)$lineDifference,'0',2)>0?'adjustment-gain':'') ?>"><?= $lineDifference===null?'—':inventoryEscape((bccomp((string)$lineDifference,'0',2)>0?'+':'').$lineDifference) ?></td>
    <?php if($editable): ?><td class="contact-row-action"><button class="contact-button contact-icon-button" type="button" data-adjustment-remove aria-label="Quitar línea" title="Quitar línea"><?php require dirname(__DIR__).'/partials/remove-icon.php'; ?></button></td><?php endif; ?>
</tr>
