<section class="customer-receivables" data-customer-receivables <?= !empty($receivablesDirect)?'data-receivables-direct':'' ?> <?= empty($receivablesDirect)?'data-receivables-endpoint="'.authEscape(authBasePath().'/modules/ventas/saldos-cliente.php').'"':'' ?> hidden aria-label="Cuentas por cobrar del cliente">
<div class="customer-receivables-heading" role="status" aria-live="polite"><strong data-receivables-title></strong><span data-receivables-total></span></div>
<details data-receivables-details><summary data-receivables-count>Facturas por cobrar</summary><ul data-receivables-invoices></ul><p data-receivables-help class="section-subtitle"></p></details>
</section>
<?php if(!empty($receivablesDirect)): ?>
<dialog class="customer-debt-dialog" data-customer-debt-dialog aria-labelledby="customer-debt-title" aria-describedby="customer-debt-description">
<h2 id="customer-debt-title">Este cliente tiene deuda pendiente</h2><p id="customer-debt-description" data-customer-debt-description></p>
<p>¿Seguro que quieres realizarle otra venta?</p><div class="customer-debt-dialog-actions"><button class="contact-button" type="button" data-debt-cancel autofocus>No, volver</button><button class="contact-button contact-button-primary" type="button" data-debt-continue>Sí, continuar</button></div>
</dialog>
<?php endif; ?>
<link rel="stylesheet" href="<?= authEscape(authBasePath()) ?>/css/customer-receivables.css?v=<?= filemtime(dirname(__DIR__,2).'/css/customer-receivables.css') ?>">
<script src="<?= authEscape(authBasePath()) ?>/js/customer-receivables.js?v=<?= filemtime(dirname(__DIR__,2).'/js/customer-receivables.js') ?>" defer></script>
