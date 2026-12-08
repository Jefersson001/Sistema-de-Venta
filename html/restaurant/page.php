<?php
declare(strict_types=1);
$page=$modulePageData;$h='restaurantEscape';
$csrf=$_SESSION['auth_csrf'];
$formToken=static function()use($csrf,$h):void {echo '<input type="hidden" name="csrf" value="'.$h($csrf).'">';};
$requestKey=static function()use($h):void {
    $key=$_SERVER['REQUEST_METHOD']==='POST'&&is_string($_POST['request_key']??null)?$_POST['request_key']:bin2hex(random_bytes(32));
    echo '<input type="hidden" name="request_key" value="'.$h($key).'">';
};
$stateNames=['free'=>'Libre','reserved'=>'Reservada','cleaning'=>'Por limpiar','occupied'=>'Ocupada','open'=>'Abierta','billing'=>'En cobro','closed'=>'Cerrada','cancel'=>'Anulada'];
$titles=['map'=>'Mesas','configuration'=>'Organiza tu restaurante','accounts'=>'Cuentas del restaurante','account'=>isset($_GET['new'])?'Abrir cuenta':($page['record']['name']??'Cuenta'),'table'=>$page['table']['name']??'Mesa','error'=>'Registro no disponible'];
if(($page['posReady']??false)&&isset($page['assignments'])){
    $activeNames=array_column(array_values(array_filter($page['assignments'],static fn($s)=>!$s['released_at'])),'table_name');
    if($activeNames)$titles['account']=implode(' + ',$activeNames);
}
if($page['view']==='preview')$titles['preview']=$page['table']['name'];
if($page['view']==='configuration')$titles['configuration']=$page['section']==='restaurant_tables'?'Mesas del restaurante':'Áreas de mesas';
$subtitle=$page['view']==='configuration'
    ?($page['section']==='restaurant_tables'?'Administra las mesas, su capacidad y el área a la que pertenecen.':'Organiza los espacios donde atiendes a tus clientes.')
    :(($page['posReady']??false)?'Agrega productos al pedido y factura cuando termines.':'Selecciona una mesa para comenzar.');
