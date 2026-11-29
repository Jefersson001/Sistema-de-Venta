<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/company-repository.php';
require_once dirname(__DIR__).'/php/company-connection.php';
function plCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function plReject(callable $work,string $text): void {try{$work();}catch(InvalidArgumentException $e){plCheck(str_contains($e->getMessage(),$text),$e->getMessage().' (expected '.$text.')');return;}throw new RuntimeException('Se permitió: '.$text);}
function plInput(string $name,int $companies=2,int $users=2): array {return ['name'=>$name,'license_type'=>'demo','state'=>'active','duration_days'=>'7','starts_on'=>'','ends_on'=>'','company_limit'=>(string)$companies,'user_limit'=>(string)$users,'modules'=>['dashboard','contactos','ventas','inventario','contabilidad','ajustes']];}
function plUser(PDO $db,int $owner,int $org,int $group,string $login,string $password,array $companies=[]): int {
    return saveAuthUser($db,['name'=>$login,'login'=>$login,'active'=>'1','organization_id'=>$org,'groups'=>[$group],
        'password'=>$password,'password_confirmation'=>$password,'company_ids'=>$companies],null,null,$owner,bin2hex(random_bytes(32)));
}
function plLogin(array $s,string $cookie,string $login,string $password): array {
    [,$html]=authTestRequest($s,'/login.php',$cookie);return authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password]);
}
if(($argv[1]??'')==='--quota-worker') {
    try{plUser(createDatabaseConnection(true),(int)$argv[2],(int)$argv[3],(int)$argv[4],'race.'.bin2hex(random_bytes(5)),bin2hex(random_bytes(14)),[(int)$argv[5]]);echo 'created';}
    catch(InvalidArgumentException $e){if(!str_contains($e->getMessage(),'límite de usuarios'))throw $e;echo 'limit';}exit;
}
$s=startAuthTestServer();$cookies=[];
try {
    $db=$s['db'];$password=bin2hex(random_bytes(16));$token=prepareFirstAdministrator($db);
    $owner=createFirstAdministrator($db,['name'=>'Dueño QA','login'=>'platform.owner','password'=>$password,'password_confirmation'=>$password],hash('sha256',$token));
    $group=(int)$db->query("SELECT id FROM access_groups WHERE system_key='administrator'")->fetchColumn();
    plCheck((int)loadAuthUser($db,$owner)['platform_owner']===1,'El primer administrador no es dueño.');
    echo "RUN additive legacy migration, repeat and retained data\n";
    // Simulate pre-feature database containing users/companies; never touch the real installation.
    $before=$db->query('SELECT id,name FROM business_company ORDER BY id')->fetchAll();
    $db->exec('DROP TABLE IF EXISTS commercial_demo_activations');
    $db->exec('DROP TABLE IF EXISTS commercial_demo_setup_steps,commercial_demo_setup');
    $db->exec('DROP TABLE IF EXISTS commercial_demo_environments');
    $db->exec('DROP TABLE platform_license_history,platform_licenses,platform_organizations');
    if($db->query("SHOW INDEX FROM access_groups WHERE Key_name='platform_group_name'")->fetch())$db->exec('ALTER TABLE access_groups DROP INDEX platform_group_name,ADD UNIQUE KEY name(name)');
    foreach(['auth_users','business_company','access_groups'] as $table)$db->exec("ALTER TABLE `$table` DROP COLUMN organization_id");
    $db->exec('ALTER TABLE auth_users DROP COLUMN platform_owner');
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261128193257_organizaciones_licencias_plataforma.php';$migration($db);$migration($db);
    plCheck($before===$db->query('SELECT id,name FROM business_company ORDER BY id')->fetchAll(),'La migración alteró empresas.');
    plCheck((int)$db->query('SELECT COUNT(*) FROM auth_users WHERE platform_owner=1')->fetchColumn()===1,'Dueños duplicados.');
    echo "RUN licenses, activation dates and usage\n";
    $org=platformSaveLicense($db,plInput('Cliente A'),$owner);
    $orgB=platformSaveLicense($db,plInput('Cliente B'),$owner);
    $license=platformLicense($db,$org);
    plCheck($license['starts_on']===platformToday(),'Demo no comenzó al activar.');
    plCheck(platformLicenseStatus($license,$license['ends_on'])==='active','El último día no es inclusivo.');
    plCheck(platformLicenseStatus($license,(new DateTimeImmutable($license['ends_on']))->modify('+1 day')->format('Y-m-d'))==='expired','No vence al día siguiente.');
    $company=createBusinessCompany($db,['name'=>'Empresa A','organization_id'=>$org],$owner);
    $companyB=createBusinessCompany($db,['name'=>'Empresa B','organization_id'=>$orgB],$owner);
    $admin=plUser($db,$owner,$org,$group,'client.admin',$password,[$company]);
    $adminB=plUser($db,$owner,$orgB,$group,'other.admin',$password,[$companyB]);
    $db->exec('UPDATE auth_users SET must_change_password=0');
    plCheck(count(companyAvailable($db,loadAuthUser($db,$admin)))===1,'Administrador ve otra organización.');
    plReject(fn()=>platformSaveLicense($db,plInput('Hack'),$admin),'dueño');
    plReject(fn()=>resetAuthUserPassword($db,$adminB,1,$admin,$password,$password),'organización');
    plReject(fn()=>saveCompanyUsers($db,$companyB,[$admin],(int)loadBusinessCompany($db,$companyB)['version'],$admin),'organización');
    plReject(fn()=>saveCompanyUsers($db,$company,[$adminB],(int)loadBusinessCompany($db,$company)['version'],$admin),'misma organización');
    echo "RUN active-user quota, reactivation and company lifetime quota\n";
    $second=plUser($db,$admin,$org,$group,'client.second',$password,[$company]);
    plCheck(platformUsage($db,$org)['users']===2,'Usuarios no cuentan una vez.');
    plReject(fn()=>plUser($db,$admin,$org,$group,'client.third',$password,[$company]),'límite de usuarios');
    $row=loadAuthUser($db,$second);$input=['name'=>$row['name'],'login'=>$row['login'],'active'=>'0','groups'=>[$group]];
    saveAuthUser($db,$input,$second,(int)$row['version'],$admin);
    $third=plUser($db,$admin,$org,$group,'client.third',$password,[$company]);
    $row=loadAuthUser($db,$second);$input['active']='1';plReject(fn()=>saveAuthUser($db,$input,$second,(int)$row['version'],$admin),'límite de usuarios');
    $extra=createBusinessCompany($db,['name'=>'Segunda A'],$admin);
    plReject(fn()=>createBusinessCompany($db,['name'=>'Fuera de límite'],$admin),'límite de empresas');
    deleteBusinessCompany($db,$extra,(int)loadBusinessCompany($db,$extra)['version'],'Segunda A',companyImpactHash(companyImpact($db,$extra)),$admin);
    plReject(fn()=>createBusinessCompany($db,['name'=>'No libera cupo'],$admin),'límite de empresas');
    plCheck(platformUsage($db,$org)['companies']===2,'Eliminar liberó el contador histórico.');
    echo "RUN simultaneous user creation at the quota boundary\n";
    $raceOrg=platformSaveLicense($db,plInput('Concurrencia',1,1),$owner);$raceCompany=createBusinessCompany($db,['name'=>'Empresa concurrente','organization_id'=>$raceOrg],$owner);
    $processes=[];$env=getenv();$env['NEXO_DATABASE_NAME']=$s['database'];
    $db->beginTransaction();authLockState($db);
    for($i=0;$i<2;$i++){$p=proc_open([PHP_BINARY,__FILE__,'--quota-worker',(string)$owner,(string)$raceOrg,(string)$group,(string)$raceCompany],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),$env,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);$processes[]=[$p,$pipes];}
    $db->commit();$results=[];foreach($processes as [$p,$pipes]){$results[]=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);plCheck(proc_close($p)===0,'Quota worker failed: '.$error);}sort($results);
    plCheck($results===['created','limit']&&platformUsage($db,$raceOrg)['users']===1,'Concurrent creations exceeded the user limit.');
    echo "RUN browser sessions, server tenant isolation and license forms\n";
    foreach(['owner','admin','other','guest'] as $key)$cookies[$key]=tempnam(sys_get_temp_dir(),'platform-qa-');
    plCheck(plLogin($s,$cookies['owner'],'platform.owner',$password)[0]===303,'Owner login failed.');
    plCheck(plLogin($s,$cookies['admin'],'client.admin',$password)[0]===303,'Tenant login failed.');
    foreach(['/modules/ajustes/licencias.php','/modules/ajustes/licencias.php?new=1','/modules/ajustes/licencias.php?id='.$org,'/modules/ajustes/empresa.php?new=1','/modules/ajustes/usuarios.php?new=1'] as $path){[$code,$html]=authTestRequest($s,$path,$cookies['owner']);plCheck($code===200,'Owner form failed '.$path.' '.$code);}
    [$code,$html]=authTestRequest($s,'/modules/ajustes/licencias.php?id='.$org,$cookies['admin']);
    plCheck(authTestRequest($s,'/modules/ajustes/licencias.php?id='.$org,$cookies['admin'],plInput('No permitido')+['csrf'=>authTestToken($html)])[0]===403,'Tenant changed license using POST.');
    [$code,$html]=authTestRequest($s,'/modules/ajustes/licencias.php',$cookies['admin']);plCheck($code===200&&str_contains($html,'Cliente A')&&!str_contains($html,'Cliente B'),'License self view failed.');
    plCheck(authTestRequest($s,'/modules/ajustes/licencias.php?id='.$orgB,$cookies['admin'])[0]===403,'Tenant saw foreign license.');
    [$code,$html]=authTestRequest($s,'/modules/ajustes/usuarios.php',$cookies['admin']);plCheck($code===200&&str_contains($html,'client.admin')&&!str_contains($html,'other.admin')&&!str_contains($html,'platform.owner'),'User listing leaked identities.');
    plCheck(authTestRequest($s,'/modules/ajustes/usuarios.php?id='.$adminB,$cookies['admin'])[0]===404,'Foreign user form available.');
    [$code,$html]=authTestRequest($s,'/modules/ajustes/empresa.php',$cookies['admin']);plCheck($code===200&&!str_contains($html,'Empresa B'),'Company listing leaked.');
    // Edit shared administrator group cannot affect other customers.
    [$code,$html]=authTestRequest($s,'/modules/ajustes/grupos.php?id='.$group,$cookies['admin']);
    $response=authTestRequest($s,'/modules/ajustes/grupos.php?id='.$group,$cookies['admin'],['csrf'=>authTestToken($html),'action'=>'save_group','version'=>1,'name'=>'Hack','active'=>'1','permissions'=>accessAdministratorMinimum()]);
    plCheck($db->query("SELECT name FROM access_groups WHERE id=$group")->fetchColumn()!=='Hack','Tenant changed shared group.');
    if(in_array('--browser',$argv,true)) {
        $env=getenv();$env['NEXO_TEST_BASE_URL']=$s['url'];$env['NEXO_TEST_LOGIN']='platform.owner';$env['NEXO_TEST_PASSWORD']=$password;$env['NEXO_TEST_ORG']=(string)$org;
        $p=proc_open(['node',__DIR__.'/platform-licensing-ui.js'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes,dirname(__DIR__),$env,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);plCheck(proc_close($p)===0,'License browser validation failed.');
    }
    // Block licensed-out direct URLs and hide the module on the home page.
    $db->prepare('UPDATE platform_licenses SET modules_json=? WHERE organization_id=?')->execute([json_encode(['ajustes','contactos']),$org]);
    plCheck(authTestRequest($s,'/modules/ventas/index.php',$cookies['admin'])[0]===403,'Disabled module URL works.');
    [$code,$html]=authTestRequest($s,'/index.php',$cookies['admin']);plCheck($code===200&&!str_contains($html,'href="modules/ventas/index.php"'),'Disabled module remains available.');
    echo "RUN expiry during session, login denial, owner bypass and renewal\n";
    $db->prepare("UPDATE platform_licenses SET ends_on='2020-01-01' WHERE organization_id=?")->execute([$org]);
    [$code,$html]=authTestRequest($s,'/modules/ajustes/usuarios.php',$cookies['admin']);plCheck($code===403&&str_contains($html,'venció'),'An existing session survived expiry.');
    [$code,$html]=plLogin($s,$cookies['guest'],'client.admin',$password);plCheck($code===403&&str_contains($html,'venció'),'Expired tenant logged in.');
    plCheck(authTestRequest($s,'/modules/ajustes/licencias.php?id='.$org,$cookies['owner'])[0]===200,'Owner cannot renew expired license.');
    $renew=plInput('Cliente A');$renew['version']=platformLicense($db,$org)['version'];$renew['ends_on']=(new DateTimeImmutable(platformToday()))->modify('+20 days')->format('Y-m-d');
    [,$html]=authTestRequest($s,'/modules/ajustes/licencias.php?id='.$org,$cookies['owner']);
    plCheck(authTestRequest($s,'/modules/ajustes/licencias.php?id='.$org,$cookies['owner'],$renew+['csrf'=>authTestToken($html)])[0]===303,'The license renewal form failed.');
    plCheck(plLogin($s,$cookies['guest'],'client.admin',$password)[0]===303,'Renewal did not restore login.');
    $db->prepare("UPDATE platform_licenses SET state='suspended' WHERE organization_id=?")->execute([$org]);
    plCheck(authTestRequest($s,'/index.php',$cookies['guest'])[0]===403,'Suspension not enforced.');
    $db->prepare("UPDATE platform_licenses SET state='pending' WHERE organization_id=?")->execute([$org]);
    [$code,$html]=plLogin($s,$cookies['guest'],'client.admin',$password);plCheck($code===403&&str_contains($html,'todavía'),'Pending license login allowed.');
    plCheck((int)$db->query("SELECT COUNT(*) FROM platform_license_history WHERE organization_id=$org")->fetchColumn()===2,'Missing audit snapshots.');
    echo "PASS platform licensing: migration, tenants, caps, dates, HTTP expiry, renewal and owner administration\n";
}finally {foreach($cookies as $file)if(is_file($file))unlink($file);stopAuthTestServer($s);}
