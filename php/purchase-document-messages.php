<?php
declare(strict_types=1);
function purchaseEmailSource(PDO $db,string $kind,int $id):array {
    $order=$kind==='purchase';$resource=$order?'compras.orders':'inventario.receipts';
    permissionRequire($resource,'send',$id);permissionRequire($resource,'read',$id);
    $table=$order?'purchase_orders':'inventory_operations';$contact=$order?'supplier_id':'contact_id';
    $q=$db->prepare('SELECT d.*,c.email AS contact_email,c.name AS contact_name FROM '.$table.' d JOIN contacts c ON c.id=d.'.$contact.' WHERE d.id=? AND d.company_id=? AND '.permissionWhere($resource,'d','send').($order?'':" AND d.operation_type='receipt' AND d.return_of_id IS NULL"));$q->execute([$id,companyActiveId()]);$row=$q->fetch();
    if(!$row)throw new InvalidArgumentException('Compra no disponible o sin permiso de envío.',404);
    $row['contact_id']=$row[$contact];$row['invoice_type']='supplier';$row['email_default']=$kind.':'.$id;$row['purchase_id']=$order?$id:($row['purchase_order_id']??null);return $row;
}
function purchaseEmailChoices(PDO $db,array $row,string $kind):array {
    $base=authBasePath().'/modules/';$order=(int)($row['purchase_id']??0);
    $choices=[$row['email_default']=>['label'=>($kind==='purchase'?'Orden de compra':'Recepción').' · '.$row['name'],'source'=>$base.($kind==='purchase'?'compras/index.php?id=':'inventario/operaciones.php?type=receipt&id=').$row['id'],'id'=>(int)$row['id']]];
    if(!$order)return $choices;
    $q=$db->prepare('SELECT id,name FROM purchase_orders WHERE id=? AND supplier_id=? AND company_id=?');$q->execute([$order,$row['contact_id'],$row['company_id']]);$purchase=$q->fetch();if(!$purchase)return $choices;
    if(permissionHas('compras.orders')&&permissionRecord('compras.orders',$order))$choices['purchase:'.$order]=['label'=>'Orden de compra · '.$purchase['name'],'source'=>$base.'compras/index.php?id='.$order,'id'=>$order];
    if(permissionHas('inventario.receipts')){
        $q=$db->prepare("SELECT id,name FROM inventory_operations d WHERE purchase_order_id=? AND contact_id=? AND company_id=? AND operation_type='receipt' AND status='done' AND return_of_id IS NULL AND ".permissionWhere('inventario.receipts','d'));$q->execute([$order,$row['contact_id'],$row['company_id']]);
        foreach($q->fetchAll() as $op)$choices['receipt:'.$op['id']]=['label'=>'Recepción · '.$op['name'],'source'=>$base.'inventario/operaciones.php?type=receipt&id='.$op['id'],'id'=>(int)$op['id']];
    }
    if(permissionHas('contabilidad.supplier_invoices')){
        $q=$db->prepare("SELECT id,name FROM accounting_invoices i WHERE purchase_id=? AND contact_id=? AND company_id=? AND invoice_type='supplier' AND document_type='invoice' AND status<>'cancel' AND ".permissionWhere('contabilidad.supplier_invoices','i'));$q->execute([$order,$row['contact_id'],$row['company_id']]);
        foreach($q->fetchAll() as $i)$choices['invoice:'.$i['id']]=['label'=>'Factura · '.$i['name'],'source'=>$base.'contabilidad/index.php?type=supplier&id='.$i['id'],'id'=>(int)$i['id']];
    }
    return documentChoicesWithTickets($choices);
}
