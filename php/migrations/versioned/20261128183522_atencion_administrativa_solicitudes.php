<?php
declare(strict_types=1);

return static function (PDO $db): void {
    $columns=$db->query('SHOW COLUMNS FROM commercial_demo_requests')->fetchAll(PDO::FETCH_COLUMN);
    if(!in_array('last_admin_activity',$columns,true))$db->exec('ALTER TABLE commercial_demo_requests ADD COLUMN last_admin_activity DATETIME NULL');
    // Global commercial requests: not operational company-owned tables.
    $db->exec('UPDATE commercial_demo_requests SET last_admin_activity=updated_at WHERE last_admin_activity IS NULL AND updated_by_commercial_admin IS NOT NULL');
    // Implementar cambios idempotentes: MySQL puede haber confirmado DDL antes de un fallo.
    // Para nuevas tablas de empresa, terminar con registerCompanyTable($db, 'nombre_tabla').
    // Una vez aplicada, conservar esta migración sin editarla; agregar otra para cambios nuevos.
};
