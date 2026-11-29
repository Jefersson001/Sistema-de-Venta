<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/php/commercial-onboarding.php';
$setupMigration=require dirname(__DIR__).'/php/migrations/versioned/20261128211223_asistente_configuracion_demo.php';$setupMigration($db);$setupMigration($db);
$originalCompany=(int)$db->query('SELECT id FROM business_company WHERE id<>'.(int)$env['company_id'].' ORDER BY id LIMIT 1')->fetchColumn();
$companyBefore=loadBusinessCompany($db,$originalCompany);
$db->prepare('UPDATE platform_licenses SET modules_json=? WHERE organization_id=?')->execute([json_encode(array_keys(accessModules())),$env['organization_id']]);
$env=commercialEnvironment($db,$id);$steps=demoSetupSteps($env);
provisionCheck(isset($steps['restaurante'],$steps['compras'],$steps['venta_directa'],$steps['compra_directa']),'Missing licensed setup steps.');
provisionCheck(!isset(demoSetupSteps(array_replace($env,['modules_json'=>'["ajustes"]']))['inventario']),'Unlicensed setup step exposed.');
echo "RUN setup authorization, mode, ordered steps and saved progress\n";
provisionCheck(authTestRequest($s,'/configurar-demo.php?request='.$id,$cookies['client'])[0]===303,'Client can run setup.');
provisionCheck(authTestRequest($s,'/configurar-demo.php?request='.$id,$cookies['guest'])[0]===303,'Guest can run setup.');
[, $setupHtml]=authTestRequest($s,'/configurar-demo.php?request='.$id,$cookies['admin']);$setupCsrf=authTestToken($setupHtml);
provisionCheck(str_contains($setupHtml,'Configuración asistida')&&str_contains($setupHtml,'Configuración manual'),'Mode chooser missing.');
provisionCheck(authTestRequest($s,'/configurar-demo.php?request='.$id,$cookies['admin'],['csrf'=>'bad','action'=>'mode','mode'=>'guided','version'=>0])[0]===403,'Setup missing CSRF.');
provisionReject(fn()=>demoSetupSave($db,$id,0,$adminId,'mode',['mode'=>'bad']),'asistida');
provisionCheck(authTestRequest($s,'/configurar-demo.php?request='.$id,$cookies['admin'],['csrf'=>$setupCsrf,'action'=>'mode','mode'=>'guided','version'=>0])[0]===303,'Mode POST failed.');
provisionReject(fn()=>demoSetupSave($db,$id,(int)demoSetupState($db,$id)['version'],$adminId,'mode',['mode'=>'guided','configured_by'=>'client']),'responsable quedó definido');
provisionCheck(demoSetupAssignment($db,$id)['configured_by']==='admin','Client request preference was changed by administration.');
provisionCheck(authTestRequest($s,'/configurar-demo.php?request='.$id.'&step=inventario',$cookies['admin'])[0]===409,'Out-of-order step opened.');
provisionReject(fn()=>demoSetupSave($db,$id,1,$adminId,'step',['step'=>'restaurante']),'anteriores');
provisionReject(fn()=>demoSetupSave($db,$id,0,$adminId,'mode',['mode'=>'manual']),'otra ventana');
$setupSave=static function(string $step,array $input=[])use($db,$id,$adminId):array{return demoSetupSave($db,$id,(int)demoSetupState($db,$id)['version'],$adminId,'step',['step'=>$step]+$input);};
$business=demoSetupData($db,$env)['business_company'][0];
$setupSave('empresa',array_intersect_key($business,array_flip(['name','legal_name','tax_id','address','phone','email','website']))+['company_version'=>$business['version']]);
$config=demoSetupData($db,$env)['accounting_currency_settings'][0];
$setupSave('monedas',['primary_code'=>'USD','alternate_code'=>'VES','rate'=>'123.45','rate_date'=>'2019-01-02','currency_version'=>$config['version']]);
$q=$db->prepare("SELECT rate FROM accounting_currency_rates WHERE company_id=? AND rate_date='2019-01-02'");$q->execute([$env['company_id']]);provisionCheck(bccomp((string)$q->fetchColumn(),'123.45',2)===0,'Manual rate not saved in company.');
$config=demoSetupData($db,$env)['accounting_currency_settings'][0];
provisionReject(fn()=>$setupSave('monedas',['primary_code'=>'USD','alternate_code'=>'VES','rate'=>'130','rate_date'=>'2019-01-02','currency_version'=>$config['version']]),'tasa diferente');
$setupSave('contactos',['reviewed'=>'1']);
$versionBefore=(int)demoSetupState($db,$id)['version'];
provisionReject(fn()=>$setupSave('inventario',['warehouses'=>[['name'=>'No debe guardarse','location'=>'Interna']],'categories'=>[['name'=>str_repeat('a',161)]]]),'160');
$q=$db->prepare('SELECT COUNT(*) FROM inventory_warehouses WHERE company_id=?');$q->execute([$env['company_id']]);provisionCheck((int)$q->fetchColumn()===0&&$versionBefore===(int)demoSetupState($db,$id)['version'],'Failed step left data or advanced progress.');
$inventoryInput=['warehouses'=>[['name'=>'Almacén principal','location'=>'Existencias']],'categories'=>[['name'=>'Productos','restaurant_enabled'=>'1']]];
$state=$setupSave('inventario',$inventoryInput);$countBefore=count(demoSetupRows($db,'inventory_warehouses',(int)$env['company_id']));$setupSave('inventario',$inventoryInput);
provisionCheck(count(demoSetupRows($db,'inventory_warehouses',(int)$env['company_id']))===$countBefore,'Repeated step duplicated warehouse.');
$state=demoSetupState($db,$id);demoSetupSave($db,$id,(int)$state['version'],$adminId,'mode',['mode'=>'manual']);
provisionReject(fn()=>$setupSave('tesoreria'),'Confirma');
$setupSave('tesoreria',['reviewed'=>'1','accounts'=>[['name'=>'No crear en manual','account_type'=>'bank','currency_code'=>'USD']]]);
$q=$db->prepare("SELECT COUNT(*) FROM accounting_payment_accounts WHERE company_id=? AND name='No crear en manual'");$q->execute([$env['company_id']]);provisionCheck((int)$q->fetchColumn()===0,'Manual review wrote catalog data.');
$state=demoSetupState($db,$id);demoSetupSave($db,$id,(int)$state['version'],$adminId,'mode',['mode'=>'guided']);
provisionCheck(isset(demoSetupState($db,$id)['steps']['inventario']),'Changing mode erased progress.');
$setupSave('tesoreria',['accounts'=>[['name'=>'Banco demo','account_type'=>'bank','currency_code'=>'VES']]]);
$setupSave('tesoreria',['company_id'=>(string)$originalCompany,'accounts'=>[['name'=>'Otra caja demo','account_type'=>'cash','currency_code'=>'USD']]]);
$q=$db->prepare("SELECT company_id FROM accounting_payment_accounts WHERE name='Otra caja demo'");$q->execute();provisionCheck((int)$q->fetchColumn()===(int)$env['company_id'],'Browser overrode setup company.');
$setupSave('ventas',['terms'=>[['name'=>'Crédito 15 días','days'=>'15']],'taxes'=>[['name'=>'Impuesto prueba venta','rate'=>'8.5']]]);
$setupSave('compras',['taxes'=>[['name'=>'Impuesto prueba compra','rate'=>'3']]]);
provisionReject(fn()=>$setupSave('restaurante',[]),'mesa');
$setupSave('restaurante',['tables'=>[['area'=>'Salón principal','name'=>'Mesa 01','capacity'=>'4'],['area'=>'Salón principal','name'=>'Mesa 02','capacity'=>'2']]]);
$setupSave('venta_directa',['reviewed'=>'1']);$setupSave('compra_directa',['reviewed'=>'1']);
$state=$setupSave('accesos',['reviewed'=>'1']);
provisionCheck(count($state['steps'])===count($steps),'Not all setup steps saved.');
$setupMigration($db);provisionCheck(count(demoSetupState($db,$id)['steps'])===count($steps),'Repeat migration erased progress.');
provisionCheck(loadBusinessCompany($db,$originalCompany)===$companyBefore,'Setup changed another company.');
$license=platformLicense($db,(int)$env['organization_id']);provisionCheck($license['state']==='pending'&&$license['starts_on']===null,'Setup activated license early.');
[, $pendingState]=authTestRequest($s,'/estado-solicitud-demo.php?side=client&request='.$id,$cookies['client']);provisionCheck(json_decode($pendingState,true)['access']===false,'Completed setup granted access before activation.');
provisionCheck(array_values(array_filter(json_decode($pendingState,true)['phases'],static fn($p)=>$p['current']))[0]['key']==='validation','Completed setup did not advance to final validation.');
    $removedSetupCopy=[
        'Completa la identidad y los datos de contacto del negocio.',
        'Elige las monedas del negocio. Puedes conservar la tasa BCV disponible o registrar una tasa manual.',
        'Revisa los tipos de contacto, documentos y catálogos disponibles. Los clientes y proveedores reales se registran después en el sistema.',
        'Unidades de la moneda alterna por 1 de la principal. Vacío conserva la tasa disponible.',
        'Estos catálogos son compartidos por el sistema. El asistente no los modifica para otras empresas. Las direcciones, clientes, proveedores y vendedores de este negocio se registran en su módulo de Contactos.',
        'Agrega almacenes con su ubicación interna y categorías. Se conservarán los registros que ya existan.',
        'Configura las cuentas para cobrar y pagar. Los métodos de pago básicos ya están creados.',
        'Agrega términos de pago e impuestos de venta. Si no aplican impuestos adicionales, puedes continuar sin agregarlos.',
        'Agrega los impuestos de compra que correspondan. Se utilizan las mismas monedas, cuentas y términos de pago del negocio.',
        'Crea áreas y mesas. Para la carta utiliza las categorías de inventario marcadas para restaurante.',
        'El vendedor necesitará un contacto de tipo Vendedor, su almacén y ubicación interna, y un usuario con los permisos correspondientes. Estos vínculos se asignan por vendedor dentro del sistema; aquí se revisa la base compartida.',
        'Las compras directas utilizan los proveedores, almacenes, ubicaciones, monedas y permisos de compras. Revisa que la base del inventario esté preparada.'
    ];
    foreach(array_keys($steps) as $step){
        [$code,$html]=authTestRequest($s,'/configurar-demo.php?request='.$id.'&step='.$step,$cookies['admin']);
        provisionCheck($code===200&&str_contains($html,'setup-step-form')&&str_contains($html,'<fieldset disabled>')&&!str_contains($html,'Guardar y continuar'),'Validation step is not read-only: '.$step.' '.$code);
        foreach($removedSetupCopy as $removedCopy)provisionCheck(!str_contains($html,$removedCopy),'Removed setup copy remains in step '.$step.': '.$removedCopy);
    }
    [$summaryCode,$summaryHtml]=authTestRequest($s,'/configurar-demo.php?request='.$id,$cookies['admin']);
    provisionCheck($summaryCode===200&&!str_contains($summaryHtml,'El asistente conserva los pasos que has completado. Abre el siguiente para continuar.'),'Guided setup summary still shows the removed continuation message.');
