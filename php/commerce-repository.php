<?php
declare(strict_types=1);
require_once __DIR__ . '/sales-repository.php';
require_once __DIR__ . '/sales-delivery-repository.php';
require_once __DIR__ . '/workflow-invoices.php';
require_once __DIR__ . '/company.php';

function purchaseStatuses(): array { return ['draft' => 'Solicitud de cotización', 'sent' => 'Solicitud enviada', 'purchase' => 'Orden de compra', 'cancel' => 'Cancelado']; }

function loadPurchaseOrder(PDO $db, int $id): ?array
{
    $query = $db->prepare('SELECT * FROM purchase_orders WHERE id = ?'); $query->execute([$id]); $order = $query->fetch();
    if (! $order) return null;
    $query = $db->prepare('SELECT l.*, p.name AS current_product_name, u.name AS uom_name FROM purchase_order_lines l JOIN inventory_products p ON p.id = l.product_id LEFT JOIN inventory_uoms u ON u.id = l.uom_id WHERE l.order_id = ? ORDER BY l.position, l.id'); $query->execute([$id]); $order['lines'] = $query->fetchAll();
    $legacy = false; $total = '0.00';
    foreach ($order['lines'] as &$line) {
        if ($line['product_name'] === null) {
            $legacy = true; $line['product_name'] = $line['current_product_name'];
            $line['base_amount'] = bcdiv(bcadd(bcmul($line['quantity'], $line['unit_price'], 5), '0.005', 5), '1', 2); $line['total_amount'] = $line['base_amount'];
        }
        unset($line['current_product_name']); $total = bcadd($total, $line['total_amount'], 2);
    }
    unset($line);
    if ($legacy) { $order['base_amount'] = $total; $order['total_amount'] = $total; }
    return $order;
}

