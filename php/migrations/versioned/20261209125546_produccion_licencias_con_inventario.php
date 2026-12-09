<?php
declare(strict_types=1);

/**
 * Producción depende de Inventario: toda licencia (interna, demo o comercial) que ya
 * incluye Inventario recibe también Producción. El dueño de la plataforma puede quitarlo
 * después desde la licencia. Solo agrega un módulo a la lista; no cambia permisos.
 */
return static function (PDO $db): void {
    if(!$db->query("SHOW TABLES LIKE 'platform_licenses'")->fetch())return;
    $update=$db->prepare('UPDATE platform_licenses SET modules_json=? WHERE organization_id=?');
    foreach($db->query('SELECT organization_id,modules_json FROM platform_licenses')->fetchAll() as $license){
        $modules=json_decode((string)$license['modules_json'],true);
        if(!is_array($modules)||!in_array('inventario',$modules,true)||in_array('produccion',$modules,true))continue;
        $modules[]='produccion';
        $update->execute([json_encode(array_values($modules),JSON_THROW_ON_ERROR),$license['organization_id']]);
    }
};
