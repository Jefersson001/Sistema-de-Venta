<?php
declare(strict_types=1);

return static function (PDO $db): void {
    require_once dirname(__DIR__,2).'/access-schema.php';
    foreach(['supplier_reference'=>'VARCHAR(160) NOT NULL DEFAULT \'\'','expected_date'=>'DATE NULL','buyer_id'=>'INT UNSIGNED NULL','notes'=>'TEXT NULL'] as $column=>$definition){
        if(!$db->query("SHOW COLUMNS FROM purchase_orders LIKE '$column'")->fetch())$db->exec("ALTER TABLE purchase_orders ADD COLUMN `$column` $definition");
    }
    foreach(['company_mail_settings','company_whatsapp_settings'] as $table){
        foreach(['purchase','receipt'] as $kind){$column='message_template_'.$kind;
            if(!$db->query("SHOW COLUMNS FROM `$table` LIKE '$column'")->fetch())$db->exec("ALTER TABLE `$table` ADD COLUMN `$column` TEXT NULL");
        }
    }
    syncAccessPermissionCatalog($db);
    $db->exec("INSERT IGNORE INTO access_group_permissions(group_id,permission_code,record_scope) SELECT id,'inventario.receipts.send','all' FROM access_groups WHERE system_key='administrator'");
};