function loadPurchaseCatalogs(PDO $db, ?array $existing, bool $purchaseUnits = true): array
{
    $contacts = $db->prepare("SELECT c.*, country.name AS country_name, state.name AS state_name, city.name AS city_name FROM contacts c JOIN contact_types t ON t.id = c.type_id
        LEFT JOIN contact_countries country ON country.id = c.country_id LEFT JOIN contact_states state ON state.id = c.state_id LEFT JOIN contact_cities city ON city.id = c.city_id
        WHERE (t.system_key = 'supplier' AND c.active = 1) OR c.id = ? ORDER BY c.name, c.id");
    $contacts->execute([$existing['supplier_id'] ?? null]);
    // Prices are offered per purchase unit: cost (per product unit) times the purchase factor.
    $products = $db->query('SELECT p.id, p.name, p.purchase_enabled, p.purchase_tax_id AS tax_id, p.cost_price AS price, p.product_type, p.invoice_policy, p.cost_price, p.currency_code, NOT ('.inventoryConcreteCondition('p').') AS is_template,
        COALESCE(CASE WHEN pu.category=u.category THEN pu.name END, u.name) AS uom_name, CASE WHEN pu.category=u.category THEN pu.factor/u.factor ELSE 1 END AS uom_factor
        FROM inventory_products p LEFT JOIN inventory_uoms u ON u.id=p.uom_id LEFT JOIN inventory_uoms pu ON pu.id=p.purchase_uom_id ORDER BY p.name, p.id')->fetchAll();
    foreach($products as &$product){if(!$purchaseUnits){$product['uom_factor']='1';$product['uom_name']=null;}$product['uom_name']??='Unidad';$product['price']=bcdiv(bcadd(bcmul((string)$product['price'],(string)$product['uom_factor'],6),'0.005',6),'1',2);}unset($product);
    $assigned = array_map(static fn ($line) => (int) $line['product_id'], $existing['lines'] ?? []);
    $products = array_values(array_filter($products, static fn ($product) => ($product['purchase_enabled']&&!$product['is_template']) || in_array((int) $product['id'], $assigned, true)));
    if(!permissionHas('inventario.products'))$products=[];
    if(!permissionHas('inventario.products','view_cost'))foreach($products as &$product){$product['price']='0.00';$product['cost_price']='0.00';}unset($product);
    foreach($products as &$product)$product['sale_price']=$product['price'];unset($product);
    $partnerRecords=permissionFilterContacts($contacts->fetchAll());
    return ['settings'=>$existing?['primary_code'=>$existing['currency_primary_code'],'alternate_code'=>$existing['currency_alternate_code'],'exchange_rate'=>$existing['exchange_rate']]:accountingCurrencies($db),'customers' => $partnerRecords, 'addresses'=>orderAddressCatalog($db,$partnerRecords), 'products' => $products, 'lastPrices'=>purchasePriceHistory($db,$partnerRecords), 'supplierPrices' => permissionHas('inventario.products','view_cost')?$db->query('SELECT product_id,supplier_id,price FROM product_supplier_prices')->fetchAll():[],
        'taxes' => $db->query("SELECT id, name, rate FROM business_taxes WHERE module_key = 'compras' ORDER BY name, id")->fetchAll(),
        'terms' => $db->query('SELECT id, name FROM accounting_payment_terms ORDER BY name, id')->fetchAll(), 'salespeople' => [], 'buyers'=>purchaseBuyers($db), 'storage' => loadStorageRelations($db)];
}

function purchasePriceHistory(PDO $db,array $suppliers): array
{
    if(!permissionHas('inventario.products','view_cost')||!$suppliers)return [];
    $allowed=array_fill_keys(array_column($suppliers,'id'),true);$result=[];
    $query=$db->query("SELECT l.product_id,o.supplier_id,l.unit_price,o.currency_code,o.order_date FROM purchase_order_lines l JOIN purchase_orders o ON o.id=l.order_id WHERE o.status='purchase' AND ".permissionWhere('compras.orders','o')." ORDER BY o.order_date DESC,o.id DESC,l.id DESC");
    while($row=$query->fetch()){
        if(!isset($allowed[$row['supplier_id']]))continue;
        $key=$row['supplier_id'].':'.$row['product_id'];$result[$key]??=$row;
    }
    return array_values($result);
}

function purchaseBuyers(PDO $db): array
{
    $query=$db->prepare("SELECT u.id,u.name FROM auth_users u WHERE u.active=1 AND (EXISTS(SELECT 1 FROM auth_user_groups ug JOIN access_groups g ON g.id=ug.group_id WHERE ug.user_id=u.id AND g.active=1 AND g.system_key='administrator') OR EXISTS(SELECT 1 FROM company_user_access a WHERE a.user_id=u.id AND a.company_id=?)) ORDER BY u.name,u.id");
    $query->execute([companyActiveId()]);return $query->fetchAll();
}

function validatePurchaseOrder(array $input, array $catalogs, ?array $existing): array
{
    $mapped = $input; $mapped['customer_id'] = $input['supplier_id'] ?? '';
    if(is_array($mapped['lines']??null))foreach($mapped['lines'] as &$raw) {
        if(is_array($raw) && !isset($raw['unit_price']))foreach($catalogs['supplierPrices'] as $supplierPrice)if((int)$supplierPrice['supplier_id']===salesId($input['supplier_id']??null) && (int)$supplierPrice['product_id']===salesId($raw['product_id']??null))$raw['unit_price']=$supplierPrice['price'];
    }unset($raw);
    $mode = $input['order_type'] ?? ($existing['order_type'] ?? 'receipt');
    $mapped['order_type'] = $mode === 'receipt' ? 'delivery' : $mode;
    $mapped['salesperson_id'] = '';
    $old = $existing ? ['customer_id' => $existing['supplier_id'], 'invoice_address_id'=>$existing['invoice_address_id']??null, 'invoice_address' => $existing['invoice_address'], 'delivery_address' => $existing['invoice_address'], 'lines' => $existing['lines'], 'currency_code'=>$existing['currency_code'],'exchange_rate'=>$existing['exchange_rate']] : null;
    [$data, $lines, $errors] = validateSalesQuotation($mapped, $catalogs, $old);
    if (! is_string($mode) || ! in_array($mode, ['receipt', 'invoice'], true)) { $errors[] = 'Selecciona un tipo de orden de compra válido.'; }
    $data['supplier_id'] = $data['customer_id']; $data['order_type'] = $mode === 'invoice' ? 'invoice' : 'receipt';
    unset($data['customer_id'], $data['salesperson_id'], $data['delivery_address'], $data['delivery_address_id'], $data['warehouse_id'], $data['location_id'], $data['storage_label']);
    foreach(['customer_latitude','customer_longitude','customer_location_source','sale_latitude','sale_longitude','sale_location_source','sale_location_recorded_at','sale_location_recorded_by'] as $saleField)unset($data[$saleField]);
    $location = salesId($input['destination_location_id'] ?? null);
    $destination = storageRecord($catalogs['storage']['locations'], $location);
    if (array_filter($lines, static fn($l)=>$l['product_type']==='goods') && (! $destination || $destination['location_type'] !== 'internal')) { $errors[] = 'Selecciona una ubicación interna de destino para la recepción.'; }
    // Invoicing first never removes the physical destination of goods.
    $data['destination_location_id'] = $location;
    foreach(['supplier_reference','notes'] as $field){
        $value=$input[$field]??$existing[$field]??'';
        if(!is_string($value)){$errors[]='La referencia y las observaciones deben ser texto.';$value='';}
        $data[$field]=trim($value);
    }
    if(mb_strlen($data['supplier_reference'])>160||mb_strlen($data['notes'])>4000)$errors[]='La referencia o las observaciones son demasiado extensas.';
    $expected=$input['expected_date']??$existing['expected_date']??'';
    $parsed=is_string($expected)&&$expected!==''?DateTimeImmutable::createFromFormat('!Y-m-d',$expected):false;
    if($expected!==''&&$expected!==null&&(!$parsed||$parsed->format('Y-m-d')!==$expected))$errors[]='Fecha prevista no válida.';
    $data['expected_date']=$parsed?$expected:null;
    $buyer=$input['buyer_id']??$existing['buyer_id']??'';$data['buyer_id']=salesId($buyer);
    if($buyer!==''&&$buyer!==null&&!in_array($data['buyer_id'],array_map('intval',array_column($catalogs['buyers']??[],'id')),true))$errors[]='Selecciona un responsable autorizado de esta empresa.';
    $errors = array_map(static fn ($error) => str_replace(['cliente', 'Venta', 'Ventas', 'orden de venta'], ['proveedor', 'Compra', 'Compras', 'solicitud'], $error), $errors);
    return [$data, $lines, $errors];
}

/** Direct purchases pass $purchaseUnits=false: their lines stay in the product unit. */
function savePurchaseOrder(PDO $db, array $data, array $lines, ?int $id, ?int $version, bool $purchaseUnits = true): int
{
    workflowBegin($db);
    try {
        if ($id) {
            $lock = $db->prepare('SELECT status, version FROM purchase_orders WHERE id = ? FOR UPDATE'); $lock->execute([$id]); $current = $lock->fetch();
            if (! $current || (int) $current['version'] !== $version) throw new InvalidArgumentException('La orden cambió en otra ventana. Recarga antes de guardar.');
            if ($current['status'] === 'purchase') throw new InvalidArgumentException('La orden de compra confirmada no admite cambios.');
            if ($current['status'] === 'cancel') throw new InvalidArgumentException('La orden de compra cancelada no admite cambios.');
            $db->prepare('UPDATE purchase_orders SET ' . implode(', ', array_map(static fn ($key) => $key . ' = :' . $key, array_keys($data))) . ', version = version + 1 WHERE id = :id')->execute($data + ['id' => $id]);
            $db->prepare('DELETE FROM purchase_order_lines WHERE order_id = ?')->execute([$id]);
        } else {
            $db->prepare('INSERT INTO purchase_orders (name, ' . implode(', ', array_keys($data)) . ') VALUES (:temporary_reference, :' . implode(', :', array_keys($data)) . ')')->execute($data + ['temporary_reference' => bin2hex(random_bytes(16))]);
            $id = (int) $db->lastInsertId(); $db->prepare('UPDATE purchase_orders SET name = ? WHERE id = ?')->execute(['P' . str_pad((string) $id, 5, '0', STR_PAD_LEFT), $id]);
        }
        $insert = $db->prepare('INSERT INTO purchase_order_lines (order_id, position, product_id, product_name, quantity, unit_price, tax_id, tax_name, tax_rate, tax_amount, product_type, invoice_policy, unit_cost, base_amount, total_amount, uom_id, uom_factor)
            VALUES (:order_id, :position, :product_id, :product_name, :quantity, :unit_price, :tax_id, :tax_name, :tax_rate, :tax_amount, :product_type, :invoice_policy, :unit_cost, :base_amount, :total_amount, :uom_id, :uom_factor)');
        inventoryRequireConcreteProducts($db,$lines);
        require_once __DIR__.'/inventory-uom.php';
        // The purchase unit and its factor are frozen on each line, so later product changes do not alter the order.
        foreach ($lines as $position => $line) { [$uomId,$factor]=inventoryProductPurchaseUom($db,(int)$line['product_id'],$purchaseUnits); $insert->execute(array_intersect_key($line,array_flip(['product_id','product_name','quantity','unit_price','tax_id','tax_name','tax_rate','tax_amount','product_type','invoice_policy','unit_cost','base_amount','total_amount'])) + ['order_id' => $id, 'position' => $position, 'uom_id'=>$uomId, 'uom_factor'=>$factor]); }
        $db->commit(); return $id;
    } catch (Throwable $exception) { $db->rollBack(); throw $exception; }
}

function transitionPurchaseOrder(PDO $db, int $id, ?int $version, string $target): void
{
    workflowBegin($db);
    try {
        $lock = $db->prepare('SELECT status, version FROM purchase_orders WHERE id = ? FOR UPDATE'); $lock->execute([$id]); $order = $lock->fetch();
        if (! $order || (int) $order['version'] !== $version) throw new InvalidArgumentException('La orden cambió. Recarga antes de continuar.');
        if ($target === 'cancel') {
            if (!in_array($order['status'], ['draft', 'sent', 'purchase'], true)) throw new InvalidArgumentException('La orden de compra ya está cancelada.');
            cancelPendingOrderOperations($db, 'purchase', $id);
            $db->prepare("UPDATE purchase_orders SET status='cancel',version=version+1 WHERE id=?")->execute([$id]);
            $db->commit(); return;
        }
        if (!(($target === 'sent' && $order['status'] === 'draft') || ($target === 'purchase' && in_array($order['status'], ['draft', 'sent'], true)))) throw new InvalidArgumentException('El cambio de estado no es válido.');
        $lines = $db->prepare('SELECT COUNT(*) FROM purchase_order_lines WHERE order_id = ?'); $lines->execute([$id]);
        if (! $lines->fetchColumn()) throw new InvalidArgumentException('Agrega al menos un producto antes de confirmar.');
        $products=$db->prepare('SELECT product_id FROM purchase_order_lines WHERE order_id=?');$products->execute([$id]);inventoryRequireConcreteProducts($db,$products->fetchAll());
        $db->prepare('UPDATE purchase_orders SET status = ?, approved_date = ?, version = version + 1 WHERE id = ?')->execute([$target, $target === 'purchase' ? commerceToday() : null, $id]);
        $db->commit();
    } catch (Throwable $exception) { $db->rollBack(); throw $exception; }
}

function commerceLinks(PDO $db, string $kind, int $id): array
{
    $source = $kind === 'sale' ? loadSalesQuotation($db,$id) : loadPurchaseOrder($db,$id);
    $q=$db->prepare('SELECT id,name,status,operation_type,return_of_id FROM inventory_operations WHERE '.($kind==='sale'?'quotation_id':'purchase_order_id').'=? ORDER BY id'); $q->execute([$id]);$operations=$q->fetchAll();
    $q=$db->prepare('SELECT id,name,status,invoice_type,document_type FROM accounting_invoices WHERE '.($kind==='sale'?'sale_id':'purchase_id').'=? ORDER BY id');$q->execute([$id]);$invoices=$q->fetchAll();
    $progress=commerceLineProgress($db,$kind,$id);$can=false;$stock=false;
    foreach($progress as $l){$can=$can||bccomp($l['to_invoice'],'0',2)>0;$stock=$stock||($l['product_type']==='goods' && bccomp($l['pending_base'],'0',2)>0);}
    $active=array_values(array_filter($invoices,static fn($i)=>$i['status']!=='cancel' && $i['document_type']==='invoice'));
    $confirmed=$source && $source['status']===($kind==='sale'?'sale':'purchase');
    return ['source'=>$source,'operation'=>$operations[0]??null,'invoice'=>$active?end($active):null,'operations'=>$operations,'invoices'=>$invoices,'progress'=>$progress,'can_invoice'=>$confirmed&&$can,'can_stock'=>$confirmed&&$stock];
}

function createPurchaseReceipt(PDO $db, int $id): int { return createLinkedStockOperation($db, 'purchase', $id); }

function createCommerceInvoice(PDO $db, string $kind, int $id): int {
    if (!in_array($kind,['sale','purchase'],true)) throw new InvalidArgumentException('Origen de factura inválido.');
    return workflowCreateInvoice($db,$kind,$id);
}
