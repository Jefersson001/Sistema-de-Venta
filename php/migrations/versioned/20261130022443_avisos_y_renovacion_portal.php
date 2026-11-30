<?php
declare(strict_types=1);

return static function (PDO $db): void {
    // Global portal conversation metadata, not an operational company table.
    foreach(['recipient_side'=>'VARCHAR(6)','notice_kind'=>'VARCHAR(30)','notice_key'=>'VARCHAR(120)'] as $column=>$type){
        if(!$db->query("SHOW COLUMNS FROM commercial_chat_messages LIKE '$column'")->fetch())
            $db->exec("ALTER TABLE commercial_chat_messages ADD COLUMN `$column` $type NULL");
    }
    if(!$db->query("SHOW INDEX FROM commercial_chat_messages WHERE Key_name='commercial_workflow_notice'")->fetch())
        $db->exec('ALTER TABLE commercial_chat_messages ADD UNIQUE KEY commercial_workflow_notice(request_id,notice_key)');
};
