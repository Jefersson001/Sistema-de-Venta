<?php
// Runs against the isolated integration database; no SMTP transport is invoked.
$profilesBefore=$db->query('SELECT * FROM commercial_mail_profiles ORDER BY id')->fetchAll();$profilesMigration($db);$profilesMigration($db);
portalCheck($profilesBefore===$db->query('SELECT * FROM commercial_mail_profiles ORDER BY id')->fetchAll(),'Profile migration modified existing configuration.');
$first=commercialPlatformMail($db,true,(int)$profilesBefore[0]['id']);
$values=['id'=>0,'version'=>0,'name'=>'Secondary mail QA','enabled'=>'','smtp_host'=>'smtp.example.invalid','smtp_port'=>'587','encryption'=>'starttls','smtp_user'=>'qa@example.test','from_email'=>'qa@example.test','from_name'=>'Equipo QA','public_url'=>'https://portal.example.test','smtp_password'=>'QA-app-secret'];
$secondId=commercialMailSave($db,$values);$second=commercialPlatformMail($db,true,$secondId);
portalCheck((int)$second['enabled']===0&&$second['name']==='Secondary mail QA'&&$second['has_password'],'New inactive mail configuration lost its fields.');
portalCheck(commercialPlatformMail($db)['enabled']===0,'Inactive profile was used as sender.');
$values['id']=$secondId;$values['version']=$second['version'];$values['enabled']='1';$values['smtp_password']='';commercialMailSave($db,$values);
portalCheck((int)commercialPlatformMail($db)['id']===$secondId,'Activated profile not used by delivery.');
portalCheck(commercialDecrypt(commercialPlatformMail($db,true)['password_cipher'])==='QA-app-secret','Activation lost stored credential.');
$activateFirst=array_replace($values,['id'=>$first['id'],'name'=>$first['name'],'version'=>$first['version'],'smtp_password'=>'First-QA-secret']);commercialMailSave($db,$activateFirst);
portalCheck((int)commercialPlatformMail($db)['id']===(int)$first['id'],'Could not switch active sender.');
portalCheck((int)$db->query('SELECT COUNT(*) FROM commercial_mail_profiles WHERE enabled<>0')->fetchColumn()===1,'More than one mail profile is active.');
portalCheck((int)commercialPlatformMail($db,false,$secondId)['enabled']===0,'Previous sender not disabled.');
try{$db->prepare('UPDATE commercial_mail_profiles SET enabled=1 WHERE id=?')->execute([$secondId]);throw new RuntimeException('Database allowed two active profiles.');}catch(PDOException $ex){portalCheck((int)($ex->errorInfo[1]??0)===1062,'Unique active guard returned unexpected database error.');}
try{commercialMailSave($db,$values);throw new RuntimeException('Stale configuration save accepted.');}catch(InvalidArgumentException $ex){portalCheck($ex->getCode()===409,'Activation did not invalidate stale form.');}
// Concurrent activation must serialize on the stable platform lock.
$profiles=$db->query('SELECT id,version FROM commercial_mail_profiles WHERE id IN ('.(int)$first['id'].','.$secondId.') ORDER BY id')->fetchAll();
$worker='putenv("NEXO_DATABASE_NAME=".$argv[1]);require $argv[2];$db=createDatabaseConnection(true);try{commercialMailSave($db,json_decode($argv[3],true));echo "saved";}catch(InvalidArgumentException $e){echo "conflict:".$e->getCode();}';
$workers=[];
foreach($profiles as $profile){$data=array_replace($values,['id'=>$profile['id'],'version'=>$profile['version'],'enabled'=>'1','smtp_password'=>'Concurrent-QA-secret']);$pipes=[];$process=proc_open([PHP_BINARY,'-r',$worker,$server['database'],dirname(__DIR__).'/php/commercial-account-services.php',json_encode($data)],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),null,['bypass_shell'=>true]);portalCheck(is_resource($process),'Could not start activation test.');fclose($pipes[0]);$workers[]=[$process,$pipes];}
foreach($workers as [$process,$pipes]){$output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);portalCheck(proc_close($process)===0&&in_array($output,['saved','conflict:409'],true),'Concurrent activation failed: '.$error);}
portalCheck((int)$db->query('SELECT COUNT(*) FROM commercial_mail_profiles WHERE enabled<>0')->fetchColumn()===1,'Concurrent saves left multiple active profiles.');
// Both sections open lists, with independent record forms and owner checks.
[, $mailList]=authTestRequest($server,'/administracion-portal.php?section=correo',$cookies['admin']);portalCheck(str_contains($mailList,'Secondary mail QA')&&!str_contains($mailList,'name="smtp_host"')&&!str_contains($mailList,'management-tabs'),'Mail list contains tabs or embedded editor.');
[, $mailForm]=authTestRequest($server,'/administracion-portal.php?section=correo&id='.$secondId,$cookies['admin']);portalCheck(str_contains($mailForm,'name="smtp_host"')&&!str_contains($mailForm,'QA-app-secret'),'Mail form missing or secret exposed.');
portalCheck(authTestRequest($server,'/administracion-portal.php?section=correo&id=999999999',$cookies['admin'])[0]===404,'Missing mail profile returned a form.');
portalCheck(authTestRequest($server,'/administracion-portal.php?section=correo&id='.$secondId,$cookies['admin'],array_replace($values,['id'=>$first['id'],'csrf'=>authTestToken($mailForm),'action'=>'save_mail']))[0]===403,'Mail form allowed mismatched request id.');
[, $newAdminForm]=authTestRequest($server,'/administracion-portal.php?section=usuarios&new=1',$cookies['admin']);
$create=['id'=>'0','action'=>'create_admin','name'=>'List Form Admin QA','email'=>'list-form-admin@example.test','password'=>'Admin-List-QA-7291','password_confirmation'=>'Admin-List-QA-7291','csrf'=>authTestToken($newAdminForm)];
portalCheck(authTestRequest($server,'/administracion-portal.php?section=usuarios&new=1',$cookies['admin'],$create)[0]===303,'Could not create admin through separate form.');
$row=$db->query("SELECT * FROM commercial_admin_accounts WHERE email='list-form-admin@example.test'")->fetch();
[, $editForm]=authTestRequest($server,'/administracion-portal.php?section=usuarios&id='.$row['id'],$cookies['admin']);
$edit=['id'=>$row['id'],'action'=>'save_admin','name'=>'Edited Admin QA','email'=>$row['email'],'version'=>$row['auth_version'],'csrf'=>authTestToken($editForm)];
portalCheck(authTestRequest($server,'/administracion-portal.php?section=usuarios&id='.$row['id'],$cookies['admin'],$edit)[0]===303,'Could not edit administrator.');
portalCheck((int)$db->query('SELECT active FROM commercial_admin_accounts WHERE id='.(int)$row['id'])->fetchColumn()===1,'Editing administrator without an active field changed its status.');
$db->prepare('DELETE FROM commercial_admin_accounts WHERE id=?')->execute([$row['id']]);
$db->exec('UPDATE commercial_mail_profiles SET enabled=0');$db->exec('UPDATE commercial_platform_settings SET enabled=0');
echo "PASS: separate lists/forms, stored credentials, single active mail sender, concurrent activation and repeat profile migration.\n";
