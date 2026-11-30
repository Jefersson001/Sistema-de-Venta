<?php if($canReopen??false): $reopenStep='';foreach($review['blocking']??[] as $issue){if(isset($steps[$issue['step']??''])){$reopenStep=$issue['step'];break;}} ?>
<form class="setup-reopen-form" method="post" action="<?= $base ?><?= $setupEndpoint ?>?request=<?= $id ?>&amp;step=final&amp;in_request=<?= $inRequest?1:0 ?>">
<input type="hidden" name="csrf" value="<?= $e($_SESSION['auth_csrf']) ?>"><input type="hidden" name="version" value="<?= (int)$state['version'] ?>"><input type="hidden" name="action" value="reopen">
<label>Paso que necesitas corregir<select name="step"><?php foreach($steps as $key=>$definition): ?><option value="<?= $e($key) ?>" <?= $key===$reopenStep?'selected':'' ?>><?= $e($definition['name']) ?></option><?php endforeach; ?></select></label>
<p>Los datos y los demás pasos se conservan. Al guardar la corrección deberás validar nuevamente antes de activar.</p>
<button class="site-button button-outline" type="submit">Volver a configuración</button></form>
<?php endif; ?>
