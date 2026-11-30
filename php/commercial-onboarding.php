<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-provisioning.php';
require_once __DIR__.'/inventory-repository.php';
require_once __DIR__.'/tax-repository.php';
require_once __DIR__.'/commercial-setup-assignment.php';

function demoSetupSteps(array $environment): array
{
    $modules=json_decode($environment['modules_json'],true,512,JSON_THROW_ON_ERROR);
    $steps=['empresa'=>['name'=>'Empresa'],'monedas'=>['name'=>'Monedas y tasa'],'contactos'=>['name'=>'Contactos']];
    if(array_intersect($modules,['inventario','ventas','compras','venta_directa','compra_directa','restaurante']))$steps['inventario']=['name'=>'Inventario'];
    if(array_intersect($modules,['contabilidad','ventas','compras','venta_directa','compra_directa','restaurante']))$steps['tesoreria']=['name'=>'Cajas y bancos'];
    if(array_intersect($modules,['ventas','venta_directa','restaurante']))$steps['ventas']=['name'=>'Ventas'];
    if(array_intersect($modules,['compras','compra_directa']))$steps['compras']=['name'=>'Compras'];
    if(in_array('restaurante',$modules,true))$steps['restaurante']=['name'=>'Restaurante'];
    if(in_array('venta_directa',$modules,true))$steps['venta_directa']=['name'=>'Ventas directas'];
    if(in_array('compra_directa',$modules,true))$steps['compra_directa']=['name'=>'Compras directas'];
    $steps['accesos']=['name'=>'Usuarios y accesos','help'=>'Revisa la cuenta inicial, sus empresas y los módulos contratados. Los usuarios adicionales y permisos específicos se administran desde Ajustes. Completar este recorrido no activa la licencia.'];return $steps;
}
function demoSetupState(PDO $db,int $request): array
{
    $q=$db->prepare('SELECT * FROM commercial_demo_setup WHERE request_id=?');$q->execute([$request]);$state=$q->fetch()?:['request_id'=>$request,'mode'=>'unselected','version'=>0];
    $q=$db->prepare('SELECT * FROM commercial_demo_setup_steps WHERE request_id=?');$q->execute([$request]);$state['steps']=[];
    foreach($q->fetchAll() as $row)$state['steps'][$row['step_key']]=$row;return $state;
}
function demoSetupRows(PDO $db,string $table,int $company): array
{
    if(!in_array($table,['business_company','accounting_currencies','accounting_currency_settings','accounting_payment_accounts','accounting_payment_methods','accounting_payment_terms','inventory_warehouses','inventory_locations','inventory_categories','business_taxes','restaurant_areas','restaurant_tables'],true))throw new LogicException('Catálogo no permitido.');
    $q=$db->prepare("SELECT * FROM `$table` WHERE ".($table==='business_company'?'id':'company_id').'=? ORDER BY id');$q->execute([$company]);return $q->fetchAll();
}
function demoSetupData(PDO $db,array $environment): array
{
    $company=(int)$environment['company_id'];$data=[];
    foreach(['business_company','accounting_currencies','accounting_currency_settings','accounting_payment_accounts','accounting_payment_methods','accounting_payment_terms','inventory_warehouses','inventory_locations','inventory_categories','business_taxes','restaurant_areas','restaurant_tables'] as $t)$data[$t]=demoSetupRows($db,$t,$company);
    foreach($data['business_company'] as &$c)unset($c['logo_data']);unset($c);
    $data['contact_types']=$db->query('SELECT name FROM contact_types ORDER BY name')->fetchAll();
    $data['contact_document_types']=$db->query('SELECT name FROM contact_document_types ORDER BY name')->fetchAll();return $data;
}
function demoSetupList(array $input,string $key): array
{
    $rows=$input[$key]??[];if(!is_array($rows)||!array_is_list($rows)||count($rows)>30)throw new InvalidArgumentException('Agrega como máximo 30 líneas por sección.');
    foreach($rows as $row)if(!is_array($row)||array_filter($row,static fn($v)=>!is_string($v)))throw new InvalidArgumentException('Revisa los datos de las líneas.');
    return array_values(array_filter($rows,static fn($r)=>array_filter($r,static fn($v)=>trim($v)!=='')));
}
function demoSetupText(array $input,string $key,int $length,bool $required=true): string {return commercialText($input[$key]??'',$length,$required);}
/** Additive writes only. Reusing a name never silently changes an existing configuration. */
function demoSetupInsert(PDO $db,string $table,int $company,array $data,array $identity=['name'],array $defaults=[]): int
{
    $allowed=['accounting_payment_accounts','accounting_payment_terms','inventory_warehouses','inventory_locations','inventory_categories','business_taxes','restaurant_areas','restaurant_tables'];
    if(!in_array($table,$allowed,true))throw new LogicException('Escritura no permitida.');
    $where=implode(' AND ',array_map(static fn($k)=>"`$k` <=> ?",$identity));$q=$db->prepare("SELECT * FROM `$table` WHERE company_id=? AND $where FOR UPDATE");$q->execute([$company,...array_map(static fn($k)=>$data[$k],$identity)]);
    if($row=$q->fetch()) {foreach($data as $key=>$value)if((string)$row[$key] !== (string)$value&&!(is_numeric($row[$key])&&is_numeric($value)&&bccomp((string)$row[$key],(string)$value,2)===0))throw new InvalidArgumentException('Ya existe «'.$data['name'].'» con otra configuración. Edita ese registro desde el sistema o utiliza otro nombre.');return (int)$row['id'];}
    $data+=$defaults;$data['company_id']=$company;$db->prepare("INSERT INTO `$table` (".implode(',',array_keys($data)).') VALUES('.implode(',',array_fill(0,count($data),'?')).')')->execute(array_values($data));return (int)$db->lastInsertId();
}
function demoSetupApply(PDO $db,array $env,string $step,array $input,bool $reviewOnly): array
{
    if(($reviewOnly||in_array($step,['contactos','venta_directa','compra_directa','accesos'],true))&&($input['reviewed']??null)!=='1')throw new InvalidArgumentException('Confirma que revisaste esta sección para continuar.');
    $company=(int)$env['company_id'];$data=demoSetupData($db,$env);$ids=[];
    if(!$reviewOnly)switch($step){
        case 'empresa':
            $fields=validateBusinessCompany($input);$old=$data['business_company'][0];
            if((int)($input['company_version']??0)!==(int)$old['version'])throw new InvalidArgumentException('La empresa cambió en el sistema. Recarga antes de guardar.',409);
            $q=$db->prepare('UPDATE business_company SET '.implode(',',array_map(static fn($k)=>"$k=?",array_keys($fields))).',version=version+1 WHERE id=? AND organization_id=?');$q->execute([...array_values($fields),$company,$env['organization_id']]);break;
        case 'monedas':
            $settings=$data['accounting_currency_settings'][0];if((int)($input['currency_version']??0)!==(int)$settings['version'])throw new InvalidArgumentException('Las monedas cambiaron. Recarga antes de guardar.',409);
            $codes=[];foreach($data['accounting_currencies'] as $c)if($c['active'])$codes[$c['code']]=$c['id'];
            $main=$input['primary_code']??'';$alt=$input['alternate_code']??'';
            if(!is_string($main)||!is_string($alt)||$main===$alt||!isset($codes[$main],$codes[$alt]))throw new InvalidArgumentException('Selecciona dos monedas activas distintas.');
            if($main!==$settings['primary_code']||$alt!==$settings['alternate_code'])foreach(['sales_quotations','purchase_orders','accounting_invoices','accounting_payments','accounting_treasury_documents'] as $t){$q=$db->prepare("SELECT 1 FROM $t WHERE company_id=? LIMIT 1");$q->execute([$company]);if($q->fetchColumn())throw new InvalidArgumentException('La empresa ya tiene operaciones. Cambia sus monedas desde la configuración del sistema.');}
            $rate=accountingExchangeRate($input['rate']??'');
            if($rate!==null){$date=demoSetupText($input,'rate_date',10);$parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);if(!$parsed||$parsed->format('Y-m-d')!==$date)throw new InvalidArgumentException('Indica una fecha de tasa válida.');
                $q=$db->prepare('SELECT rate,source FROM accounting_currency_rates WHERE company_id=? AND currency_id=? AND base_currency_id=? AND rate_date=? FOR UPDATE');$q->execute([$company,$codes[$alt],$codes[$main],$date]);$old=$q->fetch();
                if($old&&bccomp($old['rate'],$rate,2)!==0)throw new InvalidArgumentException('Ya existe una tasa diferente para esa fecha. Revísala desde Monedas antes de cambiarla.');
                if(!$old)$db->prepare("INSERT INTO accounting_currency_rates(company_id,currency_id,base_currency_id,rate_date,rate,source) VALUES(?,?,?,?,?,'manual')")->execute([$company,$codes[$alt],$codes[$main],$date,$rate]);
            }
            $rate=currencyRateSnapshot($db,$main,$alt,platformToday(),$company)['rate']??null;
            $db->prepare('UPDATE accounting_currency_settings SET primary_code=?,alternate_code=?,exchange_rate=?,version=version+1 WHERE company_id=? AND id=1')->execute([$main,$alt,$rate,$company]);break;
        case 'tesoreria':
            $codes=array_column(array_filter($data['accounting_currencies'],static fn($c)=>$c['active']),'code');foreach(demoSetupList($input,'accounts') as $row){$name=demoSetupText($row,'name',120);$type=$row['account_type']??'';$currency=$row['currency_code']??'';if(!in_array($type,['cash','bank'],true)||!in_array($currency,$codes,true))throw new InvalidArgumentException('Selecciona el tipo de cuenta y una moneda de esta empresa.');$ids[]=demoSetupInsert($db,'accounting_payment_accounts',$company,['name'=>$name,'account_type'=>$type,'currency_code'=>$currency]);}break;
        case 'inventario':
            foreach(demoSetupList($input,'warehouses') as $row){$name=demoSetupText($row,'name',160);$location=demoSetupText($row,'location',160);$warehouse=demoSetupInsert($db,'inventory_warehouses',$company,['name'=>$name]);$ids[]=$warehouse;$ids[]=demoSetupInsert($db,'inventory_locations',$company,['name'=>$location,'warehouse_id'=>$warehouse,'parent_id'=>null,'location_type'=>'internal'],['name','warehouse_id','parent_id']);}
            foreach(demoSetupList($input,'categories') as $row){[$category,$errors]=validateInventoryCategory($row,$data['inventory_categories'],null);if($errors)throw new InvalidArgumentException(implode(' ',$errors));$ids[]=demoSetupInsert($db,'inventory_categories',$company,$category,['name','parent_id']);}break;
        case 'ventas': case 'compras':
            if($step==='ventas')foreach(demoSetupList($input,'terms') as $row){$name=demoSetupText($row,'name',120);$days=filter_var($row['days']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>3650]]);if($days===false)throw new InvalidArgumentException('Los días del término de pago deben ser enteros entre 0 y 3650.');$ids[]=demoSetupInsert($db,'accounting_payment_terms',$company,['name'=>$name,'days'=>$days]);}
            foreach(demoSetupList($input,'taxes') as $row){[$tax,$errors]=validateBusinessTax($row);if($errors)throw new InvalidArgumentException(implode(' ',$errors));$tax['module_key']=$step;$ids[]=demoSetupInsert($db,'business_taxes',$company,$tax,['name','module_key']);}break;
        case 'restaurante':
            foreach(demoSetupList($input,'tables') as $row){$area=demoSetupText($row,'area',100);$name=demoSetupText($row,'name',60);$capacity=filter_var($row['capacity']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);if($capacity===false)throw new InvalidArgumentException('La capacidad de la mesa debe estar entre 1 y 100.');$areaId=demoSetupInsert($db,'restaurant_areas',$company,['name'=>$area,'active'=>1]);
                $q=$db->prepare('SELECT position_x,position_y FROM restaurant_tables WHERE company_id=? AND area_id=? AND active=1');$q->execute([$company,$areaId]);$used=[];foreach($q->fetchAll() as $table)$used[$table['position_x'].':'.$table['position_y']]=true;
                $position=[];for($slot=0;$slot<120;$slot++){ $x=$slot%6+1;$y=intdiv($slot,6)+1;if(!isset($used[$x.':'.$y])){$position=['position_x'=>$x,'position_y'=>$y];break;}}
                if(!$position){$q=$db->prepare('SELECT id FROM restaurant_tables WHERE company_id=? AND area_id=? AND name=?');$q->execute([$company,$areaId,$name]);if(!$q->fetchColumn())throw new InvalidArgumentException('El área no tiene más posiciones libres. Crea otra área.');}
                $ids[]=demoSetupInsert($db,'restaurant_tables',$company,['name'=>$name,'area_id'=>$areaId,'capacity'=>$capacity,'active'=>1],['area_id','name'],$position);}break;
    }
    // Minimum per-step checks, not the final operational validation of phase 8.
    $data=demoSetupData($db,$env);
    if($step==='inventario'||in_array($step,['venta_directa','compra_directa'],true)) {
        if(!array_filter($data['inventory_locations'],static fn($l)=>$l['location_type']==='internal'&&$l['warehouse_id']))throw new InvalidArgumentException('Crea al menos un almacén con ubicación interna antes de continuar.');
    }
    if($step==='tesoreria'&&!$data['accounting_payment_accounts'])throw new InvalidArgumentException('Crea al menos una caja o banco.');
    if($step==='restaurante'&&!$data['restaurant_tables'])throw new InvalidArgumentException('Crea al menos un área con una mesa antes de continuar.');
    if($step==='accesos'){$u=loadAuthUser($db,(int)$env['user_id']);if(!$u||!$u['active']||(int)$u['organization_id']!==(int)$env['organization_id'])throw new InvalidArgumentException('Revisa el usuario inicial y sus accesos antes de continuar.');}
    return ['record_ids'=>$ids,'review_only'=>$reviewOnly];
}
function demoSetupSave(PDO $db,int $request,int $version,int $admin,string $action,array $input,?int $portalClient=null): array
{
    $context=$db->query('SELECT @nexo_company_id AS company_id,@nexo_actor_id AS actor_id')->fetch();$db->beginTransaction();
    try{
        authLockState($db);
        if($portalClient!==null){
            if(!in_array($action,['step','reopen'],true)||!demoClientSetupAllowed($db,$request,$portalClient,true))throw new InvalidArgumentException('No tienes permiso para configurar este ambiente.',403);
            // Legacy progress columns retain the delegating administrator. The activity log records the actual portal actor.
            $admin=(int)demoSetupAssignment($db,$request)['assigned_by'];
        }else{
            $q=$db->prepare('SELECT id FROM commercial_admin_accounts WHERE id=? AND active=1 FOR UPDATE');$q->execute([$admin]);if(!$q->fetchColumn())throw new InvalidArgumentException('Administración comercial no autorizada.',403);
        }
        $q=$db->prepare("SELECT id,setup_preference FROM commercial_demo_requests WHERE id=? AND status='approved' FOR UPDATE");$q->execute([$request]);$requestRecord=$q->fetch();if(!$requestRecord)throw new InvalidArgumentException('La solicitud debe estar aprobada.',409);
        $env=commercialEnvironment($db,$request);if(!$env)throw new InvalidArgumentException('Primero crea el ambiente.',409);
        $l=platformLicense($db,(int)$env['organization_id'],true);if($l['state']!=='pending')throw new InvalidArgumentException('La licencia ya fue activada o suspendida. Modifica sus parámetros desde el sistema.',409);
        $state=demoSetupState($db,$request);if((int)$state['version']!==$version)throw new InvalidArgumentException('La configuración cambió en otra ventana. Recarga antes de guardar.',409);
        $steps=demoSetupSteps($env);
        if(in_array($action,['mode','step'],true)&&count(array_intersect(array_keys($steps),array_keys($state['steps'])))===count($steps))
            throw new InvalidArgumentException('La configuración llegó a Validación y quedó bloqueada. Solo se permite revisar y activar la demo.',409);
        if($action==='assignment'){
            if($portalClient!==null)throw new InvalidArgumentException('Solo administración puede confirmar al responsable.',403);
            if($state['steps'])throw new InvalidArgumentException('La configuración ya comenzó. El responsable no se puede cambiar.',409);
            $assignee=$input['configured_by']??'';
            if(!in_array($assignee,['admin','client'],true))throw new InvalidArgumentException('Selecciona quién configurará el ambiente.');
            if($assignee==='client'){
                $q=$db->prepare('SELECT p.id FROM commercial_demo_requests r JOIN commercial_portal_accounts p ON p.id=r.portal_account_id WHERE r.id=? AND p.active=1');$q->execute([$request]);
                if(!$q->fetchColumn())throw new InvalidArgumentException('La cuenta del cliente no está activa.');
            }
            $previous=demoSetupAssignment($db,$request)['configured_by']??'admin';
            $mode=$assignee==='client'?'guided':($previous===$assignee?$state['mode']:'unselected');
            $db->prepare('INSERT INTO commercial_demo_setup_assignment(request_id,configured_by,assigned_by) VALUES(?,?,?) ON DUPLICATE KEY UPDATE configured_by=VALUES(configured_by),assigned_by=VALUES(assigned_by)')->execute([$request,$assignee,$admin]);
        }
        elseif($action==='reopen'){
            $assignment=demoSetupAssignment($db,$request);
            if($portalClient===null&&($assignment['configured_by']??'admin')==='client')throw new InvalidArgumentException('Solo el cliente responsable puede reabrir sus pasos.',403);
            if($state['mode']!=='guided'||count(array_intersect(array_keys($steps),array_keys($state['steps'])))!==count($steps))throw new InvalidArgumentException('La configuración ya está abierta o no utiliza el asistente.',409);
            $step=$input['step']??'';if(!is_string($step)||!isset($steps[$step]))throw new InvalidArgumentException('Selecciona un paso válido para corregir.');
            // Only the review marker is reopened. Company records and all other completed steps are retained.
            $db->prepare('DELETE FROM commercial_demo_setup_steps WHERE request_id=? AND step_key=?')->execute([$request,$step]);
            $mode=$state['mode'];
        }
        elseif($action==='mode'){
            $mode=$input['mode']??'';if(!in_array($mode,['manual','guided'],true))throw new InvalidArgumentException('Selecciona configuración manual o asistida.');
            $assignment=demoSetupAssignment($db,$request);
            $assignee=$assignment['configured_by']??(in_array($requestRecord['setup_preference'],['admin','client'],true)?$requestRecord['setup_preference']:'admin');
            if(!in_array($assignee,['admin','client'],true))throw new InvalidArgumentException('Selecciona quién configurará el ambiente.');
            if(array_key_exists('configured_by',$input)&&$input['configured_by']!==$assignee)
                throw new InvalidArgumentException('El responsable quedó definido en la solicitud y no se puede cambiar.',409);
            if($assignee==='client'){
                $q=$db->prepare('SELECT p.id FROM commercial_demo_requests r JOIN commercial_portal_accounts p ON p.id=r.portal_account_id WHERE r.id=? AND p.active=1');$q->execute([$request]);
                if(!$q->fetchColumn())throw new InvalidArgumentException('La solicitud necesita una cuenta de cliente activa.');
                if($mode!=='guided')throw new InvalidArgumentException('El cliente eligió configurar el ambiente; la modalidad asistida es obligatoria.',409);
            }
            if(!$assignment)$db->prepare('INSERT INTO commercial_demo_setup_assignment(request_id,configured_by,assigned_by) VALUES(?,?,?)')->execute([$request,$assignee,$admin]);
        }
        elseif($action==='step'){
            if($portalClient===null&&(demoSetupAssignment($db,$request)['configured_by']??'admin')==='client')throw new InvalidArgumentException('La configuración está a cargo del cliente. Administración solo puede revisar y activar.',403);
            $mode=$state['mode'];if(!in_array($mode,['manual','guided'],true))throw new InvalidArgumentException('Elige primero el modo de configuración.');
            if($mode==='manual')throw new InvalidArgumentException('La modalidad manual no utiliza los pasos del asistente. Activa la demo y completa la configuración desde el ERP.',409);
            $step=$input['step']??'';$steps=demoSetupSteps($env);if(!is_string($step)||!isset($steps[$step]))throw new InvalidArgumentException('Paso no disponible para esta licencia.',403);
            foreach(array_keys($steps) as $key){if($key===$step)break;if(!isset($state['steps'][$key]))throw new InvalidArgumentException('Completa primero los pasos anteriores.',409);}
            $db->exec('SET @nexo_company_id='.(int)$env['company_id'].', @nexo_actor_id=NULL');
            $summary=demoSetupApply($db,$env,$step,$input,$mode==='manual');
            $db->prepare('INSERT INTO commercial_demo_setup_steps(request_id,step_key,summary_json,updated_by) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE summary_json=VALUES(summary_json),updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP')->execute([$request,$step,json_encode($summary,JSON_THROW_ON_ERROR),$admin]);
        }else throw new InvalidArgumentException('Acción no disponible.');
        $db->prepare('INSERT INTO commercial_demo_setup(request_id,mode,version,updated_by) VALUES(?,?,1,?) ON DUPLICATE KEY UPDATE mode=VALUES(mode),version=version+1,updated_by=VALUES(updated_by)')->execute([$request,$mode,$admin]);
        $db->prepare('INSERT INTO commercial_demo_setup_activity(request_id,actor_side,actor_id,action_key,step_key) VALUES(?,?,?,?,?)')->execute([$request,$portalClient===null?'admin':'client',$portalClient??$admin,$action,in_array($action,['step','reopen'],true)?$step:null]);
        $result=demoSetupState($db,$request);
        if($action==='assignment')commercialWorkflowNotice($db,$request,'client','assignment_updated','assignment:'.$result['version'],$assignee==='client'?'Administración te asignó la configuración del ambiente. Continúa con el asistente desde tu solicitud.':'Administración se encargará de configurar y activar tu ambiente. Puedes consultar el avance desde tu solicitud.');
        if($portalClient!==null&&$action==='step'&&count(array_intersect(array_keys($steps),array_keys($result['steps'])))===count($steps))
            commercialWorkflowNotice($db,$request,'admin','configuration_ready','configuration-ready:'.$result['version'],'El cliente completó la configuración de su ambiente. Ya puedes revisar su avance; el cliente validará y activará su demostración.');
        $db->commit();return $result;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    finally{$db->exec('SET @nexo_company_id='.($context['company_id']===null?'NULL':(int)$context['company_id']).', @nexo_actor_id='.($context['actor_id']===null?'NULL':(int)$context['actor_id']));}
}
