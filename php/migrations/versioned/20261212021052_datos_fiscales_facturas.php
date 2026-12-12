<?php
declare(strict_types=1);

/**
 * Datos fiscales de facturas (Fase 2 de Reportes).
 * - accounting_invoices.control_number: número de control de facturas y notas de crédito de clientes,
 *   asignado al registrar el documento (único por empresa).
 * - accounting_invoices.supplier_invoice_number / supplier_control_number / supplier_invoice_date:
 *   datos de la factura recibida del proveedor.
 * - accounting_fiscal_settings: serie y próximo número de control por empresa.
 * Solo agrega columnas y una tabla: el código anterior las ignora. No inventa números para documentos ya registrados.
 */
return static function (PDO $db): void {
    require_once dirname(__DIR__,2).'/company-schema.php';
    if(!$db->query("SHOW TABLES LIKE 'accounting_invoices'")->fetch())return;
    $columns=[
        'control_number'=>'VARCHAR(30) NULL',
        'supplier_invoice_number'=>'VARCHAR(40) NULL',
        'supplier_control_number'=>'VARCHAR(40) NULL',
        'supplier_invoice_date'=>'DATE NULL',
    ];
    foreach($columns as $name=>$definition)
        if(!$db->query("SHOW COLUMNS FROM accounting_invoices LIKE '$name'")->fetch())$db->exec("ALTER TABLE accounting_invoices ADD $name $definition");
    if(!$db->query("SHOW INDEX FROM accounting_invoices WHERE Key_name='invoice_control_number'")->fetch())
        $db->exec('ALTER TABLE accounting_invoices ADD UNIQUE KEY invoice_control_number(company_id,control_number)');
    if(!$db->query("SHOW INDEX FROM accounting_invoices WHERE Key_name='invoice_supplier_number'")->fetch())
        $db->exec('ALTER TABLE accounting_invoices ADD INDEX invoice_supplier_number(contact_id,supplier_invoice_number)');
    $db->exec("CREATE TABLE IF NOT EXISTS accounting_fiscal_settings (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        control_prefix VARCHAR(10) NOT NULL DEFAULT '00-',
        control_next BIGINT UNSIGNED NOT NULL DEFAULT 1,
        control_digits TINYINT UNSIGNED NOT NULL DEFAULT 8,
        version INT UNSIGNED NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    registerCompanyTable($db,'accounting_fiscal_settings');
    if(!$db->query("SHOW INDEX FROM accounting_fiscal_settings WHERE Key_name='one_fiscal_setting_per_company'")->fetch())
        $db->exec('ALTER TABLE accounting_fiscal_settings ADD UNIQUE KEY one_fiscal_setting_per_company(company_id)');
};
