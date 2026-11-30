<?php if($clientSetup??false): $helpStep=$selected!==''?$selected:'final';$helpTitle=$steps[$helpStep]['name']??'Revisión final';$helpBody='Necesito ayuda con el paso «'.$helpTitle.'» de mi demostración. Solicitud #'.$id.'.'; ?>
<a class="site-button button-outline setup-help" data-demo-help="<?= $e($helpBody) ?>" href="<?= $e($base.'/portal-demo.php?'.http_build_query(['request'=>$id,'tab'=>'seguimiento','help_step'=>$helpStep])) ?>">Necesito ayuda</a>
<?php endif; ?>
