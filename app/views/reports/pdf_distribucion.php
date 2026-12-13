<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #222; }
  h1 { font-size: 15px; margin: 0 0 4px; }
  .meta { font-size: 8px; color: #555; margin-bottom: 10px; line-height: 1.4; }
  h2 { font-size: 11px; margin: 12px 0 5px; }
  h3 { font-size: 10px; margin: 8px 0 4px; color: #333; }
  table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
  th, td { border: 1px solid #ccc; padding: 3px 4px; text-align: left; vertical-align: top; }
  th { background: #eee; font-weight: bold; }
  tfoot td { font-weight: bold; background: #f5f5f5; }
  .num { text-align: right; }
  .muted { color: #666; font-size: 8px; }
  .page-break { page-break-before: always; }
</style>
</head>
<body>
<h1><?= h(APP_NAME) ?> — <?= h($pdfTitle) ?></h1>
<p class="meta">
  Generado: <?= h($generatedAt) ?><br>
  Jornada: <?= h($filterLabels['jornada']) ?> · Misión: <?= h($filterLabels['mision']) ?> · Estados: <?= h($filterLabels['estados']) ?>
</p>

<h2>Resumen por estado</h2>
<table>
  <thead>
    <tr>
      <th>Estado</th><th class="num">Entregas</th><th class="num">Hall. entreg.</th><th class="num">Hall. pag.</th><th class="num">Hall. pend.</th><th class="num">Monto pagado</th>
    </tr>
  </thead>
  <tbody>
  <?php
  $tRows = $tEnt = $tPag = $tPend = 0;
  $tMonto = 0.0;
  foreach (['pendiente', 'parcial', 'pagado'] as $st):
      $b = $resumenEstado[$st] ?? ['filas' => 0, 'ent' => 0, 'pag' => 0, 'monto' => 0.0];
      $pend = (int)$b['ent'] - (int)$b['pag'];
      $tRows += (int)$b['filas']; $tEnt += (int)$b['ent']; $tPag += (int)$b['pag']; $tPend += $pend;
      $tMonto += (float)$b['monto'];
  ?>
  <tr>
    <td><?= h(ucfirst($st)) ?></td>
    <td class="num"><?= (int)$b['filas'] ?></td>
    <td class="num"><?= (int)$b['ent'] ?></td>
    <td class="num"><?= (int)$b['pag'] ?></td>
    <td class="num"><?= $pend ?></td>
    <td class="num"><?= money($b['monto']) ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot>
  <tr>
    <td>Total</td>
    <td class="num"><?= $tRows ?></td>
    <td class="num"><?= $tEnt ?></td>
    <td class="num"><?= $tPag ?></td>
    <td class="num"><?= $tPend ?></td>
    <td class="num"><?= money($tMonto) ?></td>
  </tr>
  </tfoot>
</table>

<?php foreach ($jornadaBlocks as $blockIdx => $block): ?>
<?php if ($blockIdx > 0): ?><div class="page-break"></div><?php endif; ?>
<h2>Jornada: <?= h($block['jornada_name']) ?> <span class="muted">(<?= h($block['jornada_fecha']) ?>)</span></h2>

<h3>Resumen por misión y estado</h3>
<table>
  <thead>
    <tr>
      <th>Misión</th>
      <th class="num">Pendiente</th><th class="num">Parcial</th><th class="num">Pagado</th>
      <th class="num">Total entreg.</th><th class="num">Monto</th>
    </tr>
  </thead>
  <tbody>
  <?php
  $mPend = $mPar = $mPag = $mEnt = 0; $mMonto = 0.0;
  foreach ($block['missions'] as $ms):
      $mPend += (int)$ms['por_estado']['pendiente'];
      $mPar += (int)$ms['por_estado']['parcial'];
      $mPag += (int)$ms['por_estado']['pagado'];
      $mEnt += (int)$ms['entregadas'];
      $mMonto += (float)$ms['monto'];
  ?>
  <tr>
    <td><?= h($ms['mission_name']) ?></td>
    <td class="num"><?= (int)$ms['por_estado']['pendiente'] ?></td>
    <td class="num"><?= (int)$ms['por_estado']['parcial'] ?></td>
    <td class="num"><?= (int)$ms['por_estado']['pagado'] ?></td>
    <td class="num"><?= (int)$ms['entregadas'] ?></td>
    <td class="num"><?= money($ms['monto']) ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  <?php if ($block['missions'] !== []): ?>
  <tfoot>
  <tr>
    <td>Subtotal jornada</td>
    <td class="num"><?= $mPend ?></td>
    <td class="num"><?= $mPar ?></td>
    <td class="num"><?= $mPag ?></td>
    <td class="num"><?= $mEnt ?></td>
    <td class="num"><?= money($mMonto) ?></td>
  </tr>
  </tfoot>
  <?php endif; ?>
</table>

<?php foreach ($block['missions'] as $ms): ?>
<h3>Misión: <?= h($ms['mission_name']) ?></h3>
<?php if ($ms['rows'] === []): ?>
<p class="muted">Sin entregas en esta misión con los filtros aplicados.</p>
<?php else: ?>
<table>
  <thead>
    <tr>
      <th>Miembro</th><th>Estado</th><th class="num">Entreg.</th><th class="num">Pag.</th><th class="num">Pend.</th><th class="num">Monto</th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($ms['rows'] as $row):
    $pend = (int)$row['hallacas_entregadas'] - (int)$row['hallacas_pagadas'];
  ?>
  <tr>
    <td><?= h($row['member_name']) ?></td>
    <td><?= h(ucfirst((string)$row['status'])) ?></td>
    <td class="num"><?= (int)$row['hallacas_entregadas'] ?></td>
    <td class="num"><?= (int)$row['hallacas_pagadas'] ?></td>
    <td class="num"><?= $pend ?></td>
    <td class="num"><?= money($row['monto_pagado']) ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
<?php endforeach; ?>

<?php endforeach; ?>

<?php if ($jornadaBlocks === []): ?>
<p class="muted">No hay entregas que coincidan con los filtros seleccionados.</p>
<?php endif; ?>
</body>
</html>