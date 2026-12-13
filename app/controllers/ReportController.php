<?php
class ReportController {
    /** @return array{jornadaId:?int,missionId:?int} */
    private static function filtersFromRequest(): array {
        $jornadaId = isset($_GET['jornada_id']) && $_GET['jornada_id'] !== '' ? (int)$_GET['jornada_id'] : null;
        $missionId = isset($_GET['mission_id']) && $_GET['mission_id'] !== '' ? (int)$_GET['mission_id'] : null;
        return ['jornadaId' => $jornadaId, 'missionId' => $missionId];
    }

    /** @return array{porMision:array,porMiembro:array} */
    private static function fetchData(?int $jornadaId, ?int $missionId): array {
        $sql = 'SELECT jm.jornada_id, j.name AS jornada_name, j.fecha, m.id AS mission_id, m.name AS mission_name,
                jm.hallacas_asignadas,
                COALESCE(SUM(e.hallacas_entregadas),0) AS entregadas,
                COALESCE(SUM(e.hallacas_pagadas),0) AS pagadas,
                COALESCE(SUM(e.monto_pagado),0) AS monto_pagado
               FROM jornada_mision jm
               JOIN jornadas j ON j.id=jm.jornada_id
               JOIN missions m ON m.id=jm.mission_id
               LEFT JOIN entregas e ON e.jornada_id=jm.jornada_id AND e.mission_id=jm.mission_id
               WHERE 1=1';
        $p = [];
        if ($jornadaId) { $sql .= ' AND jm.jornada_id=?'; $p[] = $jornadaId; }
        if ($missionId) { $sql .= ' AND jm.mission_id=?'; $p[] = $missionId; }
        if (!Auth::isAdmin()) {
            $sql .= ' AND jm.mission_id=?';
            $p[] = Auth::missionId();
        }
        $sql .= ' GROUP BY jm.jornada_id, jm.mission_id, j.name, j.fecha, m.name, jm.hallacas_asignadas ORDER BY j.fecha DESC, m.name';
        $porMision = DB::query($sql, $p)->fetchAll();

        $sql2 = 'SELECT e.member_id, u.name AS member_name, m.name AS mission_name,
                 SUM(e.hallacas_entregadas) AS entregadas,
                 SUM(e.hallacas_pagadas) AS pagadas,
                 SUM(e.monto_pagado) AS monto_pagado,
                 COUNT(DISTINCT e.jornada_id) AS jornadas
                FROM entregas e
                JOIN users u ON u.id=e.member_id
                JOIN missions m ON m.id=e.mission_id
                WHERE 1=1';
        $p2 = [];
        if ($jornadaId) { $sql2 .= ' AND e.jornada_id=?'; $p2[] = $jornadaId; }
        if ($missionId) { $sql2 .= ' AND e.mission_id=?'; $p2[] = $missionId; }
        if (!Auth::isAdmin()) { $sql2 .= ' AND e.mission_id=?'; $p2[] = Auth::missionId(); }
        $sql2 .= ' GROUP BY e.member_id, e.mission_id, u.name, m.name ORDER BY u.name';
        $porMiembro = DB::query($sql2, $p2)->fetchAll();

        return ['porMision' => $porMision, 'porMiembro' => $porMiembro];
    }

    private static function filterLabels(?int $jornadaId, ?int $missionId, array $jornadas, array $missions): array {
        $jLabel = 'Todas';
        $mLabel = 'Todas';
        if ($jornadaId) {
            foreach ($jornadas as $j) {
                if ((int)$j['id'] === $jornadaId) {
                    $jLabel = $j['name'] . ' (' . $j['fecha'] . ')';
                    break;
                }
            }
        }
        if ($missionId) {
            foreach ($missions as $m) {
                if ((int)$m['id'] === $missionId) {
                    $mLabel = $m['name'];
                    break;
                }
            }
        }
        return ['jornada' => $jLabel, 'mision' => $mLabel];
    }

