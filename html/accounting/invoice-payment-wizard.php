<?php
$failedWizardAction = $page['errors'] && is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$wizardValue = static function (string $field, string $fallback, string $action = 'register_payment') use ($failedWizardAction): string {
    return $failedWizardAction === $action && is_string($_POST[$field] ?? null) ? $_POST[$field] : $fallback;
};
$wizardCurrency = $wizardValue('currency_code', $record['currency_code']);
$wizardDebt=$page['debt'];$wizardIndexed=$wizardDebt['indexed'];$wizardBalance=$wizardIndexed?$wizardDebt['balance']:$available;
$wizardOpening=$available;
if($wizardIndexed){try{$wizardOpening=accountingConvert($wizardBalance,'USD',$wizardCurrency,$page['settings']);}catch(InvalidArgumentException){$wizardOpening='';}}
$wizardFx=['currency_code'=>$wizardDebt['currency'],'primary_code'=>$record['currency_primary_code'],'alternate_code'=>$record['currency_alternate_code'],'exchange_rate'=>$record['exchange_rate'],'balance'=>$wizardBalance];
if($wizardIndexed)$wizardFx+=['indexed_native_total'=>$record['total_amount'],'indexed_usd_total'=>$record['usd_reference_amount'],'native_balance'=>$available,'native_paid'=>bcadd($details['settled'],$details['pending'],2),'usd_paid'=>bcadd($wizardDebt['settled'],$wizardDebt['pending'],2)];
?>
<?php if ($canRegisterPayment): ?>
<dialog id="invoice-payment-wizard" class="contact-sheet invoice-wizard" aria-labelledby="invoice-payment-wizard-title" data-invoice-wizard <?= $failedWizardAction === 'register_payment' ? 'data-reopen' : '' ?>>
    <header class="invoice-wizard-header"><h2 id="invoice-payment-wizard-title"><?= $credit ? 'Registrar reembolso' : 'Registrar pago' ?></h2><button class="contact-button" type="button" data-invoice-wizard-close aria-label="Cerrar asistente">×</button></header>
    <form method="post" action="index.php?type=<?= $page['type'] ?>&amp;id=<?= (int)$record['id'] ?>" enctype="multipart/form-data" data-payment-rate-endpoint="index.php?type=<?= $page['type'] ?>&amp;id=<?= (int)$record['id'] ?>" data-payment-pair="<?= accountingEscape(json_encode(['primary_code'=>$page['settings']['primary_code'],'alternate_code'=>$page['settings']['alternate_code']])) ?>" data-payment-fx-invoice="<?= accountingEscape(json_encode($wizardFx)) ?>" data-cash-change-form data-cash-manual="<?= $failedWizardAction==='register_payment'?'1':'0' ?>" data-cash-direction="<?= (($page['type']==='customer')===!$credit)?'inbound':'outbound' ?>" data-cash-balance="<?= accountingEscape($wizardBalance) ?>" data-cash-balance-currency="<?= accountingEscape($wizardDebt['currency']) ?>">
        <input type="hidden" name="csrf" value="<?= accountingEscape($page['csrf']) ?>"><input type="hidden" name="version" value="<?= (int)$record['version'] ?>"><input type="hidden" name="action" value="register_payment">
        <div class="invoice-wizard-body">
            <p class="section-subtitle"><?= accountingEscape($record['contact_name']) ?> · <?= accountingEscape($record['name']) ?></p>
            <?php if ($failedWizardAction === 'register_payment'): ?><div class="notice" role="alert"><?php foreach ($page['errors'] as $error): ?><p><?= accountingEscape($error) ?></p><?php endforeach; ?></div><?php endif; ?>
            <div class="contact-form-grid">
                <label><span data-cash-net-label>Importe del pago *</span><input name="amount" inputmode="decimal" required autofocus value="<?= accountingEscape($wizardValue('amount', $wizardOpening)) ?>" maxlength="19"></label>
                <label>Fecha de registro<input type="date" readonly value="<?= commerceToday() ?>"><small>Se registra automáticamente al crear el pago.</small></label>
                <label>Fecha de pago *<input type="date" name="payment_date" required value="<?= accountingEscape($wizardValue('payment_date', commerceToday())) ?>"><small>Determina la tasa y la fecha del movimiento.</small></label>
                <label>Moneda<select name="currency_code"><?php foreach (array_unique(array_merge(accountingCurrencyCodes($page['settings']), [$record['currency_code']])) as $code): ?><option value="<?= accountingEscape($code) ?>" <?= $wizardCurrency === $code ? 'selected' : '' ?>><?= accountingEscape($code) ?></option><?php endforeach; ?></select></label>
                <?php if(!empty($page['igtf'])): ?><div class="product-options igtf-option"><label><input type="checkbox" name="apply_igtf" value="1" <?= $wizardValue('apply_igtf','')?'checked':'' ?>> Incluir IGTF (<?= accountingEscape(rtrim(rtrim((string)$page['igtf'],'0'),'.')) ?> %)</label><small>Solo en divisas: se suma al importe y entra o sale de la misma caja o banco.</small></div><?php endif; ?>
                <label><?= (($page['type']==='customer') === !$credit) ? 'Cuenta de ingreso' : 'Cuenta de egreso' ?> *<select name="account_id" required><option value="" <?= !salesId($wizardValue('account_id', '')) ? 'selected' : '' ?>>Selecciona una cuenta</option><?php foreach ($page['paymentAccounts'] as $account): ?><option data-account-type="<?= $account['account_type'] ?>" value="<?= (int)$account['id'] ?>" <?= $wizardValue('account_id', '') === (string)$account['id'] ? 'selected' : '' ?>><?= accountingEscape($account['name']) ?><?= $account['currency_code'] ? ' · '.accountingEscape($account['currency_code']) : '' ?></option><?php endforeach; ?></select></label>
                <label>Medio de pago *<select name="method_id" required><option value="">Selecciona un medio de pago</option><?php foreach ($page['paymentMethods'] as $method): ?><option data-allow-change="<?= (int)($method['allow_change']??0) ?>" value="<?= (int)$method['id'] ?>" <?= $wizardValue('method_id', '') === (string)$method['id'] ? 'selected' : '' ?>><?= accountingEscape($method['name']) ?></option><?php endforeach; ?></select></label>
                <label>Concepto *<select name="concept_id" required><?php $paymentDirection=(($page['type']==='customer')===!$credit)?'inbound':'outbound';foreach($page['paymentConcepts'] as $concept): ?><?php if(!$concept['active']||!in_array($concept['direction'],[$paymentDirection,'both'],true))continue; ?><option value="<?= (int)$concept['id'] ?>" <?= $wizardValue('concept_id',(string)$page['defaultPaymentConcept'])===(string)$concept['id']?'selected':'' ?>><?= accountingEscape($concept['name']) ?></option><?php endforeach; ?></select></label><label>Referencia<input name="reference" maxlength="160" value="<?= accountingEscape($wizardValue('reference', '')) ?>"></label>
                <label class="contact-full">Tasa de cambio<input name="exchange_rate" inputmode="decimal" value="<?= accountingEscape($wizardValue('exchange_rate', $page['settings']['exchange_rate'] ?? '')) ?>"><small>1 <?= accountingEscape($page['settings']['primary_code']) ?> = tasa en <?= accountingEscape($page['settings']['alternate_code']) ?>. El importe corresponde a la moneda del pago.</small></label>
            </div>
            <p class="section-subtitle" data-payment-rate-status aria-live="polite"></p><p class="notice" data-payment-fx-preview aria-live="polite" hidden></p>
            <?php require __DIR__.'/proof-input.php'; ?>
