<?php
declare(strict_types=1);
require_once __DIR__.'/seller-list-filter.php';
require_once __DIR__ . '/inventory-controller.php';
require_once __DIR__ . '/inventory-operations-repository.php';
require_once __DIR__ . '/commerce-repository.php';
require_once __DIR__ . '/operation-status-repository.php';

function renderInventoryOperations(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
    $_SESSION['inventory_csrf'] ??= bin2hex(random_bytes(32));
    $config = require __DIR__ . '/config/database.php';
    $type = $_GET['type'] ?? 'delivery';
    $validType = is_string($type) && isset(inventoryOperationTypes()[$type]);
    if (! $validType) { $type = 'delivery'; http_response_code(404); }
    $page = ['area' => 'operations', 'type' => $type, 'definition' => inventoryOperationTypes()[$type],
        'available' => false, 'errors' => [], 'view' => 'list', 'record' => [], 'csrf' => $_SESSION['inventory_csrf'],
        'flash' => $_SESSION['inventory_flash'] ?? null,
        'databaseStatus' => ['connected' => false, 'database' => $config['database'], 'error' => null]];
    unset($_SESSION['inventory_flash']);
    try {
        $db = createDatabaseConnection(); $page['databaseStatus']['connected'] = true;
        $page['available'] = $validType;
        if (! $validType) { $page['errors'][] = 'El tipo de operación no existe.'; }
        $id = inventoryId($_GET['id'] ?? null);
        $page['view'] = $id || isset($_GET['new']) ? 'form' : 'list';
        $existing = null;
        if ($id) {
            $query = $db->prepare('SELECT * FROM inventory_operations WHERE id = ? AND operation_type = ?');
            $query->execute([$id, $type]); $existing = $query->fetch() ?: null;
            if ($existing) { $existing['lines'] = loadInventoryOperationLines($db, $id); }
        }
        if (isset($_GET['id']) && (! $id || ! $existing)) {
            http_response_code(404); $page['available'] = false; $page['errors'][] = 'La operación solicitada no existe.';
        }
        $page['record'] = $existing ?? ['name' => 'Nuevo', 'version' => 0, 'status' => 'draft', 'lines' => [], 'scheduled_date' => (new DateTimeImmutable('now', new DateTimeZone('America/Caracas')))->format('Y-m-d')];
        $page['storage'] = loadStorageRelations($db);
        $page['intercompanyTargets'] = []; $page['intercompanyLocations'] = []; $page['intercompanyInfo'] = null;
        if ($type === 'internal' && $page['view'] === 'form' && $page['available']) {
            require_once __DIR__ . '/inventory-intercompany.php';
            $role = $existing['intercompany_role'] ?? null;
            $page['intercompanyTargets'] = $role === 'in' ? [] : intercompanyTargets();
            if ($page['intercompanyTargets'] || $role) {
                $raw = intercompanyConnection();
                foreach ($page['intercompanyTargets'] as $company => $name) $page['intercompanyLocations'][$company] = intercompanyLocations($raw, $company);
                if ($role) {
                    $other = (int) $existing['intercompany_company_id']; $location = '';
                    foreach ($role === 'out' ? intercompanyLocations($raw, $other) : [] as $row) if ($row['id'] === (int) $existing['intercompany_location_id']) $location = $row['label'];
                    $linked = $raw->prepare('SELECT name FROM inventory_operations WHERE id = ? AND company_id = ?'); $linked->execute([$existing['intercompany_operation_id'], $other]);
                    $page['intercompanyInfo'] = ['role' => $role, 'company' => intercompanyCompanyName($raw, $other), 'location' => $location, 'operation' => $linked->fetchColumn() ?: null];
                }
            }
        }
        if ($page['view'] === 'form' && $page['available']) {
            $page['sourceOrder'] = null;
            $page['documentKind'] = null; $page['links'] = null;
            if (! empty($existing['quotation_id'])) {
                $source = $db->prepare('SELECT q.*, seller.name AS seller_name FROM sales_quotations q
                    LEFT JOIN contacts seller ON seller.id = q.salesperson_id WHERE q.id = ?');
                $source->execute([$existing['quotation_id']]); $page['sourceOrder'] = $source->fetch() ?: null;
                if ($page['sourceOrder']) { $page['documentKind'] = 'sale'; $page['links'] = commerceLinks($db, 'sale', (int) $existing['quotation_id']); }
            } elseif (! empty($existing['purchase_order_id'])) {
                $page['sourceOrder'] = loadPurchaseOrder($db, (int) $existing['purchase_order_id']);
                if ($page['sourceOrder']) { $page['documentKind'] = 'purchase'; $page['links'] = commerceLinks($db, 'purchase', (int) $existing['purchase_order_id']); }
            }
            $query = $db->prepare('SELECT c.* FROM contacts c JOIN contact_types t ON t.id = c.type_id
                WHERE t.system_key = ? AND (c.active = 1 OR c.id = ?) ORDER BY c.name, c.id');
            $query->execute([$page['definition']['role'], $existing['contact_id'] ?? null]); $page['contacts'] = permissionFilterContacts($query->fetchAll());
            $page['catalogs']['addresses']=orderAddressCatalog($db,$page['contacts']);
            $page['externalLocationLabel'] = '';
            if ($type !== 'internal') {
                $locationType = $type === 'receipt' ? 'supplier' : 'customer';
                foreach ($page['contacts'] as &$contact) {
                    $externalLocation = storagePartnerLocation($page['storage'], $locationType, inventoryId($contact['partner_location_id']));
                    $contact['external_label'] = $externalLocation['name'] ?? '';
                    if ((int) $contact['id'] === (int) ($page['record']['contact_id'] ?? 0)) { $page['externalLocationLabel'] = $contact['external_label']; }
                }
                unset($contact);
                if ($existing && $existing['status'] === 'done') {
                    $externalLocation = storageRecord($page['storage']['locations'], inventoryId($existing[$type === 'receipt' ? 'source_location_id' : 'destination_location_id']));
                    if ($externalLocation) { $page['externalLocationLabel'] = $externalLocation['name']; }
                }
            }
            $page['products'] = permissionHas('inventario.products')?$db->query("SELECT id, name,tracking_mode FROM inventory_products p WHERE product_type='goods' AND (".inventoryConcreteCondition('p').(!empty($existing['lines'])?' OR p.id IN ('.implode(',',array_map('intval',array_column($existing['lines'],'product_id'))).')':'').") ORDER BY name, id")->fetchAll():[];
            $page['trackingLots']=$db->query('SELECT id AS lot_id,product_id,name,expiration_date FROM inventory_lots ORDER BY name,id')->fetchAll();
            // Only real warehouse balances: virtual locations (transit, losses) carry running totals.
            $page['stock'] = permissionHas('inventario.stock')?$db->query("SELECT s.product_id, s.location_id, s.quantity FROM inventory_stock s JOIN inventory_locations l ON l.id = s.location_id WHERE l.location_type = 'internal'")->fetchAll():[];
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page['available']) {
            $token = $_POST['csrf'] ?? null;
            if (! is_string($token) || ! hash_equals($page['csrf'], $token)) {
                http_response_code(403); $page['errors'][] = 'La sesión del formulario no es válida. Recarga la página.';
            } elseif ($page['view'] !== 'form' || ! in_array($_POST['action'] ?? '', ['save_operation', 'validate_operation', 'create_invoice', 'confirm_operation', 'check_ready', 'create_return', 'cancel_operation'], true)) {
                http_response_code(400); $page['errors'][] = 'La operación solicitada no es válida.';
            } elseif (($_POST['action'] ?? '') === 'create_invoice') {
                if (! $page['sourceOrder']) { http_response_code(400); $page['errors'][] = 'Esta operación no tiene una orden relacionada para facturar.'; }
                else {
                    try {
                        $invoiceId = createCommerceInvoice($db, $page['documentKind'], (int) $page['sourceOrder']['id']);
                        permissionRedirectDocument(authBasePath().'/modules/contabilidad/index.php?type='.($page['documentKind']==='sale'?'customer':'supplier').'&id='.$invoiceId,'operaciones.php?type='.$type.'&id='.$id,'inventory_flash');
                    } catch (InvalidArgumentException $exception) { $page['errors'][] = $exception->getMessage(); }
                }
            } elseif ($id && in_array($_POST['action'] ?? '', ['create_return','cancel_operation'], true)) {
                try {
                    if ($_POST['action'] === 'create_return') $id = createStockReturn($db, $id, inventoryId($_POST['version'] ?? null));
                    else cancelStockOperation($db, $id, inventoryId($_POST['version'] ?? null));
                    header('Location: operaciones.php?type=' . $type . '&id=' . $id, true, 303); exit;
                } catch (InvalidArgumentException $exception) { $page['errors'][] = $exception->getMessage(); }
            } elseif (in_array($existing['status'] ?? '', ['done','cancel'], true)) {
                $page['errors'][] = 'La operación realizada no admite cambios.';
            } elseif (in_array($_POST['action'] ?? '', ['confirm_operation', 'check_ready'], true)) {
                if (! $id) $page['errors'][] = 'Guarda la operación antes de continuar.';
                else {
                    try {
                        transitionInventoryOperation($db, $id, inventoryId($_POST['version'] ?? null), $_POST['action']);
                        $_SESSION['inventory_flash'] = $_POST['action'] === 'confirm_operation' ? 'Operación En espera.' : 'Operación Lista para validar.';
                        header('Location: operaciones.php?type=' . $type . '&id=' . $id, true, 303); exit;
                    } catch (InvalidArgumentException $exception) { $page['errors'][] = $exception->getMessage(); }
                }
            } elseif (($_POST['action'] ?? '') === 'validate_operation') {
                if (! $id) { $page['errors'][] = 'Guarda la operación antes de validar.'; }
                else {
                    try {
                        validateInventoryStockOperation($db, $id, inventoryId($_POST['version'] ?? null));
                        $_SESSION['inventory_flash'] = ($existing['intercompany_role'] ?? null) === 'out'
                            ? 'Transferencia Hecha. La mercancía salió de esta empresa y entró en «' . ($page['intercompanyTargets'][(int) $existing['intercompany_company_id']] ?? 'la empresa de destino') . '».'
                            : 'Operación Hecha. Existencias actualizadas.';
                        header('Location: operaciones.php?type=' . $type . '&id=' . $id, true, 303); exit;
                    } catch (InvalidArgumentException $exception) { $page['errors'][] = $exception->getMessage(); }
                }
            } else {
                $intercompany = null; $intercompanyError = null;
                $targetCompany = $type === 'internal' ? inventoryId($_POST['destination_company_id'] ?? null) : null;
                if ($targetCompany && $targetCompany !== companyActiveId()) {
                    try {
                        $intercompany = intercompanyDestination(intercompanyConnection(), $targetCompany, $_POST['destination_location_id'] ?? null);
                        $intercompany['transit'] = intercompanyTransitLocation($db, companyActiveId());
                    } catch (InvalidArgumentException $exception) { $intercompanyError = $exception->getMessage(); }
                }
                [$data, $page['errors']] = validateInventoryOperation($_POST, $type, $page['storage'], $page['contacts'], $page['catalogs']['addresses']??[], $existing, $intercompany);
                if ($intercompanyError !== null) {
                    $page['errors'] = array_values(array_filter($page['errors'], static fn($error) => !str_starts_with($error, 'Selecciona una ubicación de destino')));
                    $page['errors'][] = $intercompanyError;
                    $data['intercompany_company_id'] = $targetCompany; $data['intercompany_location_id'] = inventoryId($_POST['destination_location_id'] ?? null);
                }
                if (!empty($existing['return_of_id'])) {
                    $data['source_location_id'] = (int)$existing['source_location_id']; $data['destination_location_id'] = (int)$existing['destination_location_id'];
                    $data['source_warehouse_id'] = inventoryId($existing['source_warehouse_id']); $data['destination_warehouse_id'] = inventoryId($existing['destination_warehouse_id']);
                    $page['errors'] = array_values(array_filter($page['errors'], static fn($error) => !str_starts_with($error,'Selecciona una ubicación de ')));
                }
                if ($page['sourceOrder'] && $data['contact_id'] !== (int) $page['sourceOrder'][$page['documentKind'] === 'sale' ? 'customer_id' : 'supplier_id']) {
                    $page['errors'][] = $page['documentKind']==='sale'?'La dirección de entrega debe corresponder al cliente de la orden de venta.':'El proveedor debe corresponder a la orden de compra.';
                }
                [$lines, $lineErrors] = validateInventoryOperationLines($_POST['lines'] ?? [], $page['products']);
                $page['errors'] = array_merge($page['errors'], $lineErrors);
                if ($intercompany && ! $page['errors']) {
                    [, $mappingErrors] = intercompanyMapProducts(intercompanyConnection(), $intercompany['company'], array_column($lines, 'product_id'));
                    $page['errors'] = array_merge($page['errors'], $mappingErrors);
                }
                $page['record'] = $data + ['lines' => $lines] + $page['record'];
                if (! $page['errors']) {
                    try {
                        $saved = saveInventoryOperation($db, $data, $id, inventoryId($_POST['version'] ?? null), $lines);
                        $_SESSION['inventory_flash'] = 'Operación guardada. Si estaba lista, comprueba de nuevo la disponibilidad.';
                        header('Location: operaciones.php?type=' . $type . '&id=' . $saved, true, 303); exit;
                    } catch (InvalidArgumentException $exception) { $page['errors'][] = $exception->getMessage(); }
                }
            }
        }
        if ($page['view'] === 'list' && $page['available']) {
            $page['search'] = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 160) : '';
            $params = ['type' => $type]; $where = ' WHERE o.operation_type = :type AND '.permissionWhere(permissionOperationResource($type),'o');
            if($type==='delivery'){
                $sellerColumn='(SELECT seller_order.salesperson_id FROM sales_quotations seller_order WHERE seller_order.id=o.quotation_id)';
                $page['sellerFilter']=sellerListFilter($db,permissionOperationResource($type),'inventory_operations','o',$sellerColumn,"o.operation_type='delivery'");
                $where.=sellerListCondition($page['sellerFilter'],$sellerColumn,$params);
            }
            foreach(['sale_id'=>'quotation_id','purchase_id'=>'purchase_order_id'] as $key=>$column) if($filterId=inventoryId($_GET[$key]??null)) { $where.=' AND o.'.$column.' = :'.$key; $params[$key]=$filterId; }
            if ($page['search'] !== '') { $where .= ' AND (o.name LIKE :reference OR c.name LIKE :contact)'; $params['reference'] = $params['contact'] = '%' . $page['search'] . '%'; }
            $from = ' FROM inventory_operations o LEFT JOIN contacts c ON c.id = o.contact_id';
            $count = $db->prepare('SELECT COUNT(*)' . $from . $where); $count->execute($params); $page['total'] = (int) $count->fetchColumn();
            $page['pages'] = max(1, (int) ceil($page['total'] / 20));
            $page['currentPage'] = min(inventoryId($_GET['page'] ?? null) ?? 1, $page['pages']);
            $query = $db->prepare('SELECT o.*, c.name AS contact_name' . $from . $where . ' ORDER BY o.id DESC LIMIT 20 OFFSET ' . (($page['currentPage'] - 1) * 20));
            $query->execute($params); $page['operations'] = $query->fetchAll();
        }
    } catch (PDOException $exception) {
        error_log('Operaciones: ' . $exception->getMessage()); http_response_code(503); $page['available'] = false;
        $page['errors'][] = 'No se pudieron cargar las operaciones. Verifica la instalación de Inventario.';
    }
    renderModulePage('inventario', false, $page);
}
