<?php
declare(strict_types=1);

return static function (PDO $db): void {
    if(!$db->query("SHOW TABLES LIKE 'commercial_demo_activations'")->fetch())
        throw new RuntimeException('Primero debe existir la tabla de activaciones comerciales.');

    $columns=$db->query('SHOW COLUMNS FROM commercial_demo_activations')->fetchAll(PDO::FETCH_ASSOC);
    $byName=[];foreach($columns as $column)$byName[$column['Field']]=$column;
    if(!isset($byName['activated_by_portal_account_id']))
        $db->exec('ALTER TABLE commercial_demo_activations ADD COLUMN activated_by_portal_account_id BIGINT UNSIGNED NULL AFTER activated_by');
    if(($byName['activated_by']['Null']??null)==='NO')
        $db->exec('ALTER TABLE commercial_demo_activations MODIFY COLUMN activated_by BIGINT UNSIGNED NULL');

    $constraint=$db->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='commercial_demo_activations'
        AND CONSTRAINT_NAME='demo_activation_portal_actor'");
    $constraint->execute();
    if(!(int)$constraint->fetchColumn())
        $db->exec('ALTER TABLE commercial_demo_activations ADD CONSTRAINT demo_activation_portal_actor
            FOREIGN KEY(activated_by_portal_account_id) REFERENCES commercial_portal_accounts(id)');
};