<?php $changeRecord=['amount'=>$wizardValue('amount',$wizardOpening),'received_amount'=>$wizardValue('received_amount',$wizardValue('amount',$wizardOpening)),'change_amount'=>$wizardValue('change_amount','0.00')];require __DIR__.'/cash-change-fields.php'; ?>
            <p class="section-subtitle">El pago queda en proceso hasta que lo confirmes. El efectivo y el vuelto se registran al confirmar.</p>
            <?php if (!$credit): ?><p class="section-subtitle">Si el pago supera el saldo de esta factura, la diferencia queda disponible para otras facturas del mismo contacto.</p><?php endif; ?>
        </div>
        <footer class="invoice-wizard-footer"><button class="contact-button contact-button-primary" type="submit"><?= $credit ? 'Registrar reembolso' : 'Registrar pago' ?></button><button class="contact-button" type="button" data-invoice-wizard-close>Cancelar</button></footer>
    </form>
</dialog>
<?php endif; ?>
<?php if ($canCreateCredit): ?>
<dialog id="invoice-credit-wizard" class="contact-sheet invoice-wizard" aria-labelledby="invoice-credit-wizard-title" data-invoice-wizard <?= $failedWizardAction === 'create_credit' ? 'data-reopen' : '' ?>>
    <header class="invoice-wizard-header"><h2 id="invoice-credit-wizard-title">Nota de crédito</h2><button class="contact-button" type="button" data-invoice-wizard-close aria-label="Cerrar asistente">×</button></header>
    <form method="post" action="index.php?type=<?= $page['type'] ?>&amp;id=<?= (int)$record['id'] ?>"><input type="hidden" name="csrf" value="<?= accountingEscape($page['csrf']) ?>"><input type="hidden" name="version" value="<?= (int)$record['version'] ?>"><input type="hidden" name="action" value="create_credit">
        <div class="invoice-wizard-body">
            <?php if ($failedWizardAction === 'create_credit'): ?><div class="notice" role="alert"><?php foreach ($page['errors'] as $error): ?><p><?= accountingEscape($error) ?></p><?php endforeach; ?></div><?php endif; ?>
            <label>Motivo de la nota de crédito *<input name="reason" required autofocus maxlength="255" value="<?= accountingEscape($wizardValue('reason', '', 'create_credit')) ?>"></label>
        </div>
        <footer class="invoice-wizard-footer"><button class="contact-button contact-button-primary" type="submit">Crear nota de crédito</button><button class="contact-button" type="button" data-invoice-wizard-close>Cancelar</button></footer>
    </form>
</dialog>
<?php endif; ?>
<script type="application/json" data-invoice-payment-settings><?= json_encode($page['settings'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="../../js/currency.js" defer></script><script src="../../js/invoice-payments.js" defer></script>
<script src="../../js/cash-change.js?v=<?= filemtime(dirname(__DIR__,2).'/js/cash-change.js') ?>" defer></script>
<script src="../../js/payment-exchange.js?v=<?= filemtime(dirname(__DIR__,2).'/js/payment-exchange.js') ?>" defer></script>
