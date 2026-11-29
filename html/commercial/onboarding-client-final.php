<section class="workspace-section setup-content setup-final">
<header><p class="site-eyebrow">REVISIÓN FINAL</p><h2><?= $completed===count($steps)?'Configuración completada':'Revisa los pasos pendientes' ?></h2><p><?= $e($environment['company_name']) ?></p></header>
<?php if($completed===count($steps)): ?><p class="form-success" role="status">Tu configuración está guardada. Administración revisará el ambiente y activará tu demostración. El acceso al sistema aparecerá en esta solicitud cuando esté activo.</p>
<?php else: ?><p class="setup-note">Completa los pasos del asistente para que administración pueda revisar tu ambiente.</p><?php endif; ?>
<ul class="setup-checks"><?php foreach($steps as $key=>$definition): $done=isset($state['steps'][$key]); ?><li class="<?= $done?'check-ok':'check-blocked' ?>"><span aria-hidden="true"><?= $done?'✓':'·' ?></span><div><strong><?= $e($definition['name']) ?></strong><small><?= $done?'Completado':'Pendiente' ?></small></div><?php if($done||$key===$firstPending): ?><a class="site-text-link" href="<?= $e(demoSetupPageUrl($id,$key,true,true)) ?>">Revisar</a><?php endif; ?></li><?php endforeach; ?></ul>
<a class="site-button button-outline" href="<?= $e(demoSetupPageUrl($id,'',true,true)) ?>">Volver al resumen</a>
</section>
