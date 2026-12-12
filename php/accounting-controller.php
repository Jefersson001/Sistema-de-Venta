<?php
declare(strict_types=1);
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/module-page.php';

function accountingEscape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function accountingId(mixed $value): ?int
{
    if (! is_scalar($value)) { return null; }
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $id === false ? null : $id;
}

function renderAccountingConfiguration(): void
{
    if (is_string($_GET['section'] ?? null) && in_array($_GET['section'], ['currencies','currency_settings'],true)) { require_once __DIR__.'/currency-controller.php'; renderCurrencyConfiguration($_GET['section']); return; }
    if(is_string($_GET['section']??null)&&in_array($_GET['section'],['accounts','methods','concepts','currencies'],true)) { require_once __DIR__.'/payment-configuration-controller.php';renderPaymentConfiguration($_GET['section']);return; }
    if(($_GET['section']??null)==='fiscal'){renderFiscalConfiguration();return;}
    if(($_GET['section']??null)==='withholding'){renderWithholdingConfiguration();return;}
    if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
    $_SESSION['accounting_csrf'] ??= bin2hex(random_bytes(32));
    $config = require __DIR__ . '/config/database.php';
    $page = ['available' => false, 'errors' => [], 'record' => [], 'view' => 'home',
        'csrf' => $_SESSION['accounting_csrf'], 'flash' => $_SESSION['accounting_flash'] ?? null,
        'databaseStatus' => ['connected' => false, 'database' => $config['database'], 'error' => null]];
    unset($_SESSION['accounting_flash']);
    try {
        $db = createDatabaseConnection();
        $page['databaseStatus']['connected'] = true;
        $page['available'] = true;
        $section = $_GET['section'] ?? null;
        $id = accountingId($_GET['id'] ?? null);
        if (($section !== null && $section !== 'payment_terms')
            || ($section === null && (isset($_GET['id']) || isset($_GET['new'])))
            || (isset($_GET['id']) && ! $id)) {
            http_response_code(404); $page['available'] = false; $page['errors'][] = 'La página solicitada no existe.';
        }
        $page['view'] = $section === null ? 'home' : ($id || isset($_GET['new']) ? 'form' : 'list');
        if ($id && $page['available']) {
            $statement = $db->prepare('SELECT id, name, days FROM accounting_payment_terms WHERE id = ?');
            $statement->execute([$id]); $page['record'] = $statement->fetch() ?: [];
            if (! $page['record']) { http_response_code(404); $page['available'] = false; $page['errors'][] = 'El término de pago no existe.'; }
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page['available']) {
            $token = $_POST['csrf'] ?? null;
            if (! is_string($token) || ! hash_equals($page['csrf'], $token)) {
                http_response_code(403); $page['errors'][] = 'La sesión del formulario no es válida. Recarga la página.';
            } elseif ($page['view'] !== 'form' || ($_POST['action'] ?? '') !== 'save_payment_term') {
                http_response_code(400); $page['errors'][] = 'La operación solicitada no es válida.';
            } else {
                $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
                $days=filter_var($_POST['days']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>36500]]);
                $page['record'] = ['name' => $name, 'days' => $days===false?0:$days] + ($id ? ['id' => $id] : []);
                if ($days===false || $name === '' || mb_strlen($name, 'UTF-8') > 120) {
                    $page['errors'][] = 'Escribe un nombre de entre 1 y 120 caracteres.';
                } else {
                    try {
                        $sql = $id ? 'UPDATE accounting_payment_terms SET name = :name, days = :days WHERE id = :id'
                            : 'INSERT INTO accounting_payment_terms (name,days) VALUES (:name,:days)';
                        $db->prepare($sql)->execute(['name' => $name, 'days' => $days] + ($id ? ['id' => $id] : []));
                        $_SESSION['accounting_flash'] = 'Término de pago guardado correctamente.';
                        header('Location: configuracion.php?section=payment_terms', true, 303); exit;
                    } catch (PDOException $exception) {
                        if (($exception->errorInfo[1] ?? null) !== 1062) { throw $exception; }
                        $page['errors'][] = 'Ya existe un término de pago con ese nombre.';
                    }
                }
            }
        }
        $page['search'] = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 120, 'UTF-8') : '';
        $where = $page['search'] === '' ? '' : ' WHERE name LIKE :search';
        $params = $where === '' ? [] : ['search' => '%' . $page['search'] . '%'];
        $count = $db->prepare('SELECT COUNT(*) FROM accounting_payment_terms' . $where);
        $count->execute($params); $page['total'] = (int) $count->fetchColumn();
        $page['pages'] = max(1, (int) ceil($page['total'] / 20));
        $page['currentPage'] = min(accountingId($_GET['page'] ?? null) ?? 1, $page['pages']);
        $list = $db->prepare('SELECT id, name FROM accounting_payment_terms' . $where . ' ORDER BY name, id LIMIT 20 OFFSET ' . (($page['currentPage'] - 1) * 20));
        $list->execute($params); $page['terms'] = $list->fetchAll();
    } catch (PDOException $exception) {
        error_log('Contabilidad: ' . $exception->getMessage()); http_response_code(503); $page['available'] = false;
        $page['errors'][] = 'No se pudieron cargar los términos de pago. Verifica la conexión y la instalación de Contabilidad.';
    }
    renderModulePage('contabilidad', true, $page);
}

