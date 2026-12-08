<?php
declare(strict_types=1);

/**
 * Mesero como tipo de contacto y como responsable de la cuenta del restaurante.
 * - Agrega el tipo de contacto «Mesero» (clave waiter), compartido por todas las empresas.
 * - Agrega restaurant_accounts.waiter_contact_id (opcional). Las cuentas existentes quedan sin
 *   mesero de contactos y siguen mostrando al usuario que las abrió.
 * Solo agrega datos y columnas: el código anterior sigue funcionando.
 */
return static function (PDO $db): void {
    require_once dirname(__DIR__,2).'/company-schema.php';
    if(!$db->query("SELECT 1 FROM contact_types WHERE system_key='waiter'")->fetch()){
        $existing=$db->query("SELECT id,system_key FROM contact_types WHERE name='Mesero'")->fetch();
        if($existing&&$existing['system_key']===null)$db->prepare("UPDATE contact_types SET system_key='waiter' WHERE id=?")->execute([$existing['id']]);
        else $db->exec("INSERT INTO contact_types(name,system_key) VALUES('".($existing?'Mesero de restaurante':'Mesero')."','waiter')");
    }
    if(!$db->query("SHOW TABLES LIKE 'restaurant_accounts'")->fetch())return;
    if(!$db->query("SHOW COLUMNS FROM restaurant_accounts LIKE 'waiter_contact_id'")->fetch())
        $db->exec('ALTER TABLE restaurant_accounts ADD waiter_contact_id INT UNSIGNED NULL AFTER waiter_id');
    $fk=$db->query("SELECT 1 FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='restaurant_accounts' AND COLUMN_NAME='waiter_contact_id' AND REFERENCED_TABLE_NAME='contacts'")->fetch();
    if(!$fk)$db->exec('ALTER TABLE restaurant_accounts ADD CONSTRAINT restaurant_account_waiter_contact FOREIGN KEY(waiter_contact_id) REFERENCES contacts(id)');
    // Refresh the company triggers so the new relation must belong to the same company.
    registerCompanyTable($db,'restaurant_accounts');
};
