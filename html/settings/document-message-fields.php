<section class="workspace-form-section"><h2>Mensajes predeterminados</h2>
<div class="document-template-grid">
<?php foreach(documentMessageKinds() as $messageKind=>$messageLabel): $messageField='message_template_'.$messageKind; ?>
    <label><?= $e($messageLabel) ?><textarea name="<?= $messageField ?>" rows="10" maxlength="10000" required><?= $e($settings[$messageField]) ?></textarea><?php if($messageKind==='invoice'): ?><small>Puedes usar {total_abonado} y {saldo_pendiente}. Incluyen la moneda y consideran únicamente abonos confirmados. En facturas VES referenciadas en USD se muestran en USD.</small><?php endif; ?></label>
<?php endforeach; ?>
</div></section>