?>
<div class="restaurant-workspace">
<header class="restaurant-heading"><div><p class="eyebrow">RESTAURANTE</p><h1><?= $h($titles[$page['view']]) ?></h1><p class="section-subtitle"><?= $h($subtitle) ?></p></div><?php if($page['view']!=='configuration'): ?><span class="restaurant-service-tag"><span aria-hidden="true">●</span> Servicio de mesas</span><?php endif; ?></header>
<?php if($page['notice']): ?><p class="restaurant-notice" role="status"><?= $h($page['notice']) ?></p><?php endif; ?>
<?php if($page['error']): ?><p class="restaurant-error" role="alert"><?= $h($page['error']) ?></p><?php endif; ?>
<?php if(!$page['installed']): ?>
<section class="restaurant-panel restaurant-empty"><h2>El módulo está listo para instalar</h2><p>Solicita al administrador completar la instalación de Restaurante para comenzar a organizar tus mesas.</p></section>
<?php elseif($page['view']==='map'): ?>
<?php $counts=['free'=>0,'occupied'=>0,'reserved'=>0,'cleaning'=>0];foreach($page['tables'] as $t)$counts[$t['occupied']?'occupied':$t['service_state']]++; ?>
<section class="restaurant-stats" aria-label="Resumen de mesas"><?php foreach($counts as $state=>$count): ?><div class="restaurant-stat"><span class="restaurant-dot restaurant-dot--<?= $h($state) ?>"></span><span><?= $h($stateNames[$state]) ?></span><strong data-restaurant-count="<?= $h($state) ?>"><?= $count ?></strong></div><?php endforeach; ?></section>
<?php if(!$page['tables']): ?>
<section class="restaurant-panel restaurant-empty"><div class="restaurant-empty-symbol" aria-hidden="true">▦</div><h2>Tu salón comienza aquí</h2><p>Indica cuántas mesas necesitas. Después, toca una y comienza a agregar productos.</p><?php if(permissionHas('restaurante.configuration','configure')): ?><form class="restaurant-quick-setup" action="configuracion.php" method="post"><?php $formToken();$requestKey(); ?><input type="hidden" name="action" value="setup_tables"><label>Cantidad de mesas<input name="table_count" type="number" min="1" max="30" value="6" required></label><button class="button button-primary" type="submit">Crear mis mesas</button></form><?php endif; ?></section>
<?php else: ?>
<div class="restaurant-toolbar"><label>Área<select data-restaurant-area><option value="">Todas las áreas</option><?php foreach($page['areas'] as $area)if($area['active']): ?><option value="<?= (int)$area['id'] ?>"><?= $h($area['name']) ?></option><?php endif; ?></select></label><label class="restaurant-mine-toggle"><input type="checkbox" data-restaurant-mine-filter> Mis mesas</label><p>Selecciona una mesa para gestionar su atención.</p></div>
<?php foreach($page['areas'] as $area): $tables=array_values(array_filter($page['tables'],static fn($t)=>(int)$t['area_id']===(int)$area['id']));if(!$tables)continue; ?>
<section class="restaurant-panel restaurant-area" data-restaurant-area-id="<?= (int)$area['id'] ?>"><div class="restaurant-section-heading"><h2><?= $h($area['name']) ?></h2><span><?= count($tables) ?> mesas</span></div><div class="restaurant-floor" aria-label="Mesas de <?= $h($area['name']) ?>">
<?php foreach($tables as $table):$state=$table['occupied']?'occupied':$table['service_state']; ?>
<?php require __DIR__.'/table-tile.php'; ?>
<?php endforeach; ?></div></section><?php endforeach; ?>
<p class="restaurant-panel restaurant-empty" data-restaurant-mine-empty hidden>No tienes mesas en atención. Desmarca «Mis mesas» para ver todo el salón.</p>
<?php endif; ?>
<?php elseif($page['view']==='configuration'): ?>
<nav class="restaurant-tabs" aria-label="Configuración del restaurante"><a class="<?= $page['section']==='restaurant_areas'?'is-active':'' ?>" href="configuracion.php?section=restaurant_areas" <?= $page['section']==='restaurant_areas'?'aria-current="page"':'' ?>>Áreas</a><a class="<?= $page['section']==='restaurant_tables'?'is-active':'' ?>" href="configuracion.php?section=restaurant_tables" <?= $page['section']==='restaurant_tables'?'aria-current="page"':'' ?>>Mesas</a></nav>
<?php $isTable=$page['section']==='restaurant_tables'; ?>
<?php if($page['editing']): $record=$page['record']??[];$values=$_SERVER['REQUEST_METHOD']==='POST'?$_POST:$record; ?>
<form method="post" class="restaurant-panel restaurant-form"><?php $formToken(); ?><input type="hidden" name="action" value="<?= $isTable?'save_restaurant_table':'save_restaurant_area' ?>"><input type="hidden" name="version" value="<?= $h($values['version']??'') ?>">
<div class="restaurant-section-heading"><h2><?= $record?'Editar':'Nueva' ?> <?= $isTable?'mesa':'área' ?></h2></div>
<div class="restaurant-fields"><label>Nombre<input name="name" required maxlength="<?= $isTable?60:100 ?>" placeholder="<?= $isTable?'Ej. Mesa 01':'Ej. Terraza' ?>" value="<?= $h($values['name']??'') ?>"></label>
<?php if($isTable): ?>
<label>Área<select name="area_id" required><option value="">Selecciona un área</option><?php foreach($page['areas'] as $area): ?><option value="<?= (int)$area['id'] ?>" <?= (int)($values['area_id']??0)===(int)$area['id']?'selected':'' ?>><?= $h($area['name'].(!$area['active']?' · Inactiva':'')) ?></option><?php endforeach; ?></select></label>
<label>Capacidad<input name="capacity" type="number" required min="1" max="100" value="<?= $h($values['capacity']??2) ?>"></label><label>Ubicación o referencia<input name="location_label" maxlength="120" placeholder="Ej. Junto a la ventana" value="<?= $h($values['location_label']??'') ?>"></label>
<label>Columna en el mapa<input name="position_x" type="number" required min="1" max="6" value="<?= $h($values['position_x']??1) ?>"><small>De 1 a 6, de izquierda a derecha.</small></label><label>Fila en el mapa<input name="position_y" type="number" required min="1" max="20" value="<?= $h($values['position_y']??1) ?>"><small>De 1 a 20, de arriba hacia abajo.</small></label>
<?php else: ?><label>Orden de aparición<input name="sort_order" type="number" required min="0" max="999" value="<?= $h($values['sort_order']??0) ?>"></label><?php endif; ?>
<label>Disponibilidad<select name="active"><option value="1" <?= (string)($values['active']??1)==='1'?'selected':'' ?>>Activa</option><option value="0" <?= (string)($values['active']??1)==='0'?'selected':'' ?>>Inactiva</option></select></label></div>
<div class="restaurant-actions"><a class="button" href="configuracion.php?section=<?= $h($page['section']) ?>">Volver</a><button class="button button-primary" type="submit">Guardar <?= $isTable?'mesa':'área' ?></button></div></form>
<?php else: $rows=$isTable?$page['tables']:$page['areas']; ?>
<section class="restaurant-panel restaurant-configuration-list">
    <div class="restaurant-section-heading">
        <div><h2><?= $isTable?'Mesas registradas':'Áreas registradas' ?></h2><p class="restaurant-list-caption"><?= count($rows) ?> <?= $isTable?'mesas':'áreas' ?> · Selecciona un nombre para editar.</p></div>
        <a class="button button-primary" href="configuracion.php?section=<?= $h($page['section']) ?>&amp;new=1"><span aria-hidden="true">＋</span> Nueva <?= $isTable?'mesa':'área' ?></a>
    </div>
    <?php if(!$rows): ?>
        <div class="restaurant-empty"><div class="restaurant-empty-symbol" aria-hidden="true">▦</div><h3><?= $isTable?'Todavía no hay mesas':'Crea tu primera área' ?></h3><p><?= $isTable?'Agrega una mesa y asígnala a un área para comenzar.':'Agrupa tus mesas en espacios como Salón principal, Terraza o Barra.' ?></p></div>
    <?php else: ?>
        <div class="contact-table-wrap"><table class="contact-table">
            <thead><tr><th scope="col"><?= $isTable?'Mesa':'Área' ?></th><?php if($isTable): ?><th scope="col">Área</th><th scope="col">Capacidad</th><?php else: ?><th scope="col">Orden</th><?php endif; ?><th scope="col">Estado</th></tr></thead>
            <tbody><?php foreach($rows as $row): ?><tr>
                <td><a class="contact-name" href="configuracion.php?section=<?= $h($page['section']) ?>&amp;id=<?= (int)$row['id'] ?>"><?= $h($row['name']) ?></a><?php if($isTable&&!empty($row['location_label'])): ?><small><?= $h($row['location_label']) ?></small><?php endif; ?></td>
                <?php if($isTable): ?><td><?= $h($row['area_name']) ?></td><td><?= (int)$row['capacity'] ?> personas</td><?php else: ?><td><?= (int)$row['sort_order'] ?></td><?php endif; ?>
                <td><span class="restaurant-state restaurant-state--<?= $row['active']?'active':'inactive' ?>"><?= $row['active']?'Activa':'Inactiva' ?></span></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php elseif($page['view']==='table'): $table=$page['table']; ?>
