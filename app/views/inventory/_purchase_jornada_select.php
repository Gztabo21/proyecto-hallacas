<?php
/** @var array<int,array<string,mixed>> $jornadasForPurchases */
/** @var string $selectId */
/** @var string $selectName */
/** @var int $selectedJornadaId */
/** @var bool $required */
$required = $required ?? true;
$selectedJornadaId = (int)($selectedJornadaId ?? 0);
?>
<label class="form-label" for="<?= h($selectId) ?>">Jornada <?php if ($required): ?><span class="text-danger">*</span><?php endif; ?></label>
<?php $selectClass = $selectClass ?? 'form-select'; ?>
<select name="<?= h($selectName) ?>" id="<?= h($selectId) ?>" class="<?= h($selectClass) ?>" <?= $required ? 'required' : '' ?>>
  <option value="">— Seleccionar jornada —</option>
  <?php foreach ($jornadasForPurchases as $j): ?>
  <option value="<?= (int)$j['id'] ?>" <?= $selectedJornadaId === (int)$j['id'] ? 'selected' : '' ?>><?= h($j['name'] . ' (' . $j['fecha'] . ')') ?></option>
  <?php endforeach; ?>
</select>