<?php
require_once dirname(__DIR__).'/php/commercial-account-services.php';
// All fixtures belong to the isolated database created by commercial-portal.php.
$beforeRequests=$db->query('SELECT full_name,business_name,email,phone FROM commercial_demo_requests WHERE id='.(int)$lead['id'])->fetch();
$profile=['csrf'=>authTestToken($chatPage),'action'=>'profile','full_name'=>'Prospect QA Updated','business_name'=>'Updated business','phone'=>'04125550000','profile_version'=>$account['profile_version']];
portalCheck(authTestRequest($server,'/portal-demo.php?section=cuenta',$cookies['one'],array_replace($profile,['csrf'=>'bad']))[0]===403,'Profile missing CSRF.');
portalCheck(authTestRequest($server,'/portal-demo.php?section=cuenta',$cookies['one'],array_replace($profile,['phone'=>'letters']))[0]===422,'Invalid phone accepted.');
portalCheck(authTestRequest($server,'/portal-demo.php?section=cuenta',$cookies['one'],$profile)[0]===303,'Profile update failed.');
portalCheck(authTestRequest($server,'/portal-demo.php?section=cuenta',$cookies['one'],$profile)[0]===409,'Stale profile write accepted.');
portalCheck($beforeRequests===$db->query('SELECT full_name,business_name,email,phone FROM commercial_demo_requests WHERE id='.(int)$lead['id'])->fetch(),'Profile changed historical request contact.');
portalCheck(authTestRequest($server,'/administracion-portal.php',$cookies['one'])[0]===303,'Client reached portal settings.');
portalCheck(authTestRequest($server,'/administracion-portal.php',$cookies['erpadmin'])[0]===303,'ERP admin reached portal settings.');
[$code,$settingsPage]=authTestRequest($server,'/administracion-portal.php',$cookies['admin']);portalCheck($code===200&&str_contains($settingsPage,'Configuraciones de correo del portal')&&!str_contains($settingsPage,'management-tabs'),'Commercial mail settings unavailable.');
portalCheck(authTestRequest($server,'/administracion-portal.php',$cookies['admin'],['csrf'=>'bad','action'=>'save_mail'])[0]===403,'Mail settings missing CSRF.');
$adminCount=(int)$db->query('SELECT COUNT(*) FROM commercial_admin_accounts')->fetchColumn();
commercialManageAdmin($db,$commercialAdmin,['action'=>'create_admin','name'=>'Recovery QA','email'=>'recover-admin@example.test','password'=>'Recovery-QA-Password-7291','password_confirmation'=>'Recovery-QA-Password-7291']);
$extraAdmin=$db->query("SELECT * FROM commercial_admin_accounts WHERE email='recover-admin@example.test'")->fetch();
try{commercialManageAdmin($db,$commercialAdmin,['action'=>'toggle_admin','id'=>$commercialAdmin,'version'=>1]);throw new RuntimeException('Self disable accepted.');}catch(InvalidArgumentException $ex){}
commercialManageAdmin($db,$commercialAdmin,['action'=>'toggle_admin','id'=>$extraAdmin['id'],'version'=>$extraAdmin['auth_version']]);
portalCheck((int)$db->query('SELECT active FROM commercial_admin_accounts WHERE id='.(int)$extraAdmin['id'])->fetchColumn()===0,'Admin disable failed.');
commercialManageAdmin($db,$commercialAdmin,['action'=>'toggle_admin','id'=>$extraAdmin['id'],'version'=>(int)$extraAdmin['auth_version']+1]);
// Recovery never discloses whether an email is registered; disabled mail is a no-op.
[, $forgot]=authTestRequest($server,'/recuperar-acceso.php?side=client',$cookies['guest']);
portalCheck(authTestRequest($server,'/recuperar-acceso.php?side=client',$cookies['guest'],['csrf'=>'bad','action'=>'forgot','email'=>'missing@example.test'])[0]===403,'Recovery missing CSRF.');
$recoverPost=['csrf'=>authTestToken($forgot),'action'=>'forgot','email'=>'missing@example.test'];
[, $unknown]=authTestRequest($server,'/recuperar-acceso.php?side=client',$cookies['guest'],$recoverPost);
[, $known]=authTestRequest($server,'/recuperar-acceso.php?side=client',$cookies['guest'],array_replace($recoverPost,['email'=>$account['email']]));
portalCheck(str_contains($unknown,'Si el correo corresponde')&&str_contains($known,'Si el correo corresponde'),'Recovery enumerates accounts.');
$fixture=commercialPortalRegister($db,['full_name'=>'Recovery client','business_name'=>'Recovery fixture','phone'=>'04125550111','email'=>'recover-client@example.test','password'=>'Recovery-QA-Password-7291','password_confirmation'=>'Recovery-QA-Password-7291','consent'=>'1'],'reset-fixture');
$settings=commercialPlatformMail($db,false,(int)$db->query('SELECT id FROM commercial_mail_profiles ORDER BY id LIMIT 1')->fetchColumn());
$mail=['id'=>$settings['id'],'version'=>$settings['version'],'enabled'=>'1','smtp_host'=>'smtp.example.invalid','smtp_port'=>'587','encryption'=>'starttls','smtp_user'=>'mail@example.test','smtp_password'=>'App-password-QA','from_email'=>'mail@example.test','from_name'=>'Equipo QA','public_url'=>'https://portal.example.test'];
commercialMailSave($db,$mail);$secret=commercialPlatformMail($db,true);portalCheck($secret['password_cipher']!=='App-password-QA'&&commercialDecrypt($secret['password_cipher'])==='App-password-QA','SMTP password not encrypted.');
foreach(['client'=>'recover-client@example.test','admin'=>'recover-admin@example.test'] as $side=>$email){
    commercialRequestReset($db,$side,$email,'reset-'.$side);
    $job=$db->query('SELECT * FROM commercial_mail_outbox ORDER BY id DESC LIMIT 1')->fetch();$body=commercialDecrypt($job['body_cipher']);preg_match('/token=([a-f0-9]{64})/',$body,$match);portalCheck(isset($match[1]),'Recovery mail missing token.');$hash=hash('sha256',$match[1]);
    portalCheck(!str_contains($job['body_cipher'],$match[1])&&commercialResetValid($db,$side,$hash),'Recovery token storage invalid.');
    portalCheck(!commercialResetValid($db,$side==='client'?'admin':'client',$hash),'Recovery token crossed roles.');
    $new=['password'=>'Changed-Recovery-QA-7291','password_confirmation'=>'Changed-Recovery-QA-7291'];if($side==='client'){
        $route='/recuperar-acceso.php?side=client';portalCheck(authTestRequest($server,$route.'&token='.$match[1],$cookies['guest'])[0]===303,'Recovery token did not clean the URL.');
        [, $resetForm]=authTestRequest($server,$route.'&restablecer=1',$cookies['guest']);
        portalCheck(authTestRequest($server,$route.'&restablecer=1',$cookies['guest'],array_merge($new,['action'=>'reset','csrf'=>'bad']))[0]===403,'Reset missing CSRF.');
        [$resetCode,$resetPage]=authTestRequest($server,$route.'&restablecer=1',$cookies['guest'],array_merge($new,['action'=>'reset','csrf'=>authTestToken($resetForm)]));
        portalCheck($resetCode===200&&str_contains($resetPage,'Contraseña actualizada'),'Reset form did not change the password.');
    }else commercialConsumeReset($db,$side,$hash,$new);
    portalCheck(!commercialResetValid($db,$side,$hash),'Used recovery token still valid.');
    try{commercialConsumeReset($db,$side,$hash,$new);throw new RuntimeException('Recovery token reused.');}catch(InvalidArgumentException $ex){}
    commercialRequestReset($db,$side,$email,'reset-expiry-'.$side);$newHash=$db->query("SELECT token_hash FROM commercial_password_resets WHERE account_type=".$db->quote($side).' AND used_at IS NULL ORDER BY expires_at DESC LIMIT 1')->fetchColumn();
    $db->prepare('UPDATE commercial_password_resets SET expires_at=? WHERE token_hash=?')->execute(['2000-01-01 00:00:00',$newHash]);portalCheck(!commercialResetValid($db,$side,$newHash),'Expired recovery token accepted.');
}
// Both decision paths must enqueue mail when platform SMTP is enabled.
$decisionData=array_replace($legacy,['email'=>'recover-client@example.test','full_name'=>'Recovery client']);$decisionId=commercialSaveDemo($db,$decisionData,bin2hex(random_bytes(32)),'decision-mail-fixture',(int)$fixture['id']);
$decisionVersion=(int)$db->query('SELECT version FROM commercial_demo_requests WHERE id='.$decisionId)->fetchColumn();commercialUpdateDemo($db,['id'=>$decisionId,'version'=>$decisionVersion,'status'=>'approved'],$commercialAdmin);
commercialUpdateDemo($db,['id'=>$decisionId,'version'=>$decisionVersion+1,'status'=>'rejected','rejection_reason'=>'QA reason for rejection'],$commercialAdmin);
$decisionJobs=$db->query("SELECT subject,body_cipher FROM commercial_mail_outbox WHERE dedupe_key LIKE 'demo:".$decisionId.":%' ORDER BY id")->fetchAll();portalCheck(count($decisionJobs)===3&&str_contains($decisionJobs[1]['subject'],'Aprobada')&&str_contains($decisionJobs[2]['subject'],'Rechazada')&&str_contains(commercialDecrypt($decisionJobs[2]['body_cipher']),'QA reason for rejection'),'Decision emails were not queued with their reason.');
// No external SMTP calls: injectable transport exercises the durable queue.
commercialMailQueue($db,'delivery-fixture','notify@example.test','QA delivery','Test body');commercialMailQueue($db,'delivery-fixture','notify@example.test','QA delivery','Test body');
portalCheck((int)$db->query("SELECT COUNT(*) FROM commercial_mail_outbox WHERE dedupe_key='delivery-fixture'")->fetchColumn()===1,'Queued mail duplicated.');
$delivered=[];commercialMailDrain($db,20,static function($to,$subject,$body)use(&$delivered){$delivered[]=$to;});portalCheck(count($delivered)>=5,'Mail transport did not process the queue.');
commercialMailQueue($db,'failed-fixture','notify@example.test','QA failure','Test body');commercialMailDrain($db,1,static function(){throw new RuntimeException('SMTP fixture failure');});
$failed=$db->query("SELECT * FROM commercial_mail_outbox WHERE dedupe_key='failed-fixture'")->fetch();portalCheck($failed['sent_at']===null&&(int)$failed['attempts']===1&&$failed['next_attempt_at']!==null,'Failed mail lost retry state.');
$db->prepare('UPDATE commercial_mail_outbox SET next_attempt_at=NULL WHERE id=?')->execute([$failed['id']]);commercialMailDrain($db,1,static function(){});
portalCheck($db->query('SELECT sent_at FROM commercial_mail_outbox WHERE id='.(int)$failed['id'])->fetchColumn()!==null,'Queued retry failed.');
// Delivery notifications are available only to commercial administrators.
portalCheck(authTestRequest($server,'/avisos-correo-portal.php',$cookies['guest'])[0]===401,'Guest reached mail outbox notifications.');
portalCheck(authTestRequest($server,'/avisos-correo-portal.php',$cookies['one'])[0]===401,'Client reached administrative mail notifications.');
portalCheck(authTestRequest($server,'/avisos-correo-portal.php',$cookies['erpadmin'])[0]===401,'ERP account reached commercial mail notifications.');
[$mailCode,$mailJson]=authTestRequest($server,'/avisos-correo-portal.php',$cookies['admin']);$mailNotices=json_decode($mailJson,true);
portalCheck($mailCode===200&&count($mailNotices['items'])>0&&$mailNotices['pending']===0,'Mail notification summary wrong.');
portalCheck(!str_contains($mailJson,'body_cipher')&&!str_contains($mailJson,'password_cipher')&&!str_contains($mailJson,'token='),'Mail notification exposed a secret.');
portalCheck(authTestRequest($server,'/avisos-correo-portal.php',$cookies['admin'],['csrf'=>'wrong','action'=>'retry'])[0]===403,'Mail retry missing CSRF.');
[, $mailHeader]=authTestRequest($server,'/administracion-portal.php?section=correo',$cookies['admin']);portalCheck(str_contains($mailHeader,'data-mail-notifications')&&!str_contains($mailHeader,'<h2>Entrega de avisos</h2>'),'Mail envelope missing or old delivery card remains.');
portalCheck(authTestRequest($server,'/avisos-correo-portal.php',$cookies['admin'],['csrf'=>authTestToken($mailHeader),'action'=>'retry'])[0]===200,'Mail envelope retry failed.');
$db->exec('UPDATE commercial_platform_settings SET enabled=0');$db->exec('UPDATE commercial_mail_profiles SET enabled=0');$db->prepare('DELETE FROM commercial_admin_accounts WHERE id=?')->execute([$extraAdmin['id']]);
portalCheck((int)$db->query('SELECT COUNT(*) FROM commercial_admin_accounts')->fetchColumn()===$adminCount,'Admin fixture leaked into old checks.');
$snapshot=$db->query('SELECT * FROM commercial_demo_requests ORDER BY id')->fetchAll();$platformMigration($db);$platformMigration($db);portalCheck($snapshot===$db->query('SELECT * FROM commercial_demo_requests ORDER BY id')->fetchAll(),'Platform migration repeat changed request data.');
require __DIR__.'/commercial-mail-profiles-checks.php';
echo "PASS: profile/snapshot isolation, admin management, recovery privacy/single-use/expiry/roles, encrypted mail and durable retries.\n";
