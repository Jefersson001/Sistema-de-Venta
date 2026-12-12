<?php
declare(strict_types=1);
require_once __DIR__.'/module-page.php';
require_once __DIR__.'/direct-purchases-repository.php';

function renderDirectPurchases(): void {
    authPrivacyHeaders();$db=createDatabaseConnection();$id=accessId($_GET['id']??null);
    if(isset($_GET['id'])&&!$id)authStop(404,'Compra no disponible.');
    if(!in_array($_SERVER['REQUEST_METHOD'],['GET','POST'],true))authStop(405,'Método no admitido.');
    $page=['errors'=>[],'input'=>[],'key'=>bin2hex(random_bytes(32)),'detail'=>null,'rows'=>[],'lines'=>[],'catalogs'=>[]];
    try{
        if($_SERVER['REQUEST_METHOD']==='POST'){
            $page['input']=array_filter($_POST,'is_string');
            $page['return_quantities']=is_array($_POST['quantities']??null)?$_POST['quantities']:[];
            if($id&&($_POST['action']??'')==='direct_purchase_payment'){directPurchasePayment($db,$id,$_POST,$_FILES);header('Location: index.php?id='.$id.'&payment_registered=1',true,303);return;}
            if($id&&($_POST['action']??'')==='direct_purchase_return'){directPurchaseReturn($db,$id,$_POST);header('Location: index.php?id='.$id.'&returned=1',true,303);return;}
            if(($_POST['action']??'')!=='direct_purchase')throw new InvalidArgumentException('Acción no válida.');
            if(!is_string($_POST['lines_json']??null)||strlen($_POST['lines_json'])>200000)throw new InvalidArgumentException('El carrito no es válido.');
            $input=$_POST;
            try{$input['lines']=json_decode($input['lines_json'],true,12,JSON_THROW_ON_ERROR);}catch(JsonException){throw new InvalidArgumentException('No se pudo leer el carrito.');}
            $id=directPurchaseCheckout($db,$input);header('Location: index.php?id='.$id,true,303);return;
        }
    }catch(InvalidArgumentException $e){http_response_code(in_array($e->getCode(),[403,409],true)?$e->getCode():422);$page['errors'][]=$e->getMessage();}
    catch(Throwable $e){error_log('Compra directa: '.$e->getMessage());http_response_code(503);$page['errors'][]=$id?'No se pudo completar la operación. Revisa su estado antes de reintentar.':'No se pudo completar la compra. Reintenta con el mismo carrito para evitar duplicados.';}
    $page['filters']=['q'=>is_string($_GET['q']??null)?mb_substr(trim($_GET['q']),0,160):'','supplier_id'=>accessId($_GET['supplier_id']??null),'status'=>is_string($_GET['status']??null)?$_GET['status']:'all','date_from'=>is_string($_GET['date_from']??null)?$_GET['date_from']:'','date_to'=>is_string($_GET['date_to']??null)?$_GET['date_to']:''];
    $where=['d.company_id=?',permissionWhere('compra_directa.purchases','d')];$params=[companyActiveId()];$f=$page['filters'];
    if($f['q']!==''){$where[]='(p.name LIKE ? OR i.name LIKE ? OR c.name LIKE ?)';array_push($params,...array_fill(0,3,'%'.$f['q'].'%'));}
    if($f['supplier_id']){$where[]='p.supplier_id=?';$params[]=$f['supplier_id'];}
    foreach(['date_from'=>'>=','date_to'=>'<='] as $field=>$operator)if($f[$field]!==''){$date=DateTimeImmutable::createFromFormat('!Y-m-d',$f[$field]);if(!$date||$date->format('Y-m-d')!==$f[$field]){http_response_code(422);$page['errors'][]='Fecha de filtro no válida.';}else{$where[]='p.order_date '.$operator.' ?';$params[]=$f[$field];}}
    if($f['status']==='overdue'){$where[]="i.status='posted' AND i.payment_state IN ('not_paid','in_payment','partial') AND i.due_date<?";$params[]=commerceToday();}
    elseif($f['status']==='sent')$where[]="i.status='posted' AND i.sent_at IS NOT NULL";
    elseif(isset(invoiceStatuses()[$f['status']])){$where[]='i.status=?';$params[]=$f['status'];}
    elseif(isset(invoicePaymentStates()[$f['status']])){$where[]="i.status='posted' AND i.payment_state=?";$params[]=$f['status'];}
    else $page['filters']['status']='all';
    $from=' FROM direct_purchase_checkouts d JOIN purchase_orders p ON p.id=d.purchase_id JOIN contacts c ON c.id=p.supplier_id JOIN accounting_invoices i ON i.id=d.invoice_id WHERE '.implode(' AND ',$where);
    $q=$db->prepare('SELECT COUNT(*)'.$from);$q->execute($params);$page['total']=(int)$q->fetchColumn();$page['pages']=max(1,(int)ceil($page['total']/25));$page['current_page']=min(accessId($_GET['page']??null)??1,$page['pages']);
    $q=$db->prepare('SELECT d.*,p.name,i.name AS invoice_name,i.currency_code,i.total_amount,p.order_date,c.name AS supplier_name,c.phone AS supplier_phone,i.status AS invoice_status,i.due_date,i.payment_state'.$from.' ORDER BY d.id DESC LIMIT 25 OFFSET '.(($page['current_page']-1)*25));$q->execute($params);$page['rows']=$q->fetchAll();
    $page['suppliers']=permissionFilterContacts($db->query("SELECT c.* FROM contacts c JOIN contact_types t ON t.id=c.type_id WHERE c.company_id=".companyActiveId()." AND t.system_key='supplier' ORDER BY c.name")->fetchAll());
    if($id){
        permissionRequire('compra_directa.purchases','read',$id);
        $q=$db->prepare('SELECT d.*,p.name,p.currency_code,p.total_amount,p.order_date,c.name AS supplier_name,c.phone AS supplier_phone,i.name AS invoice_name,i.due_date,i.payment_state FROM direct_purchase_checkouts d JOIN purchase_orders p ON p.id=d.purchase_id JOIN contacts c ON c.id=p.supplier_id JOIN accounting_invoices i ON i.id=d.invoice_id WHERE d.id=? AND d.company_id=?');$q->execute([$id,companyActiveId()]);$page['detail']=$q->fetch();if(!$page['detail'])authStop(404,'Compra no disponible.');
        $page['lines']=loadPurchaseOrder($db,(int)$page['detail']['purchase_id'])['lines'];
        $page['invoice']=directPurchaseRecord($db,$id);$page['payments']=invoicePaymentDetails($db,(int)$page['invoice']['id']);$page['debt']=paymentDebtPosition($db,$page['invoice'],$page['payments']);
        $page['settings']=accountingCurrencies($db);$page['accounts']=$db->query("SELECT id,name,currency_code FROM accounting_payment_accounts WHERE account_type<>'withholding' AND company_id=".companyActiveId().' ORDER BY name')->fetchAll();$page['methods']=$db->query('SELECT id,name FROM accounting_payment_methods WHERE company_id='.companyActiveId().' ORDER BY name')->fetchAll();
        $page['returnable']=directPurchaseReturnable($db,$page['invoice']);
        $q=$db->prepare("SELECT a.*,c.name AS credit_name,o.name AS operation_name FROM direct_purchase_actions a LEFT JOIN accounting_invoices c ON c.id=a.credit_id LEFT JOIN inventory_operations o ON o.id=a.operation_id WHERE a.checkout_id=? AND a.action_kind='return' ORDER BY a.id DESC");$q->execute([$id]);$page['returns']=$q->fetchAll();
    }elseif(($_GET['view']??'')!=='history'){$page['catalogs']=directPurchaseCatalogs($db);}
    $modules=require __DIR__.'/config/modules.php';$module=$modules['compra_directa'];$moduleKey='compra_directa';$databaseStatus=getDatabaseStatus();
    ob_start();require dirname(__DIR__).'/html/direct-purchases/page.php';echo permissionRenderHtml(ob_get_clean());
}
