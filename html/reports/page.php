<?php
$page=$modulePageData;$e='reportEscape';
$renderFilters=static function(array $report,array $values,array $options,string $prefix) use($e): void {
    foreach($report['filters'] as $filter) {
        $id=$prefix.'-'.($filter['name']??$filter['type']);
        switch($filter['type']) {
            case 'date_range': ?>
                <div class="report-field-pair"><label for="<?= $id ?>-from">Desde *<input id="<?= $id ?>-from" type="date" name="from" required value="<?= $e($values['from']) ?>"></label>
                <label for="<?= $id ?>-to">Hasta *<input id="<?= $id ?>-to" type="date" name="to" required value="<?= $e($values['to']) ?>"></label></div>
            <?php break; case 'cutoff': ?>
                <label for="<?= $id ?>">Fecha de corte *<input id="<?= $id ?>" type="date" name="cutoff" required max="<?= $e(reportToday()) ?>" value="<?= $e($values['cutoff']) ?>"><small>Hoy muestra las existencias actuales; una fecha anterior las reconstruye con los movimientos.</small></label>
            <?php break; case 'location': ?>
                <label for="<?= $id ?>">Almacén o ubicación<select id="<?= $id ?>" name="location"><option value="">Todos los almacenes</option><?php foreach($options['location'] as $value=>$label): ?><option value="<?= $e($value) ?>" <?= $values['location']===(string)$value?'selected':'' ?>><?= $e($label) ?></option><?php endforeach; ?></select></label>
            <?php break; case 'category': ?>
                <label for="<?= $id ?>">Categoría<select id="<?= $id ?>" name="category_id"><option value="">Todas las categorías</option><?php foreach($options['category'] as $value=>$label): ?><option value="<?= (int)$value ?>" <?= $values['category_id']===(string)$value?'selected':'' ?>><?= $e($label) ?></option><?php endforeach; ?></select><small>Incluye sus subcategorías.</small></label>
            <?php break; case 'product': ?>
                <label for="<?= $id ?>">Producto<?= !empty($filter['required'])?' *':'' ?><select id="<?= $id ?>" name="product_id" <?= !empty($filter['required'])?'required':'' ?>><option value=""><?= !empty($filter['required'])?'Selecciona un producto':'Todos los productos' ?></option><?php foreach($options['product'] as $value=>$label): ?><option value="<?= (int)$value ?>" <?= $values['product_id']===(string)$value?'selected':'' ?>><?= $e($label) ?></option><?php endforeach; ?></select></label>
            <?php break; case 'days': ?>
                <label for="<?= $id ?>"><?= $e($filter['label']) ?> *<input id="<?= $id ?>" type="number" name="<?= $e($filter['name']) ?>" min="1" max="9999" step="1" required value="<?= $e($values[$filter['name']]) ?>"></label>
            <?php break; case 'choice': ?>
                <label for="<?= $id ?>"><?= $e($filter['label']) ?><select id="<?= $id ?>" name="<?= $e($filter['name']) ?>" data-native-select><?php foreach($filter['options'] as $value=>$label): ?><option value="<?= $e($value) ?>" <?= $values[$filter['name']]===(string)$value?'selected':'' ?>><?= $e($label) ?></option><?php endforeach; ?></select></label>
            <?php break; case 'select': $required=!empty($filter['required']); ?>
                <label for="<?= $id ?>"><?= $e($filter['label']) ?><?= $required?' *':'' ?><select id="<?= $id ?>" name="<?= $e($filter['name']) ?>" <?= $required?'required':'' ?> <?= count($options[$filter['name']]??[])<8?'data-native-select':'' ?>><?php if(!$required||($filter['default']??'')!=='first'): ?><option value=""><?= $e($required?'Selecciona una opción':($filter['all']??'Todos')) ?></option><?php endif; ?><?php foreach($options[$filter['name']]??[] as $value=>$label): ?><option value="<?= $e($value) ?>" <?= $values[$filter['name']]===(string)$value?'selected':'' ?>><?= $e($label) ?></option><?php endforeach; ?></select><?php if(!empty($filter['hint'])): ?><small><?= $e($filter['hint']) ?></small><?php endif; ?></label>
            <?php break; case 'check': ?>
                <label class="report-check" for="<?= $id ?>"><input id="<?= $id ?>" type="checkbox" name="<?= $e($filter['name']) ?>" value="1" <?= $values[$filter['name']]==='1'?'checked':'' ?>> <?= $e($filter['label']) ?></label>
            <?php break;
        }
    }
};
$renderDialog=static function(array $report,array $values,array $options,array $errors=[],bool $open=false) use($e,$renderFilters): void { $id='report-dialog-'.$report['key']; ?>
<dialog class="contact-sheet invoice-wizard report-dialog" id="<?= $e($id) ?>" aria-labelledby="<?= $e($id) ?>-title" <?= $errors||$open?'data-report-reopen':'' ?>>
    <header class="invoice-wizard-header"><div><p class="eyebrow">GENERAR REPORTE</p><h2 id="<?= $e($id) ?>-title"><?= $e($report['title']) ?></h2></div><button class="contact-button" type="button" data-report-close aria-label="Cerrar">×</button></header>
    <form method="get" action="reportes.php" data-report-form>
        <input type="hidden" name="report" value="<?= $e($report['key']) ?>"><input type="hidden" name="run" value="1">
        <div class="invoice-wizard-body report-dialog-body">
            <p class="section-subtitle"><?= $e($report['description']) ?></p>
            <?php foreach($errors as $error): ?><p class="notice notice-error" role="alert"><?= $e($error) ?></p><?php endforeach; ?>
            <?php $renderFilters($report,$values,$options,$id); ?>
        </div>
        <footer class="invoice-wizard-footer report-dialog-footer">
            <button class="contact-button contact-button-primary" type="submit" name="format" value="html">Ver en pantalla</button>
            <button class="contact-button" type="submit" name="format" value="pdf" formtarget="_blank">PDF</button>
            <button class="contact-button" type="submit" name="format" value="xlsx">Excel</button>
            <button class="contact-button report-dialog-cancel" type="button" data-report-close>Cancelar</button>
        </footer>
    </form>
</dialog>
<?php };
$moduleName=(require dirname(__DIR__,2).'/php/config/modules.php')[$page['module']]['name']??'';
$result=$page['result'];$report=$page['report'];
?>
<link rel="stylesheet" href="../../css/reports.css?v=<?= filemtime(dirname(__DIR__,2).'/css/reports.css') ?>">
<script src="../../js/reports.js?v=<?= filemtime(dirname(__DIR__,2).'/js/reports.js') ?>" defer></script>
<?php if($result&&$report): ?>
<section class="report-result" aria-labelledby="report-title">
    <div class="contact-toolbar report-result-toolbar">
        <div><a class="overview-link" href="reportes.php">← Reportes</a><p class="eyebrow"><?= $e(mb_strtoupper($moduleName)) ?> · REPORTES</p><h1 id="report-title"><?= $e($report['title']) ?></h1>
            <p class="section-subtitle"><?= $e($result['company']['name']) ?><?= $result['company']['tax_id']?' · RIF '.$e($result['company']['tax_id']):'' ?> · Generado el <?= $e(reportDisplayDate($result['generated'])) ?></p></div>
        <div class="report-result-actions">
            <button class="contact-button" type="button" data-report-open="<?= $e($report['key']) ?>">Cambiar filtros</button>
            <a class="contact-button" href="reportes.php?<?= $e(reportQuery($report,$page['filters'],['format'=>'pdf'])) ?>" target="_blank" rel="noopener">PDF</a>
            <a class="contact-button contact-button-primary" href="reportes.php?<?= $e(reportQuery($report,$page['filters'],['format'=>'xlsx'])) ?>">Excel</a>
        </div>
    </div>
    <dl class="report-filters-applied"><?php foreach($result['filterSummary'] as [$label,$value]): ?><div><dt><?= $e($label) ?></dt><dd><?= $e($value) ?></dd></div><?php endforeach; ?></dl>
    <?php if($result['truncated']): ?><p class="notice" role="status">En pantalla se muestran las primeras <?= count($result['rows']) ?> filas. Descarga el Excel para verlas todas o ajusta los filtros.</p><?php endif; ?>
    <?php if(!$result['rows']): ?><p class="contact-empty">No hay datos que coincidan con los filtros seleccionados.</p><?php else: ?>
    <div class="contact-table-wrap report-table-wrap" role="region" aria-label="<?= $e($report['title']) ?>" tabindex="0"><table class="report-table">
        <thead><tr><?php foreach($result['columns'] as $column): ?><th scope="col" class="<?= in_array($column['type'],['number','money'],true)?'report-number':'' ?>"><?= $e($column['label']) ?></th><?php endforeach; ?></tr></thead>
        <tbody><?php foreach($result['rows'] as $row): ?><tr><?php foreach($result['columns'] as $column): ?><td class="<?= in_array($column['type'],['number','money'],true)?'report-number':'' ?>"><?= $e(reportCell($column,$row)) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
        <?php if($result['totals']): ?><tfoot><tr><?php foreach($result['columns'] as $i=>$column): ?><?php if(isset($result['totals'][$column['key']])): ?><td class="report-number"><?= $e(reportNumber($result['totals'][$column['key']],$column['decimals']??2)) ?></td><?php else: ?><<?= $i===0?'th scope="row"':'td' ?>><?= $i===0?'Total':'' ?></<?= $i===0?'th':'td' ?>><?php endif; ?><?php endforeach; ?></tr></tfoot><?php endif; ?>
    </table></div>
    <?php endif; ?>
    <?php if($result['summary']): ?><dl class="report-summary"><?php foreach($result['summary'] as [$label,$value]): ?><div><dt><?= $e($label) ?></dt><dd><?= $e($value) ?></dd></div><?php endforeach; ?></dl><?php endif; ?>
    <?php foreach($result['notes'] as $note): ?><p class="report-note"><?= $e($note) ?></p><?php endforeach; ?>
    <?php $renderDialog($report,$page['filters'],$page['options']); ?>