[$code,$html]=authTestRequest($s,'/configurar-demo.php?request='.$id,$cookies['admin']);provisionCheck($code===200&&str_contains($html,'setup-mode-locked')&&!str_contains($html,'name="configured_by"')&&!str_contains($html,'name="mode"')&&!str_contains($html,'Cambiar modalidad'),'Validation overview still allows setup changes.');
$validationState=demoSetupState($db,$id);
provisionReject(fn()=>demoSetupSave($db,$id,(int)$validationState['version'],$adminId,'mode',['mode'=>'manual']),'Validación');
provisionReject(fn()=>demoSetupSave($db,$id,(int)$validationState['version'],$adminId,'step',['step'=>'accesos','reviewed'=>'1']),'Validación');
$db->prepare("UPDATE platform_licenses SET state='active' WHERE organization_id=?")->execute([$env['organization_id']]);
provisionReject(fn()=>demoSetupSave($db,$id,(int)demoSetupState($db,$id)['version'],$adminId,'mode',['mode'=>'manual']),'activada');
$db->prepare("UPDATE platform_licenses SET state='pending' WHERE organization_id=?")->execute([$env['organization_id']]);
$browserEnv=getenv();$browserEnv['NEXO_TEST_BASE_URL']=$s['url'];$browserEnv['NEXO_TEST_LOGIN']='commercial@example.test';$browserEnv['NEXO_TEST_PASSWORD']=$password;$browserEnv['NEXO_TEST_REQUEST']=(string)$id;
$p=proc_open(['node',__DIR__.'/commercial-onboarding-ui.js'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes,dirname(__DIR__),$browserEnv,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);provisionCheck(proc_close($p)===0,'Onboarding browser review failed.');
echo "PASS: manual/guided modes, module steps, validation lock, review-only access, catalog writes, ordering, resumption, optimistic concurrency, rollback, repeat saves, tenant isolation and pending activation\n";
require __DIR__.'/commercial-client-setup-checks.php';
if(in_array('--activation',$argv,true))require __DIR__.'/commercial-activation-checks.php';