    public static function index(): void {
        require_login();
        $canSummary = Auth::isAdmin() || Auth::role() === 'coordinator';
        if (!$canSummary && !self::canAccessDistribucionReports()) {
            http_response_code(403);
            die('Acceso denegado.');
        }
        $porMision = [];
        $porMiembro = [];
        if ($canSummary) {
            $f = self::filtersFromRequest();
            $data = self::fetchData($f['jornadaId'], $f['missionId']);
            $porMision = $data['porMision'];
            $porMiembro = $data['porMiembro'];
        }
        $jornadas = Jornada::all();
        if (Auth::isJornadaAdmin() && !Auth::isAdmin() && !Auth::isCoordinator()) {
            $jornadas = array_values(array_filter($jornadas, static fn ($j) => in_array((int)$j['id'], Auth::jornadaIds(), true)));
        }
        $missions = Mission::all(true);
        $distEstadoParsed = entrega_estado_filters_from_request();
        include BASE_PATH . '/app/views/reports/index.php';
    }

    public static function pdf(): void {
        require_login();
        if (!Auth::isAdmin() && Auth::role() !== 'coordinator') {
            http_response_code(403);
            die('Acceso denegado.');
        }
        if (!class_exists(\Dompdf\Dompdf::class)) {
            flash('error', 'PDF no disponible: falta vendor/autoload.php. Con Docker: docker compose up -d --build (o docker compose exec app composer install). Sin Docker: composer install en la raíz del proyecto.');
            $f = self::filtersFromRequest();
            $params = [];
            if ($f['jornadaId']) {
                $params['jornada_id'] = $f['jornadaId'];
            }
            if ($f['missionId']) {
                $params['mission_id'] = $f['missionId'];
            }
            redirect('reports', $params);
            return;
        }
        $f = self::filtersFromRequest();
        $data = self::fetchData($f['jornadaId'], $f['missionId']);
        $porMision = $data['porMision'];
        $porMiembro = $data['porMiembro'];
        $jornadas = Jornada::all();
        $missions = Mission::all(true);
        $filterLabels = self::filterLabels($f['jornadaId'], $f['missionId'], $jornadas, $missions);
        $generatedAt = date('Y-m-d H:i');

        ob_start();
        include BASE_PATH . '/app/views/reports/pdf.php';
        $html = ob_get_clean();

        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        $fname = 'reporte-hallacas-' . date('Y-m-d') . '.pdf';
        $dompdf->stream($fname, ['Attachment' => true]);
        exit;
    }

    public static function canAccessDistribucionReports(): bool {
        return Auth::isAdmin() || Auth::isCoordinator() || Auth::isJornadaAdmin();
    }

    /** @return array{jornadaId:?int,missionId:int,estados:list<string>} */
    private static function distribucionFiltersFromRequest(?int $fixedJornadaId = null): array {
        $jornadaId = $fixedJornadaId;
        if ($jornadaId === null) {
            $jornadaId = isset($_GET['jornada_id']) && $_GET['jornada_id'] !== '' ? (int)$_GET['jornada_id'] : null;
        }
        $parsed = entrega_estado_filters_from_request();
        return [
            'jornadaId' => $jornadaId,
            'missionId' => distribucion_mission_id_from_request(),
            'estados' => $parsed['estados'],
        ];
    }

    private static function assertJornadaDistribucionAccess(int $jornadaId): void {
        if (Auth::isJornadaAdmin() && !in_array($jornadaId, Auth::jornadaIds(), true)) {
            http_response_code(403);
            die('Acceso denegado.');
        }
    }

