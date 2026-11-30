<details class="demo-first-login" data-demo-first-access <?= !$accessReady?'hidden':'' ?>><summary>Primer ingreso</summary>
<p>La cuenta del sistema es diferente de tu cuenta del portal.</p>
<?php if($accessReady&&$clientDemoEnvironment): ?>
<label>Usuario del sistema<input readonly value="<?= $e($clientDemoEnvironment['login']) ?>" autocomplete="off" id="demo-login-user"><button type="button" class="site-button button-outline" data-demo-copy="demo-login-user">Copiar usuario</button></label>
<?php if(!empty($clientDemoEnvironment['must_change_password'])&&$clientInitialPassword!==null): ?><label>Contraseña temporal<input type="password" readonly value="<?= $e($clientInitialPassword) ?>" autocomplete="off" id="demo-login-password"><span class="demo-login-actions"><button type="button" class="site-button button-outline" data-demo-secret="demo-login-password" aria-pressed="false">Mostrar contraseña</button><button type="button" class="site-button button-outline" data-demo-copy="demo-login-password">Copiar contraseña</button></span></label><p>Al ingresar, el sistema te pedirá cambiar esta contraseña. Después utiliza la que hayas definido.</p>
<?php elseif(!empty($clientDemoEnvironment['must_change_password'])): ?><p>Solicita a administración una nueva contraseña temporal desde Conversación.</p>
<?php else: ?><p>Utiliza la contraseña que estableciste al ingresar. La contraseña temporal ya dejó de estar disponible.</p><?php endif; ?>
<?php else: ?><a class="site-text-link" href="<?= $e($tabUrl.'&tab=datos') ?>">Consultar mis datos de primer ingreso</a><?php endif; ?>
<span role="status" data-demo-copy-status></span></details>
