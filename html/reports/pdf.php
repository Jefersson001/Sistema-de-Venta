<?php $e='reportEscape';$wide=count($result['columns'])>6; ?>
<!DOCTYPE html>
<html lang="es"><head><meta charset="UTF-8"><title><?= $e($report['title']) ?></title>
<style>
@page { margin: 22mm 12mm 16mm; }
body { font-family: 'DejaVu Sans', sans-serif; font-size: <?= $wide?'7.4pt':'8.4pt' ?>; color: #172033; }
header { position: fixed; top: -16mm; left: 0; right: 0; height: 13mm; border-bottom: 1.4pt solid #1f5f7a; }
header .company { font-size: 10pt; font-weight: bold; }
header .meta { color: #596579; font-size: 7pt; }
header .module { position: absolute; right: 0; top: 0; text-align: right; color: #596579; font-size: 7pt; }
h1 { margin: 0 0 4pt; font-size: 14pt; color: #1f5f7a; }
.filters { margin: 0 0 8pt; color: #3b5363; font-size: 7.4pt; }
.filters span { margin-right: 10pt; }
.filters b { color: #172033; }
table { width: 100%; border-collapse: collapse; }
thead { display: table-header-group; }
th { padding: 4pt 4pt; background: #1f5f7a; color: #fff; text-align: left; font-weight: bold; }
td { padding: 3pt 4pt; border-bottom: 0.5pt solid #dce6ed; vertical-align: top; }
tbody tr:nth-child(even) td { background: #f5f9fb; }
.n { text-align: right; white-space: nowrap; }
tfoot td, tfoot th { padding: 4pt; border-top: 1pt solid #1f5f7a; background: #e8f1f5; font-weight: bold; text-align: left; }
tfoot .n { text-align: right; }
.summary { margin-top: 10pt; }
.summary div { margin-bottom: 2pt; }
.notes { margin-top: 8pt; color: #596579; font-size: 7pt; }
.empty { padding: 16pt 0; color: #596579; }
</style></head>
<body>
<header>
    <div class="company"><?= $e($result['company']['name']) ?></div>
    <div class="meta"><?= $result['company']['tax_id']?'RIF '.$e($result['company']['tax_id']).' · ':'' ?>Generado el <?= $e(reportDisplayDate($result['generated'])) ?></div>
    <div class="module"><?= $e($result['moduleName']) ?> · Reportes</div>
</header>
<h1><?= $e($report['title']) ?></h1>
<div class="filters"><?= implode(' &nbsp;·&nbsp; ',array_map(static fn($f)=>$e($f[0]).': <b>'.$e($f[1]).'</b>',$result['filterSummary'])) ?></div>
<?php if(!$result['rows']): ?><p class="empty">No hay datos que coincidan con los filtros seleccionados.</p><?php else: ?>
<table>
    <thead><tr><?php foreach($result['columns'] as $column): ?><th class="<?= in_array($column['type'],['number','money'],true)?'n':'' ?>"><?= $e($column['label']) ?></th><?php endforeach; ?></tr></thead>
    <tbody><?php foreach($result['rows'] as $row): ?><tr><?php foreach($result['columns'] as $column): ?><td class="<?= in_array($column['type'],['number','money'],true)?'n':'' ?>"><?= $e(reportCell($column,$row)) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
    <?php if($result['totals']): ?><tfoot><tr><?php foreach($result['columns'] as $i=>$column): ?><td class="<?= isset($result['totals'][$column['key']])?'n':'' ?>"><?= isset($result['totals'][$column['key']])?$e(reportNumber($result['totals'][$column['key']],$column['decimals']??2)):($i===0?'Total':'') ?></td><?php endforeach; ?></tr></tfoot><?php endif; ?>
</table>
<?php endif; ?>
<?php if($result['summary']): ?><div class="summary"><?php foreach($result['summary'] as [$label,$value]): ?><div><?= $e($label) ?>: <b><?= $e($value) ?></b></div><?php endforeach; ?></div><?php endif; ?>
<div class="notes"><?php foreach($result['notes'] as $note): ?><div><?= $e($note) ?></div><?php endforeach; ?>
<?php if($result['truncated']): ?><div>El PDF se limitó a <?= count($result['rows']) ?> filas. Usa Excel o ajusta los filtros para ver el resto.</div><?php endif; ?></div>
</body></html>