    /** @param list<string> $estados */
    private static function fetchDistribucionEntregas(?int $jornadaId, int $missionId, array $estados): array {
        $sql = 'SELECT e.id, e.jornada_id, j.name AS jornada_name, j.fecha AS jornada_fecha,
                       e.mission_id, m.name AS mission_name, e.member_id, u.name AS member_name,
                       e.hallacas_entregadas, e.hallacas_pagadas, e.monto_pagado, e.status
                FROM entregas e
                JOIN jornadas j ON j.id = e.jornada_id
                JOIN missions m ON m.id = e.mission_id
                JOIN users u ON u.id = e.member_id
                WHERE e.hallacas_entregadas > 0';
        $p = [];
        if ($jornadaId) {
            $sql .= ' AND e.jornada_id = ?';
            $p[] = $jornadaId;
        }
        if ($missionId > 0) {
            $sql .= ' AND e.mission_id = ?';
            $p[] = $missionId;
        }
        if ($estados !== []) {
            $ph = implode(',', array_fill(0, count($estados), '?'));
            $sql .= " AND e.status IN ($ph)";
            foreach ($estados as $st) {
                $p[] = $st;
            }
        }
        if (!Auth::isAdmin()) {
            if (Auth::isCoordinator()) {
                $sql .= ' AND e.mission_id = ?';
                $p[] = Auth::missionId();
            } elseif (Auth::isJornadaAdmin()) {
                $ids = Auth::jornadaIds();
                if ($ids === []) {
                    $sql .= ' AND 1=0';
                } else {
                    $sql .= ' AND e.jornada_id IN (' . implode(',', array_map('intval', $ids)) . ')';
                }
            }
        }
        $sql .= ' ORDER BY j.fecha DESC, j.name, m.name, u.name';
        return DB::query($sql, $p)->fetchAll();
    }

    /** @return array{resumenEstado:array,jornadaBlocks:list<array>} */
    private static function buildDistribucionPdfPayload(array $rows): array {
        $resumenEstado = [
            'pendiente' => ['filas' => 0, 'ent' => 0, 'pag' => 0, 'monto' => 0.0],
            'parcial' => ['filas' => 0, 'ent' => 0, 'pag' => 0, 'monto' => 0.0],
            'pagado' => ['filas' => 0, 'ent' => 0, 'pag' => 0, 'monto' => 0.0],
        ];
        $byJornada = [];
        foreach ($rows as $r) {
            $st = (string)($r['status'] ?? 'pendiente');
            if (!isset($resumenEstado[$st])) {
                $st = 'pendiente';
            }
            $resumenEstado[$st]['filas']++;
            $resumenEstado[$st]['ent'] += (int)$r['hallacas_entregadas'];
            $resumenEstado[$st]['pag'] += (int)$r['hallacas_pagadas'];
            $resumenEstado[$st]['monto'] += (float)$r['monto_pagado'];

            $jid = (int)$r['jornada_id'];
            $mid = (int)$r['mission_id'];
            if (!isset($byJornada[$jid])) {
                $byJornada[$jid] = [
                    'jornada_name' => (string)$r['jornada_name'],
                    'jornada_fecha' => (string)$r['jornada_fecha'],
                    'missions' => [],
                ];
            }
            if (!isset($byJornada[$jid]['missions'][$mid])) {
                $byJornada[$jid]['missions'][$mid] = [
                    'mission_name' => (string)$r['mission_name'],
                    'por_estado' => ['pendiente' => 0, 'parcial' => 0, 'pagado' => 0],
                    'entregadas' => 0,
                    'monto' => 0.0,
                    'rows' => [],
                ];
            }
            $estKey = (string)($r['status'] ?? 'pendiente');
            if (!isset($byJornada[$jid]['missions'][$mid]['por_estado'][$estKey])) {
                $estKey = 'pendiente';
            }
            $byJornada[$jid]['missions'][$mid]['por_estado'][$estKey]++;
            $byJornada[$jid]['missions'][$mid]['entregadas'] += (int)$r['hallacas_entregadas'];
            $byJornada[$jid]['missions'][$mid]['monto'] += (float)$r['monto_pagado'];
            $byJornada[$jid]['missions'][$mid]['rows'][] = $r;
        }
        $jornadaBlocks = [];
        foreach ($byJornada as $block) {
            $block['missions'] = array_values($block['missions']);
            $jornadaBlocks[] = $block;
        }
        return ['resumenEstado' => $resumenEstado, 'jornadaBlocks' => $jornadaBlocks];
    }

