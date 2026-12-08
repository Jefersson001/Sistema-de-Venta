<?php
$record = $page['record'];
$editing = isset($record['id']);
$selectedType = contactCatalogRecord($page['catalogs']['types'], contactId($record['type_id'] ?? null));
$isClient = ($selectedType['system_key'] ?? null) === 'client';
$isSeller = ($selectedType['system_key'] ?? null) === 'salesperson';
$isWaiter = ($selectedType['system_key'] ?? null) === 'waiter';
$isExternalPartner = in_array($selectedType['system_key'] ?? '', ['client', 'supplier'], true);
?>
<section aria-labelledby="contact-title">
    <div class="contact-toolbar">
        <div><a class="overview-link" href="index.php">← Contactos</a><h1 id="contact-title"><?= $editing ? contactEscape($record['name']) : 'Nuevo contacto' ?></h1></div>
        <?php if ($editing): ?>
        <form method="post" action="index.php?id=<?= (int) $record['id'] ?>">
            <input type="hidden" name="csrf" value="<?= contactEscape($page['csrf']) ?>"><input type="hidden" name="action" value="toggle_active">
            <button class="contact-button" type="submit"><?= $record['active'] ? 'Archivar contacto' : 'Restaurar contacto' ?></button>
        </form>
        <?php endif; ?>
    </div>
    <?php if (! ($record['active'] ?? 1)): ?><p class="notice" role="status">Este contacto está archivado. Puedes restaurarlo para que vuelva al listado de activos.</p><?php endif; ?>
    <form class="contact-sheet" method="post" enctype="multipart/form-data" action="index.php?<?= $editing ? 'id=' . (int) $record['id'] : 'new=1' ?><?= !empty($page['salesWizard']) ? '&amp;sales_wizard=1&amp;wizard_role='.rawurlencode($page['wizardRole']??'client').'&amp;wizard_scope='.rawurlencode(companyScopeToken()) : '' ?><?= !empty($page['directSellerId'])?'&amp;direct_seller_id='.(int)$page['directSellerId']:'' ?>">
        <input type="hidden" name="csrf" value="<?= contactEscape($page['csrf']) ?>"><input type="hidden" name="action" value="save_contact">
        <p class="section-subtitle">Los campos marcados con * son obligatorios.</p>
        <fieldset><legend>Información principal</legend>
            <div class="contact-form-grid">
                <label class="contact-full record-name-field">Nombre o razón social *<input name="name" required maxlength="160" autocomplete="name" value="<?= contactEscape($record['name'] ?? '') ?>"></label>
                <label>Persona o empresa *<select name="entity_kind" required><option value="person" <?= ($record['entity_kind'] ?? '') === 'person' ? 'selected' : '' ?>>Persona</option><option value="company" <?= ($record['entity_kind'] ?? '') === 'company' ? 'selected' : '' ?>>Empresa</option></select></label>
                <label>Tipo de contacto *<select name="type_id" required data-contact-type><option value="">Selecciona un tipo</option><?php foreach ($page['catalogs']['types'] as $type): ?><?php if (!empty($page['salesWizard']) && ($type['system_key'] ?? '') !== ($page['wizardRole']??'client')) continue; ?><option value="<?= (int) $type['id'] ?>" data-contact-kind="<?= contactEscape($type['system_key'] ?? '') ?>" <?= (int) ($record['type_id'] ?? 0) === (int) $type['id'] ? 'selected' : '' ?>><?= contactEscape($type['name']) ?></option><?php endforeach; ?></select></label>
                <p class="section-subtitle contact-full" data-contact-administrator-help <?= mb_strtolower(trim($selectedType['name']??''),'UTF-8')!=='administrador'?'hidden':'' ?>>El tipo Administrador clasifica al contacto. Los permisos del sistema se asignan en Ajustes → Usuarios y Grupos.</p>
                <div class="document-field">
                    <label for="document-number">Documento</label>
                    <div class="document-controls">
                        <label class="visually-hidden" for="document-type">Tipo de documento</label>
                        <select id="document-type" name="document_type_id" title="Tipo de documento">
                            <option value="">—</option>
                            <?php foreach ($page['catalogs']['document_types'] as $documentType): ?>
                                <option value="<?= (int) $documentType['id'] ?>" data-document-code="<?= contactEscape($documentType['code']) ?>" data-document-format="<?= documentInputFormat($documentType['code']) ?>" aria-label="<?= contactEscape($documentType['code'] . ' · ' . $documentType['name']) ?>" title="<?= contactEscape($documentType['name']) ?>" <?= (int) ($record['document_type_id'] ?? 0) === (int) $documentType['id'] ? 'selected' : '' ?>><?= contactEscape($documentType['code']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input id="document-number" name="tax_id" maxlength="40" value="<?= contactEscape($record['tax_id'] ?? '') ?>" placeholder="Número de documento">
                    </div>
                </div>
                <label>Correo electrónico<input name="email" type="email" maxlength="160" autocomplete="email" value="<?= contactEscape($record['email'] ?? '') ?>"></label>
                <label>Teléfono<input name="phone" type="tel" maxlength="40" autocomplete="tel" value="<?= contactEscape($record['phone'] ?? '') ?>"></label>
                <label>Móvil<input name="mobile" type="tel" maxlength="40" value="<?= contactEscape($record['mobile'] ?? '') ?>"></label>
                <label class="contact-full">Sitio web<input name="website" type="url" maxlength="200" value="<?= contactEscape($record['website'] ?? '') ?>" placeholder="https://"></label>
            </div>
        </fieldset>

        <div class="contact-notebook" data-notebook>
            <nav class="notebook-tabs" data-notebook-tabs aria-label="Información del contacto">
                <a id="tab-addresses" href="#page-addresses">Direcciones</a>
                <a id="tab-sales" href="#page-sales">Ventas y compras</a>
                <a id="tab-accounting" href="#page-accounting">Contabilidad</a>
                <a id="tab-inventory" href="#page-inventory">Inventario</a>
                <a id="tab-attachments" href="#page-attachments">Fotos y documentos</a>
                <a id="tab-notes" href="#page-notes">Notas internas</a>
            </nav>
            <section class="notebook-page" id="page-addresses" data-notebook-page aria-labelledby="tab-addresses">
                <div class="contact-notebook" data-notebook>
                    <nav class="notebook-tabs" data-notebook-tabs aria-label="Direcciones del contacto">
                        <a id="tab-primary-address" href="#page-primary-address">Principal</a>
                        <a id="tab-secondary-addresses" href="#page-secondary-addresses">Secundarias</a>
                    </nav>
                    <section class="notebook-page" id="page-primary-address" data-notebook-page aria-labelledby="tab-primary-address">
                        <fieldset data-contact-location><legend>Dirección y localización</legend>
                            <p class="section-subtitle">Selecciona primero el país, después el estado y la ciudad. <a class="inline-link" href="configuracion.php">Gestionar localizaciones</a></p>
                            <div class="contact-form-grid">
                                <?php $geoRecord=$record;$geoPrefix='';require __DIR__.'/geography.php'; ?>
                                <label>Código postal<input name="postal_code" maxlength="20" autocomplete="postal-code" value="<?= contactEscape($record['postal_code'] ?? '') ?>"></label>
                                <label class="contact-full">Dirección<input name="address" maxlength="255" autocomplete="street-address" value="<?= contactEscape($record['address'] ?? '') ?>" placeholder="Calle, edificio, local y referencias"></label>
                            </div>
                            <?php if (! $page['catalogs']['countries']): ?><p class="section-subtitle">Aún no hay países registrados. Puedes guardar el contacto sin localización o cargar los catálogos desde Configuración.</p><?php endif; ?>
                        </fieldset>
                        <?php
                        $geoRole='address';$geoTitle='Ubicación de la dirección principal';$geoHint='Guarda aquí el punto del cliente. La ubicación de cada venta se registra por separado en Ventas.';
                        $geoLatName='latitude';$geoLonName='longitude';$geoLatitude=$record['latitude']??null;$geoLongitude=$record['longitude']??null;$geoSourceName=null;$geoReadonly=!permissionHas('contactos.contacts',$editing?'edit':'create');
                        require dirname(__DIR__).'/partials/geolocation-fields.php';unset($geoHint,$geoReadonly);
                        ?>
                    </section>
                    <section class="notebook-page" id="page-secondary-addresses" data-notebook-page aria-labelledby="tab-secondary-addresses"><?php require __DIR__.'/addresses.php'; ?></section>
                </div>
            </section>
            <section class="notebook-page" id="page-sales" data-notebook-page aria-labelledby="tab-sales">
                <h2 class="notebook-page-title">Ventas y compras</h2>
                <div class="contact-form-grid" data-salesperson-field <?= ! $isClient ? 'hidden' : '' ?>>
                    <label>Vendedor asignado
                        <select name="salesperson_id" <?= ! $isClient ? 'disabled' : '' ?>>
                            <option value="">Sin vendedor asignado</option>
                            <?php foreach ($page['salespeople'] as $salesperson): ?>
                                <option value="<?= (int) $salesperson['id'] ?>" <?= (int) ($record['salesperson_id'] ?? 0) === (int) $salesperson['id'] ? 'selected' : '' ?>><?= contactEscape($salesperson['name']) ?><?= ! $salesperson['active'] ? ' (archivado)' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small>Selecciona un contacto de tipo Vendedor.</small>
                    </label>
                </div>
                <p class="section-subtitle" data-waiter-help <?= ! $isWaiter ? 'hidden' : '' ?>>Este mesero se elige al atender una mesa en Restaurante. Al cobrar, la venta y la factura quedan a su nombre. Para que vea sus mesas en su propio equipo, enlázalo a su usuario en Ajustes → Usuarios → Contacto.</p>
                <p class="section-subtitle" data-salesperson-help <?= $isClient || $isWaiter ? 'hidden' : '' ?>>La asignación de vendedor está disponible para contactos de tipo Cliente.</p>
                <?php if (! $page['salespeople']): ?><p class="section-subtitle" data-no-salesperson-help <?= $isWaiter ? 'hidden' : '' ?>>Para asignar un vendedor, crea primero un contacto de tipo Vendedor.</p><?php endif; ?>
            </section>
            <section class="notebook-page" id="page-accounting" data-notebook-page aria-labelledby="tab-accounting">
                <h2 class="notebook-page-title">Contabilidad</h2>
                <p class="section-subtitle">Los datos contables del contacto estarán disponibles próximamente.</p>
            </section>

            <section class="notebook-page" id="page-inventory" data-notebook-page aria-labelledby="tab-inventory">
                <h2 class="notebook-page-title">Inventario</h2>
                <div class="contact-form-grid" data-partner-location-field <?= ! $isExternalPartner ? 'hidden' : '' ?>>
                    <label>Ubicación relacionada<select name="partner_location_id" <?= ! $isExternalPartner ? 'disabled' : '' ?>><option value="">Ubicación predeterminada</option><?php foreach ($page['storage']['locations'] as $location): ?><?php if (in_array($location['location_type'], ['customer', 'supplier'], true)): ?><option value="<?= (int) $location['id'] ?>" data-partner-kind="<?= $location['location_type'] === 'customer' ? 'client' : 'supplier' ?>" <?= (int) ($record['partner_location_id'] ?? 0) === (int) $location['id'] ? 'selected' : '' ?>><?= contactEscape($location['name']) ?></option><?php endif; ?><?php endforeach; ?></select><small>Cliente: destino de entregas. Proveedor: origen de recepciones.</small></label>
                </div>
                <div class="contact-form-grid" data-storage-seller-field <?= ! $isSeller ? 'hidden' : '' ?>>
                    <label>Almacén relacionado
                        <select name="warehouse_id" data-related-warehouse <?= ! $isSeller ? 'disabled' : '' ?>>
                            <option value="">Sin almacén relacionado</option>
                            <?php foreach ($page['storage']['warehouses'] as $warehouse): ?><option value="<?= (int) $warehouse['id'] ?>" <?= (int) ($record['warehouse_id'] ?? 0) === (int) $warehouse['id'] ? 'selected' : '' ?>><?= contactEscape($warehouse['name']) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label>Ubicación interna del vendedor
                        <select name="location_id" data-related-location <?= ! $isSeller ? 'disabled' : '' ?>>
                            <option value="">Automática si el almacén tiene una sola ubicación interna</option>
                            <?php foreach ($page['storage']['locations'] as $location): ?><?php if ($location['location_type'] === 'internal'): ?><option value="<?= (int) $location['id'] ?>" data-warehouse-id="<?= (int) $location['warehouse_id'] ?>" <?= (int) ($record['location_id'] ?? 0) === (int) $location['id'] ? 'selected' : '' ?>><?= contactEscape($location['name']) ?></option><?php endif; ?><?php endforeach; ?>
                        </select>
                        <small>Ventas Directas utiliza esta ubicación para vender y recibir mercancía. Si hay varias en el almacén, selecciona una.</small>
                    </label>
                </div>
            </section>
            <section class="notebook-page" id="page-attachments" data-notebook-page aria-labelledby="tab-attachments">
                <?php require __DIR__.'/attachments.php'; ?>
            </section>
            <section class="notebook-page" id="page-notes" data-notebook-page aria-labelledby="tab-notes">
                <h2 class="notebook-page-title">Notas internas</h2>
                <label><span class="visually-hidden">Notas internas</span><textarea name="notes" rows="4" maxlength="5000" placeholder="Información adicional del contacto"><?= contactEscape($record['notes'] ?? '') ?></textarea></label>
            </section>
        </div>
        <div class="contact-form-actions"><button class="contact-button contact-button-primary" type="submit">Guardar contacto</button><a class="contact-button" href="index.php">Volver al listado</a></div>
    </form>
</section>
<script src="../../js/contact-attachments.js?v=<?= filemtime(dirname(__DIR__,2).'/js/contact-attachments.js') ?>" defer></script>

<script src="../../js/contact-addresses.js?v=<?= filemtime(dirname(__DIR__,2).'/js/contact-addresses.js') ?>" defer></script>
