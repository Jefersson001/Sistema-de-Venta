<?php
// Retenciones de IVA e ISLR de la factura. Requiere $page y $record del formulario de factura.
if (empty($page['withholdingReady']) || $record['document_type'] !== 'invoice' || $record['status'] !== 'posted') return;
$withholdings = $page['withholdings'];
$settings = $page['withholdingSettings'];
$supplierSide = $page['type'] === 'supplier';
$activeKinds = [];
foreach ($withholdings as $w) if ($w['status'] === 'posted') $activeKinds[$w['kind']] = true;
$kindOptions = [];
foreach (withholdingKinds() as $kind => $label) {
    if (isset($activeKinds[$kind])) continue;
    if ($supplierSide && empty($settings[$kind . '_agent'])) continue;
    if ($kind === 'vat' && bccomp($record['tax_amount'], '0', 2) <= 0) continue;
    $kindOptions[$kind] = $label;
}
$canAdd = $page['canWithhold'] && $kindOptions && bccomp($page['debt']['balance'], '0', 2) > 0;
if (!$withholdings && !$canAdd && !$supplierSide) return;
$formAction = 'index.php?type=' . $page['type'] . '&amp;id=' . (int)$record['id'];
?>
<section class="invoice-withholdings" aria-labelledby="invoice-withholdings-title">
    <h2 id="invoice-withholdings-title" class="workspace-section-title">Retenciones</h2>
    <p class="section-subtitle"><?= $supplierSide
        ? 'Comprobantes que la empresa emite como agente de retención. El importe retenido se descuenta del saldo a pagar al proveedor.'
        : 'Comprobantes que entregó el cliente por el IVA o el ISLR que retuvo. El importe retenido se descuenta del saldo por cobrar.' ?></p>
    <?php if ($withholdings): ?>
    <div class="contact-table-wrap"><table class="contact-table"><thead><tr><th scope="col">Tipo</th><th scope="col">Comprobante</th><th scope="col">Fecha</th><th scope="col">Detalle</th><th scope="col">Retenido</th><th scope="col">Estado</th><th scope="col">Acciones</th></tr></thead><tbody>
    <?php foreach ($withholdings as $w): ?>
        <tr>
            <td><?= accountingEscape(withholdingKinds()[$w['kind']]) ?></td>
            <td><?= accountingEscape($w['number']) ?></td>
            <td><?= accountingEscape(date('d/m/Y', strtotime($w['withholding_date']))) ?></td>
            <td><?= $w['kind'] === 'vat' ? accountingEscape(rtrim(rtrim($w['rate'], '0'), '.') . ' % de ' . moneyDisplay($w['tax_amount'], $w['currency_code'])) : accountingEscape(($w['concept_name'] ?? '') . ' · ' . rtrim(rtrim($w['rate'], '0'), '.') . ' %') ?></td>
            <td><?= accountingEscape(moneyDisplay($w['amount'], $w['currency_code'])) ?></td>
            <td><?= $w['status'] === 'posted' ? 'Vigente' : 'Anulada' . ($w['cancel_reason'] ? '<small>' . accountingEscape($w['cancel_reason']) . '</small>' : '') ?></td>
            <td class="invoice-withholding-actions">
                <a class="contact-button" href="<?= $formAction ?>&amp;withholding=<?= (int)$w['id'] ?>" target="_blank" rel="noopener">Comprobante</a>
                <?php if ($w['status'] === 'posted' && $page['canWithhold']): ?>
                <details class="invoice-withholding-cancel"><summary class="contact-button">Anular</summary>
                    <form method="post" action="<?= $formAction ?>">
                        <input type="hidden" name="csrf" value="<?= accountingEscape($page['csrf']) ?>"><input type="hidden" name="version" value="<?= (int)$record['version'] ?>">
                        <input type="hidden" name="withholding_id" value="<?= (int)$w['id'] ?>">
                        <label>Motivo *<input name="reason" maxlength="255" required></label>
                        <button class="contact-button" type="submit" name="action" value="cancel_withholding">Anular retención</button>
                    </form>
                </details>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php if ($canAdd): ?>
    <details class="invoice-withholding-new" <?= !empty($page['errors']) && ($_POST['action'] ?? '') === 'register_withholding' ? 'open' : '' ?>><summary class="contact-button">Registrar retención</summary>
        <form method="post" action="<?= $formAction ?>" class="contact-form-grid" data-withholding-form>
            <input type="hidden" name="csrf" value="<?= accountingEscape($page['csrf']) ?>"><input type="hidden" name="version" value="<?= (int)$record['version'] ?>">
            <label>Tipo *<select name="kind" required data-withholding-kind><?php foreach ($kindOptions as $kind => $label): ?><option value="<?= $kind ?>" <?= ($_POST['kind'] ?? '') === $kind ? 'selected' : '' ?>><?= accountingEscape($label) ?></option><?php endforeach; ?></select></label>
            <label>Fecha *<input type="date" name="withholding_date" required min="<?= accountingEscape($record['invoice_date']) ?>" value="<?= accountingEscape(is_string($_POST['withholding_date'] ?? null) ? $_POST['withholding_date'] : commerceToday()) ?>"></label>
            <?php if (!$supplierSide): ?><label>N.º de comprobante del cliente *<input name="number" maxlength="40" required value="<?= accountingEscape(is_string($_POST['number'] ?? null) ? $_POST['number'] : '') ?>"></label><?php endif; ?>
            <?php if (isset($kindOptions['vat'])): ?>
            <label data-withholding-for="vat">Porcentaje de IVA retenido *<select name="rate"><?php foreach (WITHHOLDING_VAT_RATES as $rate => $label): ?><option value="<?= $rate ?>" <?= ($_POST['rate'] ?? $settings['vat_rate']) === $rate ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select><small>IVA de la factura: <?= accountingEscape(moneyDisplay($record['tax_amount'], $record['currency_code'])) ?></small></label>
            <?php endif; ?>
            <?php if (isset($kindOptions['islr'])): ?>
            <label data-withholding-for="islr">Concepto de ISLR *<select name="concept_id"><option value="">Selecciona…</option><?php foreach ($page['islrConcepts'] ?? [] as $concept): ?><option value="<?= (int)$concept['id'] ?>" <?= (string)($_POST['concept_id'] ?? '') === (string)$concept['id'] ? 'selected' : '' ?>><?= accountingEscape(trim(($concept['code'] ? $concept['code'] . ' · ' : '') . $concept['name'] . ' · ' . rtrim(rtrim($concept['rate'], '0'), '.') . ' %')) ?></option><?php endforeach; ?></select></label>
            <label data-withholding-for="islr">Base de la retención<input name="base_amount" inputmode="decimal" placeholder="<?= accountingEscape($record['base_amount']) ?>" value="<?= accountingEscape(is_string($_POST['base_amount'] ?? null) ? $_POST['base_amount'] : '') ?>"><small>Vacío usa la base imponible de la factura: <?= accountingEscape(moneyDisplay($record['base_amount'], $record['currency_code'])) ?></small></label>
            <?php endif; ?>
            <div class="contact-form-actions"><button class="contact-button contact-button-primary" type="submit" name="action" value="register_withholding">Registrar retención</button></div>
        </form>
    </details>
    <?php elseif ($supplierSide && $page['canWithhold'] && empty($settings['vat_agent']) && empty($settings['islr_agent'])): ?>
    <p class="section-subtitle">Para emitir comprobantes, activa la empresa como agente de retención en Contabilidad → Configuración → Retenciones e IGTF.</p>
    <?php endif; ?>
</section>
<script>
document.querySelectorAll('[data-withholding-form]').forEach(form => {
    const kind = form.querySelector('[data-withholding-kind]');
    const sync = () => form.querySelectorAll('[data-withholding-for]').forEach(field => {
        const on = field.dataset.withholdingFor === kind.value;
        field.hidden = !on;
        field.querySelectorAll('select,input').forEach(input => { input.disabled = !on; if (input.name === 'concept_id') input.required = on; });
    });
    kind.addEventListener('change', sync); sync();
});
</script>
