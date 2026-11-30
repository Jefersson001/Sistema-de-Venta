<?php $licenseStatus=platformLicenseStatus($currentLicense); ?>
<section class="workspace-section setup-content setup-final">
<header><p class="site-eyebrow">VALIDACIÓN FINAL</p><h2><?= $licenseStatus==='expired'?'Demostración vencida':($licenseStatus==='suspended'?'Demostración suspendida':($activation||$currentLicense['state']!=='pending'?'Demostración activada':($clientActivationReady?'Configuración validada':'Validar configuración'))) ?></h2><p><?= $e($environment['company_name']) ?></p></header>
<?php if($activation||$currentLicense['state']!=='pending'): ?>
<p class="<?= $licenseStatus==='active'?'form-success':'setup-note' ?>" role="status">Estado actual: <span data-license-status><?= $e(commercialDemoLicenseLabel($currentLicense)) ?></span>.</p>
<dl class="request-detail-fields"><div><dt>Usuario del cliente</dt><dd><?= $e($environment['login']) ?></dd></div><div><dt>Duración</dt><dd><?= (int)$currentLicense['duration_days'] ?> días</dd></div><div><dt>Inicio</dt><dd><?= $e($currentLicense['starts_on']?:'Sin fecha') ?></dd></div><div><dt>Fin</dt><dd><?= $e($currentLicense['ends_on']?:'Sin fecha') ?></dd></div><?php if($licenseStatus==='active'&&!empty($environment['must_change_password'])): ?><div><dt>Contraseña temporal</dt><dd><?= $initialPassword!==null?'<code>'.$e($initialPassword).'</code>':'No disponible; solicita a administración que restablezca el acceso.' ?></dd></div><?php endif; ?></dl>
<p>Debes cambiar la contraseña temporal al ingresar al sistema.</p>
<?php elseif(($assignment['configured_by']??'admin')!=='client'): ?>
<p class="setup-note">Administración está configurando y activando tu ambiente. Puedes consultar el avance desde esta solicitud; te avisaremos cuando puedas ingresar.</p>
<?php elseif($completed!==count($steps)): ?>
<p class="setup-note">Completa todos los pasos antes de validar y activar tu demostración.</p>
<ul class="setup-checks"><?php foreach($steps as $key=>$definition): $done=isset($state['steps'][$key]); ?><li class="<?= $done?'check-ok':'check-blocked' ?>"><span aria-hidden="true"><?= $done?'✓':'·' ?></span><div><strong><?= $e($definition['name']) ?></strong><small><?= $done?'Completado':'Pendiente' ?></small></div><?php if($done||$key===$firstPending): ?><a class="site-text-link" href="<?= $e(demoSetupPageUrl($id,$key,true,true)) ?>">Revisar</a><?php endif; ?></li><?php endforeach; ?></ul>
<?php elseif(!$clientActivationReviewed): ?>
<p class="setup-note">Tus pasos están guardados. Valida la configuración para comprobar que el ambiente esté listo y activar tu demostración.</p>
<form class="setup-validation-form" action="<?= $base ?>/configurar-demo-cliente.php?request=<?= $id ?>&amp;step=final" method="post"><input type="hidden" name="csrf" value="<?= $e($_SESSION['auth_csrf']) ?>"><input type="hidden" name="action" value="validate"><button class="site-button" type="submit">Validar configuración</button></form>
<?php else: ?>
<p class="<?= $review['ready']?'form-success':'form-errors' ?>" role="status"><?= $review['ready']?'La configuración está lista. Puedes activar tu demostración.':count($review['blocking']).' requisitos pendientes. Corrígelos y vuelve a validar.' ?></p>
<ul class="setup-checks"><?php foreach(array_filter($review['checks'],static fn($c)=>!$c['ok']) as $check): ?><li class="<?= $check['blocking']?'check-blocked':'check-warning' ?>"><span aria-hidden="true"><?= $check['blocking']?'!':'·' ?></span><div><strong><?= $e($check['label']) ?></strong><small><?= $check['blocking']?'Pendiente obligatorio':'Advertencia' ?></small></div><?php if($check['step']): ?><a class="site-text-link" href="<?= $e(demoSetupPageUrl($id,$check['step'],true,true)) ?>">Revisar</a><?php endif; ?></li><?php endforeach; ?></ul>
<?php if($review['ready']): ?>
<details class="setup-success-checks"><summary><?= count(array_filter($review['checks'],static fn($c)=>$c['ok'])) ?> comprobaciones correctas</summary><ul class="setup-checks"><?php foreach(array_filter($review['checks'],static fn($c)=>$c['ok']) as $check): ?><li class="check-ok"><span aria-hidden="true">✓</span><div><strong><?= $e($check['label']) ?></strong><small>Correcto</small></div></li><?php endforeach; ?></ul></details>
<form class="setup-activation-form" action="<?= $base ?>/configurar-demo-cliente.php?request=<?= $id ?>&amp;step=final" method="post"><input type="hidden" name="csrf" value="<?= $e($_SESSION['auth_csrf']) ?>"><input type="hidden" name="action" value="activate"><input type="hidden" name="license_version" value="<?= (int)$currentLicense['version'] ?>"><input type="hidden" name="fingerprint" value="<?= $e($review['fingerprint']) ?>">
<p>Tu demostración tendrá los <strong><?= (int)$currentLicense['duration_days'] ?> días aprobados</strong> al preparar el ambiente y empezará cuando la actives.</p>
<?php if($review['warnings']): ?><label class="setup-review-check"><input type="checkbox" name="accept_warnings" value="1" required><span>Revisé las advertencias y continuaré con esos ajustes después.</span></label><?php endif; ?>
<label class="setup-review-check"><input type="checkbox" name="confirm_activation" value="1" required><span>Confirmo que quiero activar mi demostración y habilitar el acceso al sistema.</span></label><button class="site-button" type="submit">Activar mi demostración</button></form>
<?php else: ?>
<form class="setup-validation-form" action="<?= $base ?>/configurar-demo-cliente.php?request=<?= $id ?>&amp;step=final" method="post"><input type="hidden" name="csrf" value="<?= $e($_SESSION['auth_csrf']) ?>"><input type="hidden" name="action" value="validate"><button class="site-button button-outline" type="submit">Volver a validar</button></form>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__.'/setup-help.php';require __DIR__.'/setup-reopen.php'; ?>
<?php if(($assignment['configured_by']??'admin')==='client'): ?><a class="site-button button-outline" href="<?= $e(demoSetupPageUrl($id,'',true,true)) ?>">Volver al resumen</a><?php endif; ?>
</section>
