<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #222; }
  h1 { font-size: 14px; margin: 0 0 4px; }
  .meta { font-size: 7px; color: #555; margin-bottom: 8px; line-height: 1.35; }
  h2 { font-size: 10px; margin: 10px 0 4px; }
  h3 { font-size: 9px; margin: 6px 0 3px; }
  table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
  th, td { border: 1px solid #ccc; padding: 2px 3px; text-align: left; vertical-align: top; }
  th { background: #eee; font-weight: bold; }
  tfoot td { font-weight: bold; background: #f5f5f5; }
  .num { text-align: right; }
  .muted { color: #666; }
  .page-break { page-break-before: always; }
</style>
</head>
<body>
<h1><?= h(APP_NAME) ?> — <?= h($pdfTitle) ?></h1>
<p class="meta">
  Generado: <?= h($generatedAt) ?><br>
  Jornada: <?= h($filterLabels['jornada']) ?> · Misión: <?= h($filterLabels['mision']) ?> ·
  Miembro: <?= h($filterLabels['miembro']) ?> · Referencia: <?= h($filterLabels['referencia']) ?>
</p>

<h2>Resumen por jornada y misión</h2>
<?php if ($resumen === []): ?>
<p class="muted">Sin pagos que coincidan con el filtro.</p>
<?php else: ?>
<table>
  <thead>
    <tr>
      <th>Jornada</th><th>Fecha</th><th>Misión</th>
      <th class="num">Pagos</th><th class="num">Hallacas</th><th class="num">Monto (USD)</th>
      <th class="num">Confirm.</th><th class="num">Pend.</th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($resumen as $r): ?>
  <tr>
    <td><?= h($r['jornada_name']) ?></td>
    <td><?= h($r['jornada_fecha']) ?></td>
    <td><?= h($r['mission_name']) ?></td>
    <td class="num"><?= (int)$r['pagos'] ?></td>
    <td class="num"><?= (int)$r['hallacas'] ?></td>
    <td class="num"><?= !empty($r['usd_parcial']) ? money($r['usd']) . ' *' : money($r['usd']) ?></td>
    <td class="num"><?= (int)$r['confirmados'] ?></td>
    <td class="num"><?= (int)$r['pendientes'] ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot>
  <tr>
    <td colspan="3">Total</td>
    <td class="num"><?= (int)$totales['pagos'] ?></td>
    <td class="num"><?= (int)$totales['hallacas'] ?></td>
    <td class="num"><?= !empty($totales['usd_parcial']) ? money($totales['usd']) . ' *' : money($totales['usd']) ?></td>
    <td class="num"><?= (int)$totales['confirmados'] ?></td>
    <td class="num"><?= (int)$totales['pendientes'] ?></td>
  </tr>
  </tfoot>
</table>
<p class="muted">* Incluye pagos en Bs. sin tasa registrada (no sumados al total USD).</p>
<?php endif; ?>

<?php foreach ($jornadaBlocks as $bi => $block): ?>
<?php if ($bi > 0): ?><div class="page-break"></div><?php endif; ?>
<h2>Jornada: <?= h($block['jornada_name']) ?> <span class="muted">(<?= h($block['jornada_fecha']) ?>)</span></h2>
<?php foreach ($block['missions'] as $ms): ?>
<h3>Misión: <?= h($ms['mission_name']) ?></h3>
<table>
  <thead>
    <tr>
      <th>Pago</th><th>Miembro</th><th class="num">Hall.</th><th class="num">Monto</th><th>Mon.</th>
      <th class="num">USD</th><th>Método</th><th>Ref.</th><th>Estado</th><th>Registró</th><th>Confirmó</th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($ms['rows'] as $p):
    $fechaPago = !empty($p['fecha_pago']) ? substr((string)$p['fecha_pago'], 0, 10) : substr((string)$p['fecha'], 0, 10);
    $usd = Pago::montoUsd($p);
  ?>
  <tr>
    <td><?= h($fechaPago) ?></td>
    <td><?= h($p['member_name']) ?></td>
    <td class="num"><?= (int)$p['hallacas'] ?></td>
    <td class="num"><?= money($p['monto']) ?></td>
    <td><?= h($p['moneda']) ?></td>
    <td class="num"><?= $usd !== null ? money($usd) : '—' ?></td>
    <td><?= h($p['metodo']) ?></td>
    <td><?= h($p['referencia'] ?? '—') ?></td>
    <td><?= h(ucfirst((string)$p['status'])) ?></td>
    <td><?= h($p['creado_por'] ?? '—') ?></td>
    <td><?= (($p['status'] ?? '') === 'confirmado') ? h($p['confirmado_por_name'] ?? '—') : '—' ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endforeach; ?>
<?php endforeach; ?>
</body>
</html>