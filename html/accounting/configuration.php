<?php $page = $modulePageData; ?>
<?php if ($page['flash']): ?><p class="notice notice-success" role="status"><?= accountingEscape($page['flash']) ?></p><?php endif; ?>
<?php if ($page['errors']): ?><div class="notice notice-error" role="alert"><ul><?php foreach ($page['errors'] as $error): ?><li><?= accountingEscape($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if ($page['available']): ?>
<section aria-labelledby="accounting-title">
    <div class="contact-toolbar"><div><p class="eyebrow">CONTABILIDAD · CONFIGURACIÓN</p>
        <?php if ($page['view'] !== 'home'): ?><a class="overview-link" href="<?= $page['view'] === 'form' ? 'configuracion.php?section=payment_terms' : 'configuracion.php' ?>">← <?= $page['view'] === 'form' ? 'Términos de pago' : 'Configuración' ?></a><?php endif; ?>
        <h1 id="accounting-title"><?= $page['view'] === 'home' ? 'Configuración' : ($page['view']==='fiscal'?'Numeración fiscal':($page['view']==='withholding'?'Retenciones e IGTF':'Términos de pago')) ?></h1></div>
        <?php if ($page['view'] === 'list'): ?><a class="contact-button contact-button-primary" href="configuracion.php?section=payment_terms&amp;new=1">+ Nuevo término de pago</a><?php endif; ?>
    </div>
    <?php if ($page['view'] === 'home'): ?>
        <div class="catalog-options"><a class="catalog-option" href="configuracion.php?section=concepts"><strong>Conceptos de ingresos y egresos</strong><span>Configurar →</span></a><a class="catalog-option" href="configuracion.php?section=accounts"><strong>Cajas y bancos</strong><span>Configurar →</span></a><a class="catalog-option" href="configuracion.php?section=methods"><strong>Medios de pago</strong><span>Configurar →</span></a><a class="catalog-option" href="configuracion.php?section=currencies"><strong>Monedas</strong><span>Configurar →</span></a><a class="catalog-option" href="configuracion.php?section=fiscal"><strong>Numeración fiscal</strong><span>Configurar →</span></a><a class="catalog-option" href="configuracion.php?section=withholding"><strong>Retenciones e IGTF</strong><span>Configurar →</span></a><a class="catalog-option" href="configuracion.php?section=payment_terms"><strong>Términos de pago</strong><span><?= $page['total'] ?> registros <span aria-hidden="true">→</span></span></a></div>
    <?php elseif ($page['view'] === 'fiscal'): $fiscal=$page['record']; ?>
        <form class="contact-sheet" method="post" action="configuracion.php?section=fiscal">
            <input type="hidden" name="csrf" value="<?= accountingEscape($page['csrf']) ?>"><input type="hidden" name="action" value="save_fiscal_numbering"><input type="hidden" name="version" value="<?= (int)$fiscal['version'] ?>">
            <h2>Número de control de facturas de cliente</h2>
            <p class="section-subtitle">Se asigna automáticamente al registrar cada factura o nota de crédito de cliente y no se reutiliza. Configura la serie y el próximo número según tu talonario o imprenta autorizada.</p>
            <div class="contact-form-grid">
                <label>Serie o prefijo<input name="control_prefix" maxlength="10" pattern="[A-Za-z0-9\-]{0,10}" value="<?= accountingEscape((string)$fiscal['control_prefix']) ?>"><small>Ej.: 00-</small></label>
                <label>Próximo número *<input type="number" name="control_next" min="1" required value="<?= (int)$fiscal['control_next'] ?>"></label>
                <label>Dígitos *<input type="number" name="control_digits" min="4" max="12" required value="<?= (int)$fiscal['control_digits'] ?>"></label>
            </div>
            <dl class="workspace-balance-summary"><div><dt>Próximo número de control</dt><dd data-fiscal-preview><?= accountingEscape($page['preview'] ?? '') ?></dd></div>
                <div><dt>Último asignado</dt><dd><?= !empty($page['last'])?accountingEscape($page['last']['control_number'].' · '.$page['last']['name']):'Ninguno' ?></dd></div></dl>
            <div class="contact-form-actions"><button class="contact-button contact-button-primary" type="submit">Guardar</button><a class="contact-button" href="configuracion.php">Volver</a></div>
        </form>
    <?php elseif ($page['view'] === 'withholding'): $w=$page['record']; ?>
        <form class="contact-sheet" method="post" action="configuracion.php?section=withholding">
            <input type="hidden" name="csrf" value="<?= accountingEscape($page['csrf']) ?>"><input type="hidden" name="action" value="save_withholding_settings"><input type="hidden" name="version" value="<?= (int)$w['version'] ?>">
            <h2>Retención de IVA</h2>
            <p class="section-subtitle">Actívala si la empresa fue designada agente de retención (contribuyente especial). Los comprobantes se numeran con el año, el mes y una secuencia de 8 dígitos.</p>
            <div class="contact-form-grid">
                <div class="product-options"><label><input type="checkbox" name="vat_agent" value="1" <?= $w['vat_agent'] ? 'checked' : '' ?>> La empresa es agente de retención de IVA</label></div>
                <label>Porcentaje habitual *<select name="vat_rate"><?php foreach (WITHHOLDING_VAT_RATES as $rate => $label): ?><option value="<?= $rate ?>" <?= (string)$w['vat_rate'] === $rate ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select><small>Se puede cambiar en cada comprobante.</small></label>
                <label>Próximo comprobante *<input type="number" name="vat_next" min="1" max="99999999" required value="<?= (int)$w['vat_next'] ?>"><small>Este mes: <?= accountingEscape($page['preview']['vat'] ?? '') ?></small></label>
            </div>
            <h2>Retención de ISLR</h2>
            <div class="contact-form-grid">
                <div class="product-options"><label><input type="checkbox" name="islr_agent" value="1" <?= $w['islr_agent'] ? 'checked' : '' ?>> La empresa es agente de retención de ISLR</label></div>
                <label>Próximo comprobante *<input type="number" name="islr_next" min="1" max="99999999" required value="<?= (int)$w['islr_next'] ?>"><small>Este mes: <?= accountingEscape($page['preview']['islr'] ?? '') ?></small></label>
            </div>
            <h2>IGTF</h2>
            <p class="section-subtitle">Impuesto a las grandes transacciones financieras. Al registrar un cobro o pago en divisas se puede marcar «Incluir IGTF»: el impuesto se suma al importe y entra o sale de la misma caja o banco.</p>
            <div class="contact-form-grid">
                <div class="product-options"><label><input type="checkbox" name="igtf_enabled" value="1" <?= $w['igtf_enabled'] ? 'checked' : '' ?>> Calcular IGTF en pagos en divisas</label></div>
                <label>Porcentaje *<input name="igtf_rate" inputmode="decimal" required value="<?= accountingEscape((string)$w['igtf_rate']) ?>"></label>
            </div>
            <div class="contact-form-actions"><button class="contact-button contact-button-primary" type="submit">Guardar</button><a class="contact-button" href="configuracion.php">Volver</a></div>
        </form>
        <section class="contact-sheet" id="islr-concepts" aria-labelledby="islr-concepts-title">
            <h2 id="islr-concepts-title">Conceptos de ISLR</h2>
            <p class="section-subtitle">Porcentaje que se retiene por cada tipo de pago. El sustraendo se indica en Bs y se resta del importe retenido. Revisa los valores con tu contador según la normativa vigente.</p>
            <div class="contact-table-wrap"><table class="contact-table"><thead><tr><th scope="col">Código</th><th scope="col">Concepto</th><th scope="col">Porcentaje</th><th scope="col">Sustraendo (Bs)</th><th scope="col">Activo</th><th scope="col">Acciones</th></tr></thead><tbody>
            <?php foreach ($page['concepts'] as $concept): $formId = 'islr-concept-' . (int)$concept['id']; ?>
                <tr>
                    <td><input form="<?= $formId ?>" name="code" maxlength="10" value="<?= accountingEscape($concept['code']) ?>" aria-label="Código"></td>
                    <td><input form="<?= $formId ?>" name="name" maxlength="160" required value="<?= accountingEscape($concept['name']) ?>" aria-label="Concepto"></td>
                    <td><input form="<?= $formId ?>" name="rate" inputmode="decimal" required value="<?= accountingEscape($concept['rate']) ?>" aria-label="Porcentaje"></td>
                    <td><input form="<?= $formId ?>" name="subtrahend" inputmode="decimal" value="<?= accountingEscape($concept['subtrahend']) ?>" aria-label="Sustraendo"></td>
                    <td><input form="<?= $formId ?>" type="checkbox" name="active" value="1" <?= $concept['active'] ? 'checked' : '' ?> aria-label="Activo"></td>
                    <td><form id="<?= $formId ?>" method="post" action="configuracion.php?section=withholding"><input type="hidden" name="csrf" value="<?= accountingEscape($page['csrf']) ?>"><input type="hidden" name="concept_id" value="<?= (int)$concept['id'] ?>"><button class="contact-button" type="submit" name="action" value="save_islr_concept">Guardar</button></form></td>
                </tr>
            <?php endforeach; ?>
                <tr>
                    <td><input form="islr-concept-new" name="code" maxlength="10" aria-label="Código del nuevo concepto"></td>
                    <td><input form="islr-concept-new" name="name" maxlength="160" required placeholder="Nuevo concepto" aria-label="Nombre del nuevo concepto"></td>
                    <td><input form="islr-concept-new" name="rate" inputmode="decimal" required placeholder="0,00" aria-label="Porcentaje del nuevo concepto"></td>
                    <td><input form="islr-concept-new" name="subtrahend" inputmode="decimal" placeholder="0,00" aria-label="Sustraendo del nuevo concepto"></td>
                    <td></td>
                    <td><form id="islr-concept-new" method="post" action="configuracion.php?section=withholding"><input type="hidden" name="csrf" value="<?= accountingEscape($page['csrf']) ?>"><button class="contact-button" type="submit" name="action" value="save_islr_concept">Agregar</button></form></td>
                </tr>
            </tbody></table></div>
        </section>
    <?php elseif ($page['view'] === 'form'): ?>
        <form class="contact-sheet" method="post" action="configuracion.php?section=payment_terms<?= isset($page['record']['id']) ? '&amp;id=' . (int) $page['record']['id'] : '&amp;new=1' ?>">
            <input type="hidden" name="csrf" value="<?= accountingEscape($page['csrf']) ?>"><input type="hidden" name="action" value="save_payment_term">
            <h2><?= isset($page['record']['id']) ? 'Editar término de pago' : 'Nuevo término de pago' ?></h2>
            <label>Nombre *<input name="name" required maxlength="120" value="<?= accountingEscape($page['record']['name'] ?? '') ?>"></label>
            <label>Días hasta el vencimiento<input type="number" name="days" min="0" max="36500" required value="<?= (int)($page['record']['days']??0) ?>"></label>
            <div class="contact-form-actions"><button class="contact-button contact-button-primary" type="submit">Guardar</button><a class="contact-button" href="configuracion.php?section=payment_terms">Volver al listado</a></div>
        </form>
    <?php else: ?>
        <form class="contact-filters" method="get" action="configuracion.php"><input type="hidden" name="section" value="payment_terms"><label>Buscar<input name="q" type="search" maxlength="120" value="<?= accountingEscape($page['search']) ?>" placeholder="Nombre del término de pago"></label><button class="contact-button" type="submit">Buscar</button><a class="contact-button" href="configuracion.php?section=payment_terms">Limpiar</a></form>
        <div class="contact-table-wrap" role="region" aria-label="Términos de pago" tabindex="0"><table class="contact-table"><thead><tr><th scope="col">Nombre</th><th scope="col">Acción</th></tr></thead><tbody>
            <?php foreach ($page['terms'] as $term): ?><tr><td><a class="contact-name" href="configuracion.php?section=payment_terms&amp;id=<?= (int) $term['id'] ?>"><?= accountingEscape($term['name']) ?></a></td><td><a class="inline-link" href="configuracion.php?section=payment_terms&amp;id=<?= (int) $term['id'] ?>">Editar<span class="visually-hidden"> <?= accountingEscape($term['name']) ?></span></a></td></tr><?php endforeach; ?>
            <?php if (! $page['terms']): ?><tr><td colspan="2" class="contact-empty">No hay términos de pago. Pulsa «Nuevo término de pago» para crear uno.</td></tr><?php endif; ?>
        </tbody></table></div>
        <nav class="contact-pagination" aria-label="Páginas de términos de pago"><span>Página <?= $page['currentPage'] ?> de <?= $page['pages'] ?></span><?php foreach (['Anterior' => $page['currentPage'] - 1, 'Siguiente' => $page['currentPage'] + 1] as $label => $number): ?><?php if ($number >= 1 && $number <= $page['pages']): ?><a class="contact-button" href="configuracion.php?<?= accountingEscape(http_build_query(['section' => 'payment_terms', 'q' => $page['search'], 'page' => $number])) ?>"><?= $label ?></a><?php endif; ?><?php endforeach; ?></nav>
    <?php endif; ?>
</section>
<?php endif; ?>