</section>
<?php else: ?>
<section class="report-catalog" aria-labelledby="reports-title">
    <div class="contact-toolbar"><div><p class="eyebrow"><?= $e(mb_strtoupper($moduleName)) ?> · REPORTES</p><h1 id="reports-title">Reportes</h1><p class="section-subtitle">Elige un reporte, indica los filtros y genéralo en pantalla, PDF o Excel.</p></div></div>
    <?php if($page['errors']&&!$report): ?><div class="notice notice-error" role="alert"><?php foreach($page['errors'] as $error): ?><p><?= $e($error) ?></p><?php endforeach; ?></div><?php endif; ?>
    <?php if(!$page['catalog']): ?><p class="contact-empty">Tu grupo de acceso no tiene reportes disponibles en este módulo.</p><?php endif; ?>
    <?php $groups=[];foreach($page['catalog'] as $item)$groups[$item['group']][]=$item; ?>
    <?php foreach($groups as $group=>$items): ?>
    <h2 class="report-group-title"><?= $e($group) ?></h2>
    <div class="report-cards"><?php foreach($items as $item): ?>
        <button class="report-card" type="button" data-report-open="<?= $e($item['key']) ?>" aria-haspopup="dialog">
            <span class="report-card-title"><?= $e($item['title']) ?></span>
            <span class="report-card-text"><?= $e($item['description']) ?></span>
            <span class="report-card-action">Generar <span aria-hidden="true">→</span></span>
        </button>
    <?php endforeach; ?></div>
    <?php endforeach; ?>
    <?php foreach($page['catalog'] as $key=>$item): ?>
        <?php $own=$report&&$report['key']===$key; ?>
        <?php $renderDialog($item,$own?$page['filters']:$page['defaults'][$key],$page['optionsByReport'][$key],$own?$page['errors']:[],($page['open']??'')===$key); ?>
    <?php endforeach; ?>
</section>
<?php endif; ?>