function renderFiscalConfiguration(): void
{
    require_once __DIR__.'/fiscal-numbers.php';
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $_SESSION['accounting_csrf'] ??= bin2hex(random_bytes(32));
    $config = require __DIR__ . '/config/database.php';
    $page=['available'=>false,'errors'=>[],'view'=>'fiscal','csrf'=>$_SESSION['accounting_csrf'],'flash'=>$_SESSION['accounting_flash']??null,'record'=>FISCAL_DEFAULTS,
        'databaseStatus'=>['connected'=>false,'database'=>$config['database'],'error'=>null]];
    unset($_SESSION['accounting_flash']);
    try{
        $db=createDatabaseConnection();$page['databaseStatus']['connected']=true;
        if(!fiscalTablesReady($db)){http_response_code(503);$page['errors'][]='Falta aplicar la migración de datos fiscales.';renderModulePage('contabilidad',true,$page);return;}
        $page['available']=true;$page['record']=fiscalSettings($db);
        if($_SERVER['REQUEST_METHOD']==='POST'){
            if(!is_string($_POST['csrf']??null)||!hash_equals($page['csrf'],$_POST['csrf'])){http_response_code(403);$page['errors'][]='La sesión del formulario no es válida. Recarga la página.';}
            elseif(($_POST['action']??'')!=='save_fiscal_numbering'){http_response_code(400);$page['errors'][]='La operación solicitada no es válida.';}
            else{
                [$data,$errors]=fiscalReadSettings($_POST);$page['errors']=$errors;$page['record']=$data+['version'=>$page['record']['version']];
                if(!$errors){
                    try{fiscalSaveSettings($db,$data,(int)($_POST['version']??-1));$_SESSION['accounting_flash']='Numeración fiscal guardada.';header('Location: configuracion.php?section=fiscal',true,303);exit;}
                    catch(InvalidArgumentException $e){$page['errors'][]=$e->getMessage();}
                }
            }
        }
        $q=$db->prepare("SELECT control_number,name,invoice_date FROM accounting_invoices WHERE control_number IS NOT NULL ORDER BY id DESC LIMIT 1");$q->execute();$page['last']=$q->fetch()?:null;
        $r=$page['record'];$page['preview']=fiscalFormatControl((string)$r['control_prefix'],max(1,(int)$r['control_next']),(int)$r['control_digits']);
    }catch(PDOException $e){error_log('Numeración fiscal: '.$e->getMessage());http_response_code(503);$page['available']=false;$page['errors'][]='No se pudo cargar la numeración fiscal.';}
    renderModulePage('contabilidad',true,$page);
}

function renderWithholdingConfiguration(): void
{
    require_once __DIR__.'/withholdings.php';
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $_SESSION['accounting_csrf'] ??= bin2hex(random_bytes(32));
    $config = require __DIR__ . '/config/database.php';
    $page=['available'=>false,'errors'=>[],'view'=>'withholding','csrf'=>$_SESSION['accounting_csrf'],'flash'=>$_SESSION['accounting_flash']??null,'record'=>WITHHOLDING_DEFAULTS+['version'=>0],'concepts'=>[],
        'databaseStatus'=>['connected'=>false,'database'=>$config['database'],'error'=>null]];
    unset($_SESSION['accounting_flash']);
    try{
        $db=createDatabaseConnection();$page['databaseStatus']['connected']=true;
        if(!withholdingReady($db)){http_response_code(503);$page['errors'][]='Falta aplicar la migración de retenciones e IGTF.';renderModulePage('contabilidad',true,$page);return;}
        $page['available']=true;$page['record']=withholdingSettings($db);
        if($_SERVER['REQUEST_METHOD']==='POST'){
            $action=$_POST['action']??'';
            if(!is_string($_POST['csrf']??null)||!hash_equals($page['csrf'],$_POST['csrf'])){http_response_code(403);$page['errors'][]='La sesión del formulario no es válida. Recarga la página.';}
            elseif($action==='save_withholding_settings'){
                [$data,$errors]=withholdingReadSettings($_POST);$page['errors']=$errors;$page['record']=$data+['version'=>$page['record']['version']];
                if(!$errors){
                    try{withholdingSaveSettings($db,$data,(int)($_POST['version']??-1));$_SESSION['accounting_flash']='Configuración de retenciones e IGTF guardada.';header('Location: configuracion.php?section=withholding',true,303);exit;}
                    catch(InvalidArgumentException $e){$page['errors'][]=$e->getMessage();}
                }
            }elseif($action==='save_islr_concept'){
                try{islrConceptSave($db,$_POST,salesId($_POST['concept_id']??null));$_SESSION['accounting_flash']='Concepto de ISLR guardado.';header('Location: configuracion.php?section=withholding#islr-concepts',true,303);exit;}
                catch(InvalidArgumentException $e){$page['errors'][]=$e->getMessage();}
            }else{http_response_code(400);$page['errors'][]='La operación solicitada no es válida.';}
        }
        $page['concepts']=islrConcepts($db);
        $r=$page['record'];$today=commerceToday();
        $page['preview']=['vat'=>withholdingFormatNumber($today,max(1,(int)$r['vat_next'])),'islr'=>withholdingFormatNumber($today,max(1,(int)$r['islr_next']))];
    }catch(PDOException $e){error_log('Retenciones: '.$e->getMessage());http_response_code(503);$page['available']=false;$page['errors'][]='No se pudo cargar la configuración de retenciones.';}
    renderModulePage('contabilidad',true,$page);
}

