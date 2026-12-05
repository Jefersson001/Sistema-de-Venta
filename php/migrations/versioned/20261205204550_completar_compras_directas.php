<?php
declare(strict_types=1);

return static function (PDO $db): void {
    require_once dirname(__DIR__,2).'/company-schema.php';
    require_once dirname(__DIR__,2).'/access-schema.php';
    $db->exec("CREATE TABLE IF NOT EXISTS direct_purchase_actions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        checkout_id INT UNSIGNED NOT NULL,action_kind VARCHAR(16) NOT NULL,
        request_key CHAR(64) NOT NULL UNIQUE,payload_hash CHAR(64) NOT NULL,
        payment_id INT UNSIGNED NULL,operation_id INT UNSIGNED NULL,credit_id INT UNSIGNED NULL,
        reason VARCHAR(255) NOT NULL DEFAULT '',
        FOREIGN KEY(checkout_id) REFERENCES direct_purchase_checkouts(id),
        FOREIGN KEY(payment_id) REFERENCES accounting_payments(id),
        FOREIGN KEY(operation_id) REFERENCES inventory_operations(id),
        FOREIGN KEY(credit_id) REFERENCES accounting_invoices(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    registerCompanyTable($db,'direct_purchase_actions');
    syncAccessPermissionCatalog($db);
    $grant=$db->prepare('INSERT IGNORE INTO access_group_permissions(group_id,permission_code,record_scope) VALUES(?,?,?)');
    foreach($db->query("SELECT id FROM access_groups WHERE system_key IN ('administrator','purchases')")->fetchAll(PDO::FETCH_COLUMN) as $group)
        foreach(['register_payment','return'] as $action)$grant->execute([$group,'compra_directa.purchases.'.$action,'all']);
};