<div class="restaurant-table-layout <?= $page['occupied']?'restaurant-table-layout--single':'' ?>">
<section class="restaurant-panel restaurant-table-sheet"><div><span class="restaurant-state"><?= $h($page['occupied']?'Ocupada':$stateNames[$table['service_state']]) ?></span><h2><?= $h($table['name']) ?></h2><p><?= (int)$table['capacity'] ?> personas · <?= $h($table['location_label']?:'Sin referencia de ubicación') ?></p></div>
<?php if($page['occupied']): ?><a class="button button-primary" href="cuenta.php?id=<?= (int)$page['occupied'] ?>">Ver cuenta</a>
<?php elseif($table['service_state']==='free'&&$table['active']): ?><a class="button button-primary" href="cuenta.php?new=1&amp;preview=1&amp;table_id=<?= (int)$table['id'] ?>">Ver productos</a><?php endif; ?></section>
<?php if(!$page['occupied']): ?><form method="post" class="restaurant-panel restaurant-form"><?php $formToken(); ?><input type="hidden" name="action" value="change_table_service"><input type="hidden" name="version" value="<?= (int)$table['version'] ?>"><h2>Preparación de la mesa</h2><div class="restaurant-fields"><label>Estado<select name="service_state"><?php foreach(['free','reserved','cleaning'] as $state): ?><option value="<?= $h($state) ?>" <?= $table['service_state']===$state?'selected':'' ?>><?= $h($stateNames[$state]) ?></option><?php endforeach; ?></select></label></div><button type="submit" class="button button-primary">Actualizar estado</button></form><?php endif; ?>
</div>
<?php elseif($page['view']==='preview'): ?>
<?php require __DIR__.'/pos.php'; ?>
<?php elseif($page['view']==='account' && isset($_GET['new'])): $table=$page['table'];$values=$_SERVER['REQUEST_METHOD']==='POST'?$_POST:[]; ?>
<form method="post" class="restaurant-panel restaurant-form"><?php $formToken();$requestKey(); ?><input type="hidden" name="action" value="save_account"><input type="hidden" name="table_id" value="<?= (int)$table['id'] ?>"><input type="hidden" name="table_version" value="<?= $h($values['table_version']??$table['version']) ?>"><div class="restaurant-section-heading"><h2><?= $h($table['name']) ?></h2><span>Hasta <?= (int)$table['capacity'] ?> personas</span></div><div class="restaurant-fields"><?php if(!empty($page['waiterContacts'])): ?><label>Mesero<select name="waiter_contact_id"><option value="">Sin mesero</option><?php foreach($page['waiterContacts'] as $contact): ?><option value="<?= (int)$contact['id'] ?>" <?= (int)($values['waiter_contact_id']??$page['ownWaiterContact']??0)===(int)$contact['id']?'selected':'' ?>><?= $h($contact['name']) ?></option><?php endforeach; ?></select></label><?php endif; ?><label>Usuario responsable<select name="waiter_id" required><?php foreach($page['waiters'] as $waiter): ?><option value="<?= (int)$waiter['id'] ?>" <?= (int)($values['waiter_id']??permissionUser()['id'])===(int)$waiter['id']?'selected':'' ?>><?= $h($waiter['name']) ?></option><?php endforeach; ?></select></label><label>Comensales<input type="number" name="guests" min="1" max="<?= (int)$table['capacity'] ?>" required value="<?= $h($values['guests']??1) ?>"></label><label class="restaurant-field-wide">Notas de atención<textarea name="notes" maxlength="500" rows="3" placeholder="Información para el equipo de atención"><?= $h($values['notes']??'') ?></textarea></label></div><div class="restaurant-actions"><a class="button" href="index.php">Volver al salón</a><button class="button button-primary" type="submit">Abrir cuenta</button></div></form>
<?php elseif($page['view']==='account' && isset($page['record'])): $account=$page['record'];$current=array_values(array_filter($page['assignments'],static fn($s)=>!$s['released_at'])); ?>
<?php require __DIR__.'/table-options.php'; ?>
<?php if($page['posReady']??false)require __DIR__.'/pos.php'; ?>
<?php elseif($page['view']==='accounts'): ?>
<section class="restaurant-panel"><div class="restaurant-section-heading"><h2>Atenciones recientes</h2><span>Hasta 200 cuentas · más recientes primero</span></div><div class="restaurant-tabs"><button type="button" data-restaurant-account-filter="open" class="is-active">Abiertas</button><button type="button" data-restaurant-account-filter="all">Todas</button></div><div class="restaurant-list"><?php foreach($page['accounts'] as $account): ?><a class="restaurant-list-row" href="cuenta.php?id=<?= (int)$account['id'] ?>" data-restaurant-account-state="<?= $h($account['status']) ?>"><span><strong><?= $h($account['name']) ?></strong><small><?= $h($account['waiter_name'].' · '.$account['opened_at']) ?></small></span><span class="restaurant-state"><?= $h($stateNames[$account['status']]) ?></span><span aria-hidden="true">→</span></a><?php endforeach; ?></div><p data-restaurant-no-accounts class="restaurant-empty" <?= $page['accounts']?'hidden':'' ?>>No hay cuentas para mostrar.</p></section>
<?php endif; ?>
</div>
