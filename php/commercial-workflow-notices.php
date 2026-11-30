<?php
declare(strict_types=1);

function commercialWorkflowNotice(PDO $db,int $request,string $recipient,string $kind,string $key,string $body): int
{
    if(!in_array($recipient,['client','admin'],true))throw new LogicException('Destinatario de aviso no válido.');
    $q=$db->prepare("INSERT IGNORE INTO commercial_chat_messages(request_id,sender_type,sender_id,sender_name,body,recipient_side,notice_kind,notice_key,created_at) VALUES(?,'system',0,'Konta',?,?,?,?,?)");
    $q->execute([$request,$body,$recipient,$kind,$key,commercialNow()]);
    $q=$db->prepare('SELECT id FROM commercial_chat_messages WHERE request_id=? AND notice_key=?');$q->execute([$request,$key]);return (int)$q->fetchColumn();
}
