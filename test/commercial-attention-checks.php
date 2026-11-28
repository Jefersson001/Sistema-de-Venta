<?php
$attentionId=commercialSaveDemo($db,array_replace($legacy,['full_name'=>'Attention fixture QA','business_name'=>'Attention fixture QA']),bin2hex(random_bytes(32)),'attention-fixture',(int)$fixture['id']);
$db->prepare('UPDATE commercial_demo_requests SET created_at=?,updated_at=?,last_admin_activity=NULL WHERE id=?')->execute(['2001-01-01 12:00:00','2001-01-01 12:00:00',$attentionId]);
[, $staleList]=authTestRequest($server,'/solicitudes-demo.php?attention=stale',$cookies['admin']);portalCheck(str_contains($staleList,'Attention fixture QA'),'Old unattended request missing from stale filter.');
$q=$db->prepare('SELECT id,name FROM commercial_admin_accounts WHERE id=?');$q->execute([$commercialAdmin]);$attentionActor=$q->fetch();
commercialChatSend($db,$attentionId,'admin',$attentionActor,['client_key'=>bin2hex(random_bytes(16)),'message'=>'This request was attended today.']);
[, $attendedList]=authTestRequest($server,'/solicitudes-demo.php?attention=stale',$cookies['admin']);portalCheck(!str_contains($attendedList,'Attention fixture QA'),'Reply did not clear stale attention filter.');
$before=$db->query('SELECT last_admin_activity FROM commercial_demo_requests WHERE id='.$attentionId)->fetchColumn();
commercialChatSend($db,$attentionId,'client',['id'=>(int)$fixture['id'],'full_name'=>'Recovery client QA'],['client_key'=>bin2hex(random_bytes(16)),'message'=>'Client activity must not replace administrative attention.']);
portalCheck($before===$db->query('SELECT last_admin_activity FROM commercial_demo_requests WHERE id='.$attentionId)->fetchColumn(),'General activity changed administrative attention.');
$snapshot=$db->query('SELECT * FROM commercial_demo_requests WHERE id='.$attentionId)->fetch();$attentionMigration($db);$attentionMigration($db);portalCheck($snapshot===$db->query('SELECT * FROM commercial_demo_requests WHERE id='.$attentionId)->fetch(),'Attention migration repeat changed attended data.');
portalCheck(authTestRequest($server,'/estado-solicitud-demo.php?side=client&request='.$lead['id'],$cookies['guest'])[0]===401,'Guest read live request state.');
portalCheck(authTestRequest($server,'/estado-solicitud-demo.php?side=client&request='.$lead['id'],$cookies['two'])[0]===404,'Client read another owner live state.');
[$stateCode,$stateJson]=authTestRequest($server,'/estado-solicitud-demo.php?side=client&request='.$lead['id'],$cookies['one']);$state=json_decode($stateJson,true);
portalCheck($stateCode===200&&isset($state['phases'],$state['version'])&&!str_contains($stateJson,'PRIVATE-NOTE')&&!str_contains($stateJson,'SECRET-ADMIN-ONLY'),'Live state leaked internal data or failed.');
$db->exec('DELETE FROM commercial_chat_messages WHERE request_id='.$attentionId);$db->exec('DELETE FROM commercial_demo_events WHERE request_id='.$attentionId);$db->exec('DELETE FROM commercial_demo_requests WHERE id='.$attentionId);
echo "PASS: administrative attention versus request age, migration repeat and owner-scoped live state.\n";