    private static function distribucionFilterLabels(?int $jornadaId, int $missionId, array $estados, array $jornadas, array $missions): array {
        $labels = self::filterLabels($jornadaId, $missionId ?: null, $jornadas, $missions);
        $labels['estados'] = entrega_estado_filtro_label($estados);
        return $labels;
    }

    private static function streamDistribucionPdf(
        string $pdfTitle,
        string $filename,
        ?int $jornadaId,
        int $missionId,
        array $estados,
        string $redirectRoute,
        array $redirectParams
    ): void {
        if (!class_exists(\Dompdf\Dompdf::class)) {
            flash('error', 'PDF no disponible: falta vendor/autoload.php. Con Docker: docker compose up -d --build (o docker compose exec app composer install).');
            redirect($redirectRoute, $redirectParams);
            return;
        }
        $rows = self::fetchDistribucionEntregas($jornadaId, $missionId, $estados);
        $payload = self::buildDistribucionPdfPayload($rows);
        $resumenEstado = $payload['resumenEstado'];
        $jornadaBlocks = $payload['jornadaBlocks'];
        $jornadas = Jornada::all();
        if (Auth::isJornadaAdmin() && !Auth::isAdmin() && !Auth::isCoordinator()) {
            $jornadas = array_values(array_filter($jornadas, static fn ($j) => in_array((int)$j['id'], Auth::jornadaIds(), true)));
        }
        $missions = Mission::all(true);
        $filterLabels = self::distribucionFilterLabels($jornadaId, $missionId, $estados, $jornadas, $missions);
        $estadoFilters = $estados;
        $generatedAt = date('Y-m-d H:i');

        ob_start();
        include BASE_PATH . '/app/views/reports/pdf_distribucion.php';
        $html = ob_get_clean();

        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $dompdf->stream($filename, ['Attachment' => true]);
        exit;
    }

    public static function distribucionPdf(): void {
        require_login();
        if (!self::canAccessDistribucionReports()) {
            http_response_code(403);
            die('Acceso denegado.');
        }
        $f = self::distribucionFiltersFromRequest(null);
        if ($f['jornadaId']) {
            self::assertJornadaDistribucionAccess($f['jornadaId']);
        }
        $redirectParams = [];
        if ($f['jornadaId']) {
            $redirectParams['jornada_id'] = $f['jornadaId'];
        }
        if ($f['missionId'] > 0) {
            $redirectParams['mission_id'] = $f['missionId'];
        }
        foreach ($f['estados'] as $st) {
            $redirectParams['entrega_estado'][] = $st;
        }
        self::streamDistribucionPdf(
            'Reporte de distribución por estado',
            'reporte-distribucion-estados-' . date('Y-m-d') . '.pdf',
            $f['jornadaId'],
            $f['missionId'],
            $f['estados'],
            'reports',
            $redirectParams
        );
    }

    public static function jornadaDistribucionPdf(): void {
        require_login();
        if (!self::canAccessDistribucionReports()) {
            http_response_code(403);
            die('Acceso denegado.');
        }
        $jornadaId = (int)($_GET['id'] ?? 0);
        $jornada = Jornada::find($jornadaId);
        if (!$jornada) {
            flash('error', 'Jornada no encontrada');
            redirect('jornadas');
        }
        self::assertJornadaDistribucionAccess($jornadaId);
        $f = self::distribucionFiltersFromRequest($jornadaId);
        $redirectParams = ['id' => $jornadaId, 'tab' => 'entregas'];
        if ($f['missionId'] > 0) {
            $redirectParams['dist_mission_id'] = $f['missionId'];
        }
        foreach ($f['estados'] as $st) {
            $redirectParams['entrega_estado'][] = $st;
        }
        $slug = preg_replace('/[^a-z0-9]+/i', '-', (string)$jornada['name']) ?: 'jornada';
        self::streamDistribucionPdf(
            'Distribución por estado — ' . $jornada['name'],
            'reporte-distribucion-' . $slug . '-' . date('Y-m-d') . '.pdf',
            $jornadaId,
            $f['missionId'],
            $f['estados'],
            'jornada_show',
            $redirectParams
        );
    }
}
