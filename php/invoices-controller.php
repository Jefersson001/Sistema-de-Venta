<?php
declare(strict_types=1);
require_once __DIR__.'/fiscal-numbers.php';
require_once __DIR__.'/seller-list-filter.php';
require_once __DIR__ . '/accounting-controller.php';
require_once __DIR__ . '/commerce-repository.php';
require_once __DIR__ . '/invoice-status-repository.php';
require_once __DIR__ . '/commission-repository.php';
require_once __DIR__ . '/withholdings.php';

function renderAccountingInvoices(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $_SESSION['accounting_csrf'] ??= bin2hex(random_bytes(32));
    $config = require __DIR__ . '/config/database.php';
    $type = $_GET['type'] ?? 'customer'; $validType = is_string($type) && in_array($type, ['customer', 'supplier'], true);
    if (! $validType) { $type = 'customer'; http_response_code(404); }
    $page = ['area' => 'invoices', 'type' => $type, 'available' => false, 'errors' => [], 'view' => 'list', 'csrf' => $_SESSION['accounting_csrf'],
        'flash' => $_SESSION['invoice_flash'] ?? null, 'databaseStatus' => ['connected' => false, 'database' => $config['database'], 'error' => null]];
    unset($_SESSION['invoice_flash']);
    try {
        $db = createDatabaseConnection(); $page['databaseStatus']['connected'] = true; $page['available'] = $validType;
        if (! $validType) $page['errors'][] = 'El tipo de factura no existe.';
        $id = salesId($_GET['id'] ?? null); $page['view'] = $id ? 'form' : 'list';
        if (isset($_GET['id']) && ! $id) { http_response_code(404); $page['available'] = false; $page['errors'][] = 'La factura no existe.'; }
        if ($id) {
            $query = $db->prepare('SELECT i.*, c.name AS contact_name, c.phone AS contact_phone, t.name AS term_name, s.name AS seller_name FROM accounting_invoices i JOIN contacts c ON c.id = i.contact_id
                LEFT JOIN accounting_payment_terms t ON t.id = i.payment_term_id LEFT JOIN contacts s ON s.id = i.salesperson_id WHERE i.id = ? AND i.invoice_type = ?');
            $query->execute([$id, $type]); $page['record'] = $query->fetch();
            if (! $page['record']) { http_response_code(404); $page['available'] = false; $page['errors'][] = 'La factura no existe.'; }
            if($page['available']&&isset($_GET['proof'])){
                $proof=salesId($_GET['proof'])??0;
                $proofQuery=$db->prepare('SELECT p.payment_id FROM payment_proofs p JOIN accounting_invoice_payments a ON a.payment_id=p.payment_id WHERE p.id=? AND a.invoice_id=?');$proofQuery->execute([$proof,$id]);$proofPayment=$proofQuery->fetchColumn();
                if(!$proofPayment)authStop(404,'El comprobante no pertenece a esta factura.');
                renderPaymentProof($db,'payment',(int)$proofPayment,$proof);
            }
        }
        if (isset($_GET['payment_rate_date'])) {
            if (!$page['available'] || !$id) authStop(404, 'La factura no existe.', true);
            renderPaymentRateLookup($db, accountingCurrencies($db));return;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page['available']) {
            if (! is_string($_POST['csrf'] ?? null) || ! hash_equals($page['csrf'], $_POST['csrf'])) { http_response_code(403); $page['errors'][] = 'La sesión del formulario no es válida.'; }
            elseif (! $id || ! in_array($_POST['action'] ?? '', ['save_invoice', 'confirm_invoice', 'cancel_invoice', 'mark_invoice_sent', 'register_payment', 'settle_payment', 'cancel_payment', 'reverse_invoice', 'create_credit','apply_existing_payment','save_supplier_fiscal','register_withholding','cancel_withholding'], true)) { http_response_code(400); $page['errors'][] = 'La operación no es válida.'; }
            elseif ($_POST['action']==='save_supplier_fiscal') {
                [$fiscal,$fiscalErrors]=supplierFiscalRead($_POST);
                if($type!=='supplier'||!fiscalTablesReady($db))$fiscalErrors=['La factura no admite datos del proveedor.'];
                $page['record']=array_merge($page['record'],$fiscal);$page['errors']=array_merge($page['errors'],$fiscalErrors);
                if(!$page['errors']){
                    $db->beginTransaction();
                    try{
                        $lock=$db->prepare('SELECT * FROM accounting_invoices WHERE id=? FOR UPDATE');$lock->execute([$id]);$current=$lock->fetch();
                        if((int)$current['version']!==salesId($_POST['version']??null))throw new InvalidArgumentException('La factura cambió en otra ventana. Recarga antes de continuar.');
                        if($current['status']==='cancel')throw new InvalidArgumentException('La factura cancelada no admite cambios.');
                        supplierFiscalCheckDuplicate($db,$current,$fiscal);supplierFiscalSave($db,$id,$fiscal);
                        $db->prepare('UPDATE accounting_invoices SET version=version+1 WHERE id=?')->execute([$id]);
                        $db->commit();$_SESSION['invoice_flash']='Datos de la factura del proveedor guardados.';
                        header('Location: index.php?type='.$type.'&id='.$id,true,303);exit;
                    }catch(InvalidArgumentException $e){$db->rollBack();$page['errors'][]=$e->getMessage();}
                    catch(Throwable $e){$db->rollBack();throw $e;}
                }
            }
            elseif (in_array($_POST['action'],['register_withholding','cancel_withholding'],true)) {
                try {
                    if($_POST['action']==='register_withholding'){withholdingRegister($db,$id,salesId($_POST['version']??null),$_POST);$_SESSION['invoice_flash']='Retención registrada y aplicada a la factura.';}
                    else{withholdingCancel($db,$id,salesId($_POST['version']??null),salesId($_POST['withholding_id']??null)??0,is_string($_POST['reason']??null)?$_POST['reason']:'');$_SESSION['invoice_flash']='Retención anulada.';}
                    header('Location: index.php?type='.$type.'&id='.$id,true,303);exit;
                }catch(InvalidArgumentException $e){$page['errors'][]=$e->getMessage();}
            }
            elseif ($_POST['action']==='apply_existing_payment') {
                try {
                    $paymentId=salesId($_POST['existing_payment_id']??null);if(!$paymentId)throw new InvalidArgumentException('Selecciona un pago disponible.');
                    transitionAccountingPayment($db,$paymentId,salesId($_POST['payment_version']??null),'apply_payment',['invoice_id'=>$id,'invoice_version'=>$_POST['version']??null,'amount'=>$_POST['amount']??'']);
                    header('Location: index.php?type='.$type.'&id='.$id,true,303);exit;
                }catch(InvalidArgumentException $e){$page['errors'][]=$e->getMessage();}
            }
            elseif (in_array($_POST['action'], ['reverse_invoice','create_credit'], true)) {
                try {
                    $credit = createCreditNote($db,$id,salesId($_POST['version']??null),is_string($_POST['reason']??null)?$_POST['reason']:'');
                    header('Location: index.php?type='.$type.'&id='.$credit,true,303); exit;
                } catch (InvalidArgumentException $exception) { $page['errors'][]=$exception->getMessage(); }
            }
            elseif (! in_array($_POST['action'], ['save_invoice', 'confirm_invoice'], true)) {
                try {
                    $paymentInput=$_POST['action']==='register_payment'?paymentProofInput($_POST,$_FILES):$_POST;
                    transitionInvoiceStatus($db, $id, salesId($_POST['version'] ?? null), $_POST['action'], $paymentInput);
                    $_SESSION['invoice_flash'] = match ($_POST['action']) { 'mark_invoice_sent' => 'Factura marcada como enviada. El envío se registra localmente.', 'register_payment' => 'Pago registrado en proceso de pago.', 'settle_payment' => 'Pago confirmado.', 'cancel_payment' => 'Pago cancelado.', 'reverse_invoice' => 'Factura revertida.', default => 'Factura cancelada.' };
                    header('Location: index.php?type=' . $type . '&id=' . $id, true, 303); exit;
                } catch (InvalidArgumentException $exception) { $page['errors'][] = $exception->getMessage(); }
            }
            else {
                $data = [];
                foreach (['invoice_date', 'due_date'] as $field) {
                    $value = $_POST[$field] ?? ($page['record'][$field] ?? '');
                    if ($field === 'due_date' && ($value === '' || $value === null)) { $data[$field] = null; continue; }
                    $parsed = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
                    if (! $parsed || $parsed->format('Y-m-d') !== $value || $value < '1000-01-01' || $value > '9999-12-31') $page['errors'][] = 'Selecciona fechas válidas para la factura.';
                    $data[$field] = is_string($value) ? $value : '';
                }
                if ($data['due_date'] && $data['due_date'] < $data['invoice_date']) $page['errors'][] = 'El vencimiento no puede ser anterior a la fecha de factura.';
                $fiscal=null;
                if($type==='supplier'&&array_key_exists('supplier_invoice_number',$_POST)&&fiscalTablesReady($db)){
                    [$fiscal,$fiscalErrors]=supplierFiscalRead($_POST);$page['errors']=array_merge($page['errors'],$fiscalErrors);$page['record']=array_merge($page['record'],$fiscal);
                }
                if (! $page['errors']) {
                    workflowBegin($db);
                    try {
                        workflowLockOrder($db,['quotation_id'=>$page['record']['sale_id'],'purchase_order_id'=>$page['record']['purchase_id']]);
                        if ($page['record']['reversal_of_id']) { $original=$db->prepare('SELECT id FROM accounting_invoices WHERE id=? FOR UPDATE'); $original->execute([$page['record']['reversal_of_id']]); }
                        $lock = $db->prepare('SELECT * FROM accounting_invoices WHERE id = ? FOR UPDATE'); $lock->execute([$id]); $current = $lock->fetch();
                        if ((int) $current['version'] !== salesId($_POST['version'] ?? null)) throw new InvalidArgumentException('La factura cambió en otra ventana. Recarga antes de continuar.');
                        if ($current['status'] !== 'draft') throw new InvalidArgumentException('La factura confirmada no admite cambios.');
                        if ($current['document_type']==='credit') {
                            $original=$db->prepare('SELECT status FROM accounting_invoices WHERE id=?');$original->execute([$current['reversal_of_id']]);
                            if($original->fetchColumn()!=='posted')throw new InvalidArgumentException('La factura original debe permanecer registrada.');
                            $pending=$db->prepare("SELECT COUNT(*) FROM accounting_invoice_payments WHERE invoice_id=? AND status='pending'");$pending->execute([$current['reversal_of_id']]);
                            if($pending->fetchColumn())throw new InvalidArgumentException('Confirma o cancela los pagos en proceso de la factura original antes de registrar la nota de crédito.');
                        }
                        if ($current['document_type']==='credit') saveCreditNoteQuantities($db,$current,is_array($_POST['credit_quantities']??null)?$_POST['credit_quantities']:[]);
                        $status = $_POST['action'] === 'confirm_invoice' ? 'posted' : 'draft';
                        if($fiscal!==null){supplierFiscalCheckDuplicate($db,$current,$fiscal);supplierFiscalSave($db,$id,$fiscal);}
                        $snapshot=invoiceExchangeSnapshot($db,$current,$data['invoice_date']);
                        if($status==='posted'&&!$snapshot['exchange_rate'])throw new InvalidArgumentException('No hay una tasa vigente para la fecha de factura. Registra la tasa histórica antes de confirmar.');
                        $db->prepare('UPDATE accounting_invoices SET invoice_date = ?, due_date = ?, status = ?, exchange_rate=?,exchange_rate_date=?,exchange_rate_source=?, version = version + 1 WHERE id = ?')->execute([$data['invoice_date'], $data['due_date'], $status,$snapshot['exchange_rate'],$snapshot['exchange_rate_date'],$snapshot['exchange_rate_source'], $id]);
                        $fresh=$db->prepare('SELECT * FROM accounting_invoices WHERE id=?');$fresh->execute([$id]);invoiceFreezeUsdDebt($db,$fresh->fetch());
                        if ($status === 'posted') {
                            invoiceAssignControlNumber($db,$id);
                            $fresh=$db->prepare('SELECT * FROM accounting_invoices WHERE id=?');$fresh->execute([$id]);invoiceRecomputePaymentState($db,$fresh->fetch());
                            if ($current['reversal_of_id']) { $fresh->execute([$current['reversal_of_id']]);invoiceRecomputePaymentState($db,$fresh->fetch()); }
                        }
                        $db->commit(); $_SESSION['invoice_flash'] = $status === 'posted' ? 'Factura registrada.' : 'Factura guardada.';
                        header('Location: index.php?type=' . $type . '&id=' . $id, true, 303); exit;
                    } catch (InvalidArgumentException $exception) { $db->rollBack(); $page['errors'][] = $exception->getMessage(); }
                    catch (Throwable $exception) { $db->rollBack(); throw $exception; }
                }
            }
        }
        if ($page['view'] === 'form' && $page['available']) {
            $page['fiscalReady']=fiscalTablesReady($db);
            $page['showCommission'] = $type === 'customer' && $page['record']['document_type'] === 'invoice';
            if ($page['showCommission']) {
                $commission = invoiceCommissionSummary($db, $page['record']);
                $page['lines'] = $commission['lines'];
                $page['commissionTotal'] = $commission['total'];
            } else {
                $query = $db->prepare('SELECT * FROM accounting_invoice_lines WHERE invoice_id = ? ORDER BY position, id');
                $query->execute([$id]); $page['lines'] = $query->fetchAll();
            }
            $page['documentKind'] = $type === 'customer' ? 'sale' : 'purchase';
            $page['links'] = commerceLinks($db, $page['documentKind'], (int) $page['record'][$type === 'customer' ? 'sale_id' : 'purchase_id']);
            $page['paymentDetails'] = invoicePaymentDetails($db, $id);$page['debt']=paymentDebtPosition($db,$page['record'],$page['paymentDetails']);
            $page['proofs']=[];
            foreach($page['paymentDetails']['payments'] as $payment)if(!empty($payment['payment_id']))$page['proofs']=array_merge($page['proofs'],loadPaymentProofs($db,'payment',(int)$payment['payment_id']));
            $page['settings']=accountingCurrencies($db);$page['paymentAccounts']=$db->query("SELECT * FROM accounting_payment_accounts WHERE account_type<>'withholding' ORDER BY name,id")->fetchAll();$page['paymentMethods']=$db->query('SELECT * FROM accounting_payment_methods ORDER BY name,id')->fetchAll();$page['availablePayments']=[];
            $page['paymentConcepts']=treasuryConcepts($db);
            $page['withholdingReady']=withholdingReady($db);$page['withholdings']=[];$page['canWithhold']=false;
            if($page['withholdingReady']){
                $page['withholdings']=withholdingsForInvoice($db,$id);$page['withholdingSettings']=withholdingSettings($db);
                $page['igtf']=$page['withholdingSettings']['igtf_enabled']?$page['withholdingSettings']['igtf_rate']:null;
                $kinds=[];foreach($page['withholdings'] as $w)if($w['payment_id'])$kinds[(int)$w['payment_id']]=$w;
                foreach($page['paymentDetails']['payments'] as &$paymentRow)$paymentRow['withholding']=$kinds[(int)$paymentRow['payment_id']]??null;unset($paymentRow);
                $page['canWithhold']=permissionHas(permissionInvoiceResource($type),'register_payment')&&$page['record']['status']==='posted'&&$page['record']['document_type']==='invoice'&&$page['record']['payment_state']!=='reversed';
                if($page['canWithhold'])$page['islrConcepts']=islrConcepts($db,true);
                if(isset($_GET['withholding'])){
                    $wid=salesId($_GET['withholding'])??0;$found=null;foreach($page['withholdings'] as $w)if((int)$w['id']===$wid)$found=$w;
                    if(!$found)authStop(404,'El comprobante no pertenece a esta factura.');
                    renderWithholdingVoucher($db,$page['record'],$found);return;
                }
            }
            $page['defaultPaymentConcept']=treasuryDefaultConcept($db,$type,(($type==='customer')===($page['record']['document_type']==='invoice'))?'inbound':'outbound');
            if(permissionHas(permissionPaymentResource($type),'allocate')&&permissionHas(permissionInvoiceResource($type),'register_payment')&&$page['record']['status']==='posted'&&$page['record']['payment_state']!=='reversed'){
                $inbound=($type==='customer')===($page['record']['document_type']==='invoice');$q=$db->prepare("SELECT id FROM accounting_payments WHERE contact_id=? AND partner_type=? AND direction=? AND status IN('pending','settled') ORDER BY payment_date,id");$q->execute([$page['record']['contact_id'],$type,$inbound?'inbound':'outbound']);
                $d=$page['paymentDetails'];$balance=bcsub(paymentInvoiceAmount($db,$page['record']),bcadd($d['pending'],$d['settled'],2),2);
                foreach($q->fetchAll(PDO::FETCH_COLUMN) as $paymentId){$p=loadAccountingPayment($db,(int)$paymentId);if(bccomp($p['available'],'0',2)<=0)continue;try{$p['maximum']=paymentApplicableToInvoice($db,$p['available'],$page['record'],$p,$d);}catch(InvalidArgumentException $e){continue;}if(bccomp($p['maximum'],'0',2)>0&&bccomp(accountingConvert($p['maximum'],$p['currency_code'],paymentDebtPosition($db,$page['record'],$d)['currency'],$p),'0',2)>0)$page['availablePayments'][]=$p;}
            }
            $page['paymentDetails']['effective_amount']=$page['record']['document_type']==='credit'?creditRefundAmount($db,$page['record']):bcsub($page['record']['total_amount'],$page['paymentDetails']['credited'],2);
        } elseif ($page['available']) {
            $page['search'] = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 160) : '';
            $page['statusFilter'] = is_string($_GET['status'] ?? null) && isset(invoiceFilterStates()[$_GET['status']]) ? $_GET['status'] : 'all';
            $params = ['type' => $type]; $where = ' WHERE i.invoice_type = :type AND '.permissionWhere(permissionInvoiceResource($type),'i');
            if($type==='customer'){
                $page['sellerFilter']=sellerListFilter($db,permissionInvoiceResource($type),'accounting_invoices','i','i.salesperson_id',"i.invoice_type='customer'");
                $where.=sellerListCondition($page['sellerFilter'],'i.salesperson_id',$params);
            }
            foreach(['sale_id','purchase_id'] as $key) if($filterId=salesId($_GET[$key]??null)) { $where.=' AND i.'.$key.' = :'.$key; $params[$key]=$filterId; }
            if ($page['search'] !== '') { $fiscalSearch=fiscalTablesReady($db); $where .= ' AND (i.name LIKE :reference OR c.name LIKE :contact'.($fiscalSearch?' OR i.control_number LIKE :control OR i.supplier_invoice_number LIKE :supplier_number':'').')'; $params['reference'] = $params['contact'] = '%' . $page['search'] . '%'; if($fiscalSearch)$params['control']=$params['supplier_number']=$params['reference']; }
            if (isset(invoiceStatuses()[$page['statusFilter']])) { $where .= ' AND i.status = :status'; $params['status'] = $page['statusFilter']; }
            elseif ($page['statusFilter'] === 'sent') { $where .= " AND i.status = 'posted' AND i.sent_at IS NOT NULL"; }
            elseif (isset(invoicePaymentStates()[$page['statusFilter']])) { $where .= " AND i.status = 'posted' AND i.payment_state = :payment_state"; $params['payment_state'] = $page['statusFilter']; }
            if(($_GET['unpaid']??'')==='1'||($_GET['overdue']??'')==='1')$where.=" AND i.status='posted' AND i.document_type='invoice' AND i.payment_state IN('not_paid','in_payment','partial')";
            if(($_GET['overdue']??'')==='1'){$where.=' AND i.due_date < :today';$params['today']=commerceToday();}
            $from = ' FROM accounting_invoices i JOIN contacts c ON c.id = i.contact_id';
            $count = $db->prepare('SELECT COUNT(*)' . $from . $where); $count->execute($params); $page['total'] = (int) $count->fetchColumn();
            $page['pages'] = max(1, (int) ceil($page['total'] / 20)); $page['currentPage'] = min(salesId($_GET['page'] ?? null) ?? 1, $page['pages']);
            $query = $db->prepare('SELECT i.*, c.name AS contact_name' . $from . $where . ' ORDER BY i.id DESC LIMIT 20 OFFSET ' . (($page['currentPage'] - 1) * 20)); $query->execute($params); $page['rows'] = $query->fetchAll();
        }
    } catch (PDOException $exception) { error_log('Facturas: ' . $exception->getMessage()); http_response_code(503); $page['available'] = false; $page['errors'][] = 'No se pudieron cargar las facturas. Verifica la instalación de Contabilidad.'; }
    renderModulePage('contabilidad', false, $page);
}
