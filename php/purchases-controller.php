<?php
declare(strict_types=1);
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/commerce-repository.php';
require_once __DIR__ . '/module-page.php';
require_once __DIR__.'/dashboard-repository.php';

function renderPurchaseOrders(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $_SESSION['purchase_csrf'] ??= bin2hex(random_bytes(32));
    $config = require __DIR__ . '/config/database.php';
    $page = ['area' => 'purchase_order', 'available' => false, 'errors' => [], 'view' => 'list', 'csrf' => $_SESSION['purchase_csrf'],
        'flash' => $_SESSION['purchase_flash'] ?? null, 'databaseStatus' => ['connected' => false, 'database' => $config['database'], 'error' => null]];
    unset($_SESSION['purchase_flash']);
    try {
        $db = createDatabaseConnection(); $page['databaseStatus']['connected'] = true; $page['available'] = true;
        $id = salesId($_GET['id'] ?? null); $page['view'] = $id || isset($_GET['new']) ? 'form' : 'list';
        $existing = $id ? loadPurchaseOrder($db, $id) : null;
        if (isset($_GET['id']) && (! $id || ! $existing)) { http_response_code(404); $page['available'] = false; $page['errors'][] = 'La orden de compra no existe.'; }
        $page['record'] = $existing ?? ['name' => 'Nuevo', 'status' => 'draft', 'order_type' => 'receipt', 'version' => 0, 'order_date' => commerceToday(), 'lines' => [], 'base_amount' => '0.00', 'total_amount' => '0.00'];
        if ($page['view'] === 'form' && $page['available']) {
            $page['catalogs'] = loadPurchaseCatalogs($db, $existing);
            if(!$existing)$page['record']['currency_code']=$page['catalogs']['settings']['primary_code'];
            $page['documentKind'] = 'purchase'; $page['links'] = $id ? commerceLinks($db, 'purchase', $id) : null;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page['available']) {
            if (! is_string($_POST['csrf'] ?? null) || ! hash_equals($page['csrf'], $_POST['csrf'])) { http_response_code(403); $page['errors'][] = 'La sesión del formulario no es válida. Recarga la página.'; }
            elseif ($page['view'] !== 'form') { http_response_code(400); $page['errors'][] = 'La operación no es válida.'; }
            else {
                $action = $_POST['action'] ?? '';
                try {
                    if ($action === 'save_purchase') {
                        [$data, $lines, $page['errors']] = validatePurchaseOrder($_POST, $page['catalogs'], $existing);
                        $page['record'] = $data + ['lines' => $lines] + $page['record'];
                        if (! $page['errors']) { $id = savePurchaseOrder($db, $data, $lines, $id, salesId($_POST['version'] ?? null)); $_SESSION['purchase_flash'] = 'Solicitud guardada correctamente.'; header('Location: index.php?id=' . $id, true, 303); exit; }
                    } elseif ($id && in_array($action, ['mark_sent', 'confirm_purchase', 'cancel_purchase'], true)) {
                        transitionPurchaseOrder($db, $id, salesId($_POST['version'] ?? null), match ($action) { 'mark_sent' => 'sent', 'cancel_purchase' => 'cancel', default => 'purchase' });
                        $_SESSION['purchase_flash'] = match ($action) { 'mark_sent' => 'Solicitud marcada como enviada.', 'cancel_purchase' => 'Orden de compra cancelada.', default => 'Orden de compra confirmada.' };
                        header('Location: index.php?id=' . $id, true, 303); exit;
                    } elseif ($id && $action === 'create_receipt') {
                        $operationId = createPurchaseReceipt($db, $id);permissionRedirectDocument(authBasePath().'/modules/inventario/operaciones.php?type=receipt&id='.$operationId,'index.php?id='.$id,'purchase_flash');
                    } elseif ($id && $action === 'create_invoice') {
                        $invoiceId = createCommerceInvoice($db, 'purchase', $id);permissionRedirectDocument(authBasePath().'/modules/contabilidad/index.php?type=supplier&id='.$invoiceId,'index.php?id='.$id,'purchase_flash');
                    } else { http_response_code(400); $page['errors'][] = 'La operación solicitada no es válida.'; }
                } catch (InvalidArgumentException $exception) { $page['errors'][] = $exception->getMessage(); }
            }
        }
        if ($page['view'] === 'list' && $page['available']) {
            $page['search'] = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 160) : '';
            $page['statusFilter'] = is_string($_GET['status'] ?? null) && isset(purchaseStatuses()[$_GET['status']]) ? $_GET['status'] : 'all';
            $where = [permissionWhere('compras.orders','o')]; $params = [];
            $page['supplierFilter']=salesId($_GET['supplier_id']??null);
            $page['dateFrom']=is_string($_GET['date_from']??null)?$_GET['date_from']:'';
            $page['dateTo']=is_string($_GET['date_to']??null)?$_GET['date_to']:'';
            $page['progressFilter']=in_array($_GET['progress']??'',['receipt','invoice'],true)?$_GET['progress']:'';
            if($page['supplierFilter']){$where[]='o.supplier_id=:supplier_id';$params['supplier_id']=$page['supplierFilter'];}
            foreach(['dateFrom'=>'>=','dateTo'=>'<='] as $key=>$operator){$date=$page[$key];if($date!==''){
                $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
                if(!$parsed||$parsed->format('Y-m-d')!==$date){http_response_code(422);$page['errors'][]='Fecha de filtro no válida.';$page[$key]='';continue;}
                $where[]='o.order_date '.$operator.' :'.$key;$params[$key]=$date;
            }}
            $page['suppliers']=permissionFilterContacts($db->query("SELECT c.* FROM contacts c JOIN contact_types t ON t.id=c.type_id WHERE t.system_key='supplier' ORDER BY c.name,c.id")->fetchAll());
            if($page['progressFilter']==='receipt')$where[]="o.status='purchase' AND EXISTS(SELECT 1 FROM purchase_order_lines pl WHERE pl.order_id=o.id AND pl.product_type='goods' AND ROUND(pl.quantity*pl.uom_factor,2)>COALESCE((SELECT SUM(CASE WHEN op.return_of_id IS NULL THEN ol.quantity ELSE -ol.quantity END) FROM inventory_operation_lines ol JOIN inventory_operations op ON op.id=ol.operation_id WHERE ol.purchase_line_id=pl.id AND op.status='done'),0))";
            if($page['progressFilter']==='invoice')$where[]="o.status='purchase' AND EXISTS(SELECT 1 FROM purchase_order_lines pl WHERE pl.order_id=o.id AND (CASE WHEN pl.invoice_policy='ordered' OR pl.product_type='service' THEN pl.quantity ELSE COALESCE((SELECT SUM(CASE WHEN op.return_of_id IS NULL THEN ol.quantity ELSE -ol.quantity END) FROM inventory_operation_lines ol JOIN inventory_operations op ON op.id=ol.operation_id WHERE ol.purchase_line_id=pl.id AND op.status='done'),0)/pl.uom_factor END)>COALESCE((SELECT SUM(CASE WHEN bi.document_type='invoice' THEN il.quantity ELSE -il.quantity END) FROM accounting_invoice_lines il JOIN accounting_invoices bi ON bi.id=il.invoice_id WHERE il.purchase_line_id=pl.id AND ((bi.document_type='invoice' AND bi.status<>'cancel') OR (bi.document_type='credit' AND bi.status='posted'))),0))";
            if ($page['search'] !== '') { $where[] = '(o.name LIKE :reference OR c.name LIKE :supplier)'; $params['reference'] = $params['supplier'] = '%' . $page['search'] . '%'; }
            if ($page['statusFilter'] !== 'all') { $where[] = 'o.status = :status'; $params['status'] = $page['statusFilter']; }
            if(($_GET['pending']??'')==='1')$where[]=dashboardPendingOrderCondition('purchase','o');
            $from = ' FROM purchase_orders o JOIN contacts c ON c.id = o.supplier_id'; $filter = $where ? ' WHERE ' . implode(' AND ', $where) : '';
            $count = $db->prepare('SELECT COUNT(*)' . $from . $filter); $count->execute($params); $page['total'] = (int) $count->fetchColumn();
            $page['pages'] = max(1, (int) ceil($page['total'] / 20)); $page['currentPage'] = min(salesId($_GET['page'] ?? null) ?? 1, $page['pages']);
            $query = $db->prepare('SELECT o.*, c.name AS supplier_name' . $from . $filter . ' ORDER BY o.id DESC LIMIT 20 OFFSET ' . (($page['currentPage'] - 1) * 20)); $query->execute($params); $page['rows'] = $query->fetchAll();
        }
    } catch (PDOException $exception) { error_log('Compras: ' . $exception->getMessage()); http_response_code(503); $page['available'] = false; $page['errors'][] = 'No se pudieron cargar las órdenes. Verifica la instalación de Compras.'; }
    renderModulePage('compras', false, $page);
}
