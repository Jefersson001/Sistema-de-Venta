<?php
$currentPhase = null;
foreach ($phases as $index => $phase) {
    if ($phase['current']) { $currentPhase = $phase; $currentPosition = $index + 1; break; }
}
?>
<div class="request-progress" data-request-progress>
    <button class="request-progress-toggle" type="button" data-progress-toggle aria-expanded="false" aria-controls="request-phase-list" hidden>
        <span><small>FASE ACTUAL <span data-phase-position><?= (int)($currentPosition ?? 1) ?> / <?= count($phases) ?></span></small><strong data-phase-label><?= $e($currentPhase['label'] ?? 'Solicitud enviada') ?></strong></span>
        <span class="progress-disclosure"><span data-progress-action>Ver fases</span><span aria-hidden="true">⌄</span></span>
    </button>
    <ol id="request-phase-list" class="request-phases" style="--request-phase-count: <?= count($phases) ?>" aria-label="Fases de la solicitud">
    <?php foreach($phases as $phase): ?>
        <li class="<?= $phase['current']?'phase-current':($phase['recorded']?'phase-recorded':'') ?>" <?= $phase['current']?'aria-current="step"':'' ?>><span><?= kontaIcon($phase['recorded']?'check':'closing') ?></span><strong><?= $e($phase['label']) ?></strong></li>
    <?php endforeach; ?>
    </ol>
</div>
