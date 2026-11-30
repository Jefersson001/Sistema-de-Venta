<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/commercial-provisioning.php';
function provisionCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function provisionReject(callable $work,string $text): void {try{$work();}catch(InvalidArgumentException $e){provisionCheck(str_contains($e->getMessage(),$text),$e->getMessage());return;}throw new RuntimeException('Se permitió: '.$text);}
function provisionInput(string $login,string $password): array {return ['organization_name'=>'Negocio demo','company_name'=>'Empresa demo','user_name'=>'Cliente administrador','login'=>$login,'password'=>$password,'password_confirmation'=>$password,'duration_days'=>'12','company_limit'=>'2','user_limit'=>'6','modules'=>['dashboard','contactos','ventas','inventario','contabilidad']];}
function provisionCounts(PDO $db): array {$result=[];foreach(['business_company','auth_users','platform_organizations','platform_licenses','commercial_demo_environments'] as $table)$result[$table]=(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();return $result;}
function provisionRequest(PDO $db,int $account,string $email,string $setupPreference='admin'): int {
    return commercialSaveDemo($db,['full_name'=>'Cliente demo','business_name'=>'Negocio demo','email'=>$email,'phone'=>'04121234567','city'=>'Maracay','requirements'=>'','sector'=>'retail','company_count'=>'2','user_count'=>'4-6','plan_key'=>'essential','contact_method'=>'email','setup_preference'=>$setupPreference],bin2hex(random_bytes(32)),bin2hex(random_bytes(8)),$account);
}
if(($argv[1]??'')==='--worker') {echo json_encode(commercialPrepareEnvironment(createDatabaseConnection(true),(int)$argv[2],(int)$argv[3],provisionInput('race.demo', 'Temporal-race-qa-2026'),(int)$argv[4]),JSON_THROW_ON_ERROR);exit;}
$s=startAuthTestServer();$cookies=[];
try {
    $db=$s['db'];
    foreach(['20261127173632_solicitudes_demo_sitio_comercial','20261127182658_portal_clientes_demo','20261127222824_administracion_comercial_independiente','20261128162513_conversaciones_portal_comercial','20261128170028_mejoras_gestion_portal_comercial','20261128180702_configuraciones_correo_portal_multiples','20261128183522_atencion_administrativa_solicitudes','20261128210307_preparacion_ambientes_demo','20261129013125_activacion_final_demo','20261129132225_preferencia_preparacion_solicitud_demo','20261129170302_activacion_cliente_demo','20261129214840_credencial_temporal_demo'] as $file){$m=require dirname(__DIR__).'/php/migrations/versioned/'.$file.'.php';$m($db);}
    $assignmentMigration=require dirname(__DIR__).'/php/migrations/versioned/20261129130928_responsable_configuracion_demo.php';$assignmentMigration($db);
    $workflowMigration=require dirname(__DIR__).'/php/migrations/versioned/20261130022443_avisos_y_renovacion_portal.php';$workflowMigration($db);
    $m=require dirname(__DIR__).'/php/migrations/versioned/20261128210307_preparacion_ambientes_demo.php';$before=provisionCounts($db);$m($db);$m($db);provisionCheck($before===provisionCounts($db),'Migration duplicate/data loss.');
    $password=bin2hex(random_bytes(16));$setup=prepareFirstAdministrator($db);$owner=createFirstAdministrator($db,['name'=>'Dueño plataforma','login'=>'provision.owner','password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $token=commercialAdminIssueSetup($db);$admin=commercialAdminActivate($db,['name'=>'Comercial QA','email'=>'commercial@example.test','password'=>$password,'password_confirmation'=>$password],hash('sha256',$token));$adminId=(int)$admin['id'];
    $registration=['full_name'=>'Cliente demo','business_name'=>'Negocio demo','email'=>'demo@example.test','phone'=>'04121234567','password'=>$password,'password_confirmation'=>$password,'consent'=>'1','website'=>''];
    $account=commercialPortalRegister($db,$registration,'signup-one');$accountId=(int)$account['id'];$id=provisionRequest($db,$accountId,$registration['email']);
    foreach(['guest','admin','client','owner','erpclient'] as $key)$cookies[$key]=tempnam(sys_get_temp_dir(),'provision-qa-');
    [, $html]=authTestRequest($s,'/admin-comercial.php',$cookies['admin']);provisionCheck(authTestRequest($s,'/admin-comercial.php',$cookies['admin'],['csrf'=>authTestToken($html),'action'=>'login','email'=>'commercial@example.test','password'=>$password])[0]===303,'Commercial admin login failed.');
    [,$html]=authTestRequest($s,'/portal-demo.php',$cookies['client']);authTestRequest($s,'/portal-demo.php',$cookies['client'],['csrf'=>authTestToken($html),'action'=>'login','email'=>'demo@example.test','password'=>$password]);
    echo "RUN approval, authorization and input validation\n";
    provisionCheck(authTestRequest($s,'/preparar-demo.php?request='.$id,$cookies['guest'])[0]===303,'Guest can provision.');
    provisionCheck(authTestRequest($s,'/preparar-demo.php?request='.$id,$cookies['client'])[0]===303,'Client can provision.');
    provisionCheck(authTestRequest($s,'/preparar-demo.php?request='.$id,$cookies['admin'])[0]===409,'Unapproved request can provision.');
    provisionReject(fn()=>commercialPrepareEnvironment($db,$id,1,provisionInput('demo.admin',$password),$adminId),'aprobar');
    commercialUpdateDemo($db,['id'=>$id,'version'=>1,'status'=>'approved','internal_notes'=>''],$adminId);
    [$tabCode,$tabHtml]=authTestRequest($s,'/solicitudes-demo.php?request='.$id.'&tab=preparacion',$cookies['admin']);
    provisionCheck($tabCode===200&&str_contains($tabHtml,'data-request-tab="preparacion"')&&str_contains($tabHtml,'preparation-form')&&!str_contains($tabHtml,'request-preparation-action'),'Approved request does not embed preparation tab.');
    $tabDom=new DOMDocument();libxml_use_internal_errors(true);$tabDom->loadHTML('<?xml encoding="UTF-8">'.$tabHtml);$tabXpath=new DOMXPath($tabDom);provisionCheck($tabXpath->query('//form//form')->length===0,'Preparation forms were nested.');libxml_clear_errors();
    [$stateCode,$phaseState]=authTestRequest($s,'/estado-solicitud-demo.php?side=client&request='.$id,$cookies['client']);$phaseState=json_decode($phaseState,true);provisionCheck(array_values(array_filter($phaseState['phases'],static fn($p)=>$p['current']))[0]['key']==='preparation','Approval did not advance to preparation phase.');
    $version=(int)$db->query("SELECT version FROM commercial_demo_requests WHERE id=$id")->fetchColumn();
    [, $html]=authTestRequest($s,'/preparar-demo.php?request='.$id,$cookies['admin']);$csrf=authTestToken($html);
    $input=provisionInput('demo.admin',$password);$post=$input+['csrf'=>$csrf,'version'=>$version];$before=provisionCounts($db);
    provisionCheck(authTestRequest($s,'/preparar-demo.php?request='.$id,$cookies['admin'],array_replace($post,['csrf'=>'bad']))[0]===403,'Missing CSRF.');
    provisionCheck(authTestRequest($s,'/preparar-demo.php?request='.$id,$cookies['admin'],array_replace($post,['password_confirmation'=>'bad']))[0]===422,'Invalid password accepted.');
    $invalidInline=authTestRequest($s,'/preparar-demo.php?request='.$id.'&in_request=1',$cookies['admin'],array_replace($post,['password_confirmation'=>'bad']));provisionCheck($invalidInline[0]===303&&str_contains($invalidInline[2],'tab=preparacion'),'Validation error left the preparation tab.');
    [, $inlineError]=authTestRequest($s,'/solicitudes-demo.php?request='.$id.'&tab=preparacion',$cookies['admin']);provisionCheck(str_contains($inlineError,'Las contraseñas no coinciden.')&&!str_contains($inlineError,'value="'.$password.'"'),'Inline validation lost error or exposed password.');
    provisionReject(fn()=>commercialPrepareEnvironment($db,$id,$version-1,$input,$adminId),'cambió');
    provisionReject(fn()=>commercialPrepareEnvironment($db,$id,$version,array_replace($input,['modules'=>['unknown']]),$adminId),'módulos');
    provisionCheck($before===provisionCounts($db),'Invalid request created partial data.');
    echo "RUN forced failure rolls back company, defaults, organization and user\n";
    $db->exec("CREATE TRIGGER provision_qa_fail BEFORE INSERT ON auth_users FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QA rollback'");
    try{commercialPrepareEnvironment($db,$id,$version,$input,$adminId);throw new RuntimeException('Expected forced failure.');}catch(PDOException $e){provisionCheck(str_contains($e->getMessage(),'QA rollback'),'Unexpected SQL error.');}finally{$db->exec('DROP TRIGGER provision_qa_fail');}
    provisionCheck($before===provisionCounts($db),'Rollback left partial data.');
    echo "RUN creation, stored credentials, defaults and repeated POST\n";
    $createdResponse=authTestRequest($s,'/preparar-demo.php?request='.$id.'&in_request=1',$cookies['admin'],$post);provisionCheck($createdResponse[0]===303&&str_contains($createdResponse[2],'solicitudes-demo.php?request='.$id.'&tab=preparacion'),'Inline preparation did not return to request tab.');
    $env=commercialEnvironment($db,$id);provisionCheck($env!==null,'Missing environment.');$after=provisionCounts($db);
    provisionCheck($after['business_company']===$before['business_company']+1&&$after['auth_users']===$before['auth_users']+1&&$after['platform_organizations']===$before['platform_organizations']+1,'Creation counts wrong.');
    provisionCheck($env['state']==='pending'&&$env['starts_on']===null&&$env['ends_on']===null&&(int)$env['duration_days']===12,'Demo activated too early.');
    provisionCheck($env['initial_password_cipher']!==$password&&commercialDemoInitialPassword($db,$env)===$password,'Demo temporary password was not encrypted for later delivery.');
    $q=$db->prepare('SELECT * FROM auth_users WHERE id=?');$q->execute([$env['user_id']]);$erp=$q->fetch();provisionCheck(password_verify($password,$erp['password_hash'])&&(int)$erp['must_change_password']===1&&(int)$erp['platform_owner']===0,'Unsafe initial credentials.');
    provisionCheck(count(companyAvailable($db,loadAuthUser($db,(int)$env['user_id'])))===1,'New admin sees foreign companies.');
    foreach(['accounting_currencies','accounting_payment_methods','accounting_payment_terms','inventory_locations','accounting_payment_accounts'] as $table){$q=$db->prepare("SELECT COUNT(*) FROM $table WHERE company_id=?");$q->execute([$env['company_id']]);provisionCheck((int)$q->fetchColumn()>0,'Missing defaults '.$table);}
    provisionCheck(authTestRequest($s,'/preparar-demo.php?request='.$id,$cookies['admin'],$post)[0]===303&&$after===provisionCounts($db),'Repeated POST duplicated environment.');
    [, $html]=authTestRequest($s,'/preparar-demo.php?request='.$id,$cookies['admin']);provisionCheck(str_contains($html,'Creación completada')&&str_contains($html,'Siguiente paso: configurar el ambiente')&&str_contains($html,'Configurar ambiente')&&!str_contains($html,$password)&&!str_contains($html,'Configurar empresa')&&!str_contains($html,'Revisar licencia')&&!str_contains($html,'La licencia está pendiente.'),'Prepared detail is missing its pending setup action or exposes a premature license/company action.');
    [, $html]=authTestRequest($s,'/solicitudes-demo.php?request='.$id.'&tab=preparacion',$cookies['admin']);$preparedDom=new DOMDocument();libxml_use_internal_errors(true);$preparedDom->loadHTML('<?xml encoding="UTF-8">'.$html);$preparedXpath=new DOMXPath($preparedDom);$preparationPanel=$preparedXpath->query('//*[@data-request-panel="preparacion"]')->item(0);provisionCheck($preparationPanel&&str_contains($preparationPanel->textContent,'Creación completada')&&$preparedXpath->query('.//*[contains(concat(" ",normalize-space(@class)," ")," setup-layout ")]',$preparationPanel)->length===0&&str_contains($html,'data-request-tab="preparacion"'),'Preparation tab changed after environment creation.');libxml_clear_errors();
    [$configTabCode,$configTabHtml]=authTestRequest($s,'/solicitudes-demo.php?request='.$id.'&tab=configuracion',$cookies['admin']);provisionCheck($configTabCode===200&&str_contains($configTabHtml,'data-request-tab="configuracion"')&&str_contains($configTabHtml,'setup-mode'),'Created environment did not enable the separate configuration tab.');
    [, $html]=authTestRequest($s,'/portal-demo.php?request='.$id,$cookies['client']);provisionCheck(!str_contains($html,'data-system-access')&&!str_contains($html,'demo.admin'),'Pending client sees access/ERP login details.');
    [$code,$json]=authTestRequest($s,'/estado-solicitud-demo.php?side=client&request='.$id,$cookies['client']);provisionCheck($code===200&&json_decode($json,true)['access']===false,'Live state grants premature access.');
    provisionCheck(array_values(array_filter(json_decode($json,true)['phases'],static fn($p)=>$p['current']))[0]['key']==='configuration','Created environment did not advance to configuration.');
    [, $html]=authTestRequest($s,'/login.php',$cookies['erpclient']);[$code,$html]=authTestRequest($s,'/login.php',$cookies['erpclient'],['csrf'=>authTestToken($html),'login'=>'demo.admin','password'=>$password]);provisionCheck($code===403&&str_contains($html,'todavía'),'Pending ERP login allowed.');
    echo "RUN activation restores client access and requires password change\n";
    if(in_array('--onboarding',$argv,true))require __DIR__.'/commercial-onboarding-checks.php';
    $license=platformLicense($db,(int)$env['organization_id']);platformSaveLicense($db,['name'=>$env['organization_name'],'license_type'=>'demo','state'=>'active','starts_on'=>'','ends_on'=>'','duration_days'=>'12','company_limit'=>'2','user_limit'=>'6','modules'=>json_decode($license['modules_json'],true),'version'=>$license['version']],$owner,(int)$env['organization_id']);
    [, $html]=authTestRequest($s,'/preparar-demo.php?request='.$id,$cookies['admin']);provisionCheck(!str_contains($html,'Revisar licencia')&&!str_contains($html,'Siguiente paso: configurar el ambiente')&&!str_contains($html,'Configurar ambiente'),'Active demo still shows preparation actions.');
    [, $json]=authTestRequest($s,'/estado-solicitud-demo.php?side=client&request='.$id,$cookies['client']);provisionCheck(json_decode($json,true)['access']===true,'Activated live access not available.');
    [, $html]=authTestRequest($s,'/login.php',$cookies['erpclient']);$login=authTestRequest($s,'/login.php',$cookies['erpclient'],['csrf'=>authTestToken($html),'login'=>'demo.admin','password'=>$password]);provisionCheck($login[0]===303&&str_contains($login[2],'cambiar-contrasena.php'),'Temporary password not enforced.');
    $erpUser=loadAuthUser($db,(int)$env['user_id']);changeAuthPassword($db,(int)$env['user_id'],(int)$erpUser['auth_version'],$password,'Nueva-temporal-cambiada-2026!','Nueva-temporal-cambiada-2026!');
    $changedEnvironment=commercialEnvironment($db,$id);provisionCheck(empty($changedEnvironment['initial_password_cipher'])&&commercialDemoInitialPassword($db,$changedEnvironment)===null,'Changed temporary password remained recoverable.');
    [, $portalAfterChange]=authTestRequest($s,'/portal-demo.php?request='.$id,$cookies['client']);provisionCheck(!str_contains($portalAfterChange,$password),'Client portal still exposes a password after the user changed it.');
    $erpUser=loadAuthUser($db,(int)$env['user_id']);$resetPassword='Nueva-temporal-restablecida-2026!';
    resetAuthUserPassword($db,(int)$env['user_id'],(int)$erpUser['version'],(int)$owner,$resetPassword,$resetPassword);
    $resetEnvironment=commercialEnvironment($db,$id);provisionCheck(commercialDemoInitialPassword($db,$resetEnvironment)===$resetPassword,'Admin password reset did not issue a visible temporary password.');
    echo "RUN simultaneous preparation creates exactly one environment\n";
    $other=commercialPortalRegister($db,array_replace($registration,['email'=>'race@example.test']),'signup-two');$race=provisionRequest($db,(int)$other['id'],'race@example.test');commercialUpdateDemo($db,['id'=>$race,'version'=>1,'status'=>'approved','internal_notes'=>''],$adminId);$v=(int)$db->query("SELECT version FROM commercial_demo_requests WHERE id=$race")->fetchColumn();
    $processes=[];$workerEnv=getenv();$workerEnv['NEXO_DATABASE_NAME']=$s['database'];$db->beginTransaction();authLockState($db);
    for($i=0;$i<2;$i++){$p=proc_open([PHP_BINARY,__FILE__,'--worker',(string)$race,(string)$v,(string)$adminId],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),$workerEnv,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);$processes[]=[$p,$pipes];}$db->commit();$created=[];
    foreach($processes as [$p,$pipes]){$created[]=json_decode(stream_get_contents($pipes[1]),true);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);provisionCheck(proc_close($p)===0,'Preparation worker failed: '.$error);}
    provisionCheck($created[0]['organization_id']===$created[1]['organization_id'],'Parallel preparation duplicated organization.');
    $m($db);provisionCheck($created[0]['organization_id']===commercialEnvironment($db,$race)['organization_id'],'Repeat migration lost environment.');
    if(in_array('--browser',$argv,true)){$envVars=getenv();$envVars['NEXO_TEST_BASE_URL']=$s['url'];$envVars['NEXO_TEST_LOGIN']='commercial@example.test';$envVars['NEXO_TEST_PASSWORD']=$password;$envVars['NEXO_TEST_REQUEST']=(string)$id;
        $third=commercialPortalRegister($db,array_replace($registration,['email'=>'browser@example.test']),'signup-three');$new=provisionRequest($db,(int)$third['id'],'browser@example.test');commercialUpdateDemo($db,['id'=>$new,'version'=>1,'status'=>'approved','internal_notes'=>''],$adminId);$envVars['NEXO_TEST_NEW_REQUEST']=(string)$new;
        $p=proc_open(['node',__DIR__.'/commercial-provisioning-ui.js'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes,dirname(__DIR__),$envVars,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);provisionCheck(proc_close($p)===0,'Browser preparation review failed.');}
    echo "PASS: demo preparation, atomic rollback, isolation, credentials, defaults, pending license, activation, concurrency and repeat migration\n";
}finally{foreach($cookies as $cookie)if(is_file($cookie))unlink($cookie);stopAuthTestServer($s);}
