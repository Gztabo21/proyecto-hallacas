<?php
class PaymentController {
    public static function canAccessPaymentsModule(): bool {
        if (!Auth::isAdmin() && !Auth::isCoordinator() && !Auth::isJornadaAdmin()) {
            return false;
        }
        return Auth::isAdmin() || Auth::can('pagos', 'create') || Auth::can('pagos', 'edit');
    }

    /** @return array{jornada_id:?int,mission_id:?int,member_id:?int,referencia:string} */
    public static function historialFiltersFromRequest(): array {
        return [
            'jornada_id' => isset($_GET['hist_jornada_id']) && $_GET['hist_jornada_id'] !== ''
                ? (int)$_GET['hist_jornada_id'] : null,
            'mission_id' => isset($_GET['hist_mission_id']) && $_GET['hist_mission_id'] !== ''
                ? (int)$_GET['hist_mission_id'] : null,
            'member_id' => isset($_GET['hist_member_id']) && $_GET['hist_member_id'] !== ''
                ? (int)$_GET['hist_member_id'] : null,
            'referencia' => trim((string)($_GET['hist_referencia'] ?? '')),
        ];
    }

    /**
     * @param array{jornada_id:?int,mission_id:?int,member_id:?int,referencia:string} $historialFilters
     * @return array{0:string,1:array<int,mixed>}
     */
    private static function historialWhereSql(array $historialFilters): array {
        $w = 'WHERE 1=1';
        $p = [];
        if (!empty($historialFilters['jornada_id'])) {
            $w .= ' AND e.jornada_id = ?';
            $p[] = (int)$historialFilters['jornada_id'];
        }
        if (!empty($historialFilters['mission_id'])) {
            $w .= ' AND e.mission_id = ?';
            $p[] = (int)$historialFilters['mission_id'];
        }
        if (!empty($historialFilters['member_id'])) {
            $w .= ' AND e.member_id = ?';
            $p[] = (int)$historialFilters['member_id'];
        }
        $ref = trim((string)($historialFilters['referencia'] ?? ''));
        if ($ref !== '') {
            $w .= ' AND (p.referencia = ? OR p.referencia LIKE ?)';
            $p[] = $ref;
            $p[] = '%' . $ref;
        }
        if (Auth::isCoordinator() && !Auth::isAdmin()) {
            $w .= ' AND e.mission_id = ?';
            $p[] = Auth::missionId();
        } elseif (Auth::isJornadaAdmin() && !Auth::isAdmin()) {
            $ids = Auth::jornadaIds();
            if ($ids === []) {
                $w .= ' AND 1=0';
            } else {
                $w .= ' AND e.jornada_id IN (' . implode(',', array_map('intval', $ids)) . ')';
            }
        }
        return [$w, $p];
    }

    /** @return list<array<string,mixed>> */
    public static function fetchHistorialPagosForReport(array $historialFilters): array {
        [$w2, $p2] = self::historialWhereSql($historialFilters);
        return DB::query(
            "SELECT p.*, e.id AS entrega_id, e.mission_id, e.jornada_id, e.member_id,
                    u.name AS member_name, m.name AS mission_name, j.name AS jornada_name, j.fecha AS jornada_fecha,
                    uc.name AS creado_por, ucf.name AS confirmado_por_name
             FROM pagos p
             JOIN entregas e ON e.id=p.entrega_id
             JOIN users u ON u.id=e.member_id
             JOIN missions m ON m.id=e.mission_id
             JOIN jornadas j ON j.id=e.jornada_id
             LEFT JOIN users uc ON uc.id=p.created_by
             LEFT JOIN users ucf ON ucf.id=p.confirmado_por
             $w2
             ORDER BY j.fecha DESC, j.name, m.name, COALESCE(p.fecha_pago, p.fecha) DESC, p.id DESC",
            $p2
        )->fetchAll();
    }

    /**
     * @param array{jornada_id:?int,mission_id:?int,member_id:?int,referencia:string} $historialFilters
     * @return array{resumen:list<array<string,mixed>>,blocks:list<array<string,mixed>>,totales:array<string,mixed>}
     */
    private static function buildHistorialPdfPayload(array $rows): array {
        $resumenMap = [];
        $blocks = [];
        $totales = [
            'pagos' => 0,
            'hallacas' => 0,
            'usd' => 0.0,
            'usd_parcial' => false,
            'confirmados' => 0,
            'pendientes' => 0,
        ];
        foreach ($rows as $p) {
            $jid = (int)$p['jornada_id'];
            $mid = (int)$p['mission_id'];
            $key = $jid . '-' . $mid;
            if (!isset($resumenMap[$key])) {
                $resumenMap[$key] = [
                    'jornada_name' => (string)$p['jornada_name'],
                    'jornada_fecha' => (string)($p['jornada_fecha'] ?? ''),
                    'mission_name' => (string)$p['mission_name'],
                    'pagos' => 0,
                    'hallacas' => 0,
                    'usd' => 0.0,
                    'usd_parcial' => false,
                    'confirmados' => 0,
                    'pendientes' => 0,
                ];
            }
            $resumenMap[$key]['pagos']++;
            $h = (int)$p['hallacas'];
            $resumenMap[$key]['hallacas'] += $h;
            $totales['pagos']++;
            $totales['hallacas'] += $h;
            $usd = Pago::montoUsd($p);
            if ($usd !== null) {
                $resumenMap[$key]['usd'] += $usd;
                $totales['usd'] += $usd;
            } else {
                $resumenMap[$key]['usd_parcial'] = true;
                $totales['usd_parcial'] = true;
            }
            $st = (string)($p['status'] ?? '');
            if ($st === 'confirmado') {
                $resumenMap[$key]['confirmados']++;
                $totales['confirmados']++;
            } elseif ($st === 'pendiente') {
                $resumenMap[$key]['pendientes']++;
                $totales['pendientes']++;
            }

            if (!isset($blocks[$jid])) {
                $blocks[$jid] = [
                    'jornada_name' => (string)$p['jornada_name'],
                    'jornada_fecha' => (string)($p['jornada_fecha'] ?? ''),
                    'missions' => [],
                ];
            }
            if (!isset($blocks[$jid]['missions'][$mid])) {
                $blocks[$jid]['missions'][$mid] = [
                    'mission_name' => (string)$p['mission_name'],
                    'rows' => [],
                ];
            }
            $blocks[$jid]['missions'][$mid]['rows'][] = $p;
        }
        $resumen = array_values($resumenMap);
        usort($resumen, static function ($a, $b) {
            $c = strcmp((string)$b['jornada_fecha'], (string)$a['jornada_fecha']);
            return $c !== 0 ? $c : strcmp((string)$a['mission_name'], (string)$b['mission_name']);
        });
        $blockList = [];
        foreach ($blocks as $block) {
            $block['missions'] = array_values($block['missions']);
            $blockList[] = $block;
        }
        return ['resumen' => $resumen, 'blocks' => $blockList, 'totales' => $totales];
    }

    /** @param array{jornada_id:?int,mission_id:?int,member_id:?int,referencia:string} $historialFilters */
    private static function historialFilterLabels(array $historialFilters): array {
        $jLabel = 'Todas';
        $mLabel = 'Todas';
        $memberLabel = 'Todos';
        if (!empty($historialFilters['jornada_id'])) {
            $j = Jornada::find((int)$historialFilters['jornada_id']);
            if ($j) {
                $jLabel = $j['name'] . ' (' . $j['fecha'] . ')';
            }
        }
        if (!empty($historialFilters['mission_id'])) {
            foreach (Mission::all(true) as $m) {
                if ((int)$m['id'] === (int)$historialFilters['mission_id']) {
                    $mLabel = $m['name'];
                    break;
                }
            }
        }
        if (!empty($historialFilters['member_id'])) {
            $u = User::find((int)$historialFilters['member_id']);
            if ($u) {
                $memberLabel = $u['name'];
            }
        }
        $ref = trim((string)($historialFilters['referencia'] ?? ''));
        return [
            'jornada' => $jLabel,
            'mision' => $mLabel,
            'miembro' => $memberLabel,
            'referencia' => $ref !== '' ? $ref : 'Cualquiera',
        ];
    }

    public static function historialPdf(): void {
        require_login();
        if (!self::canAccessPaymentsModule()) {
            http_response_code(403);
            die('Acceso denegado.');
        }
        Pago::ensureSchema();
        $historialFilters = self::historialFiltersFromRequest();
        $embedJid = (int)($_GET['id'] ?? 0);
        $returnRoute = 'payments';
        $returnParams = [];
        if ($embedJid > 0) {
            if (Auth::isJornadaAdmin() && !in_array($embedJid, Auth::jornadaIds(), true) && !Auth::isAdmin()) {
                http_response_code(403);
                die('Acceso denegado.');
            }
            if (empty($historialFilters['jornada_id'])) {
                $historialFilters['jornada_id'] = $embedJid;
            }
            $returnRoute = 'jornada_show';
            $returnParams = ['id' => $embedJid, 'tab' => 'pagos'];
        }
        foreach (['hist_jornada_id', 'hist_mission_id', 'hist_member_id', 'hist_referencia'] as $hk) {
            $v = match ($hk) {
                'hist_jornada_id' => $historialFilters['jornada_id'],
                'hist_mission_id' => $historialFilters['mission_id'],
                'hist_member_id' => $historialFilters['member_id'],
                default => $historialFilters['referencia'] !== '' ? $historialFilters['referencia'] : null,
            };
            if ($v !== null && $v !== '') {
                $returnParams[$hk] = $v;
            }
        }

        if (!class_exists(\Dompdf\Dompdf::class)) {
            flash('error', 'PDF no disponible: falta vendor/autoload.php. Con Docker: docker compose up -d --build (o docker compose exec app composer install).');
            redirect($returnRoute, $returnParams);
            return;
        }

        $rows = self::fetchHistorialPagosForReport($historialFilters);
        $payload = self::buildHistorialPdfPayload($rows);
        $resumen = $payload['resumen'];
        $jornadaBlocks = $payload['blocks'];
        $totales = $payload['totales'];
        $filterLabels = self::historialFilterLabels($historialFilters);
        $generatedAt = date('Y-m-d H:i');
        $pdfTitle = $embedJid > 0 ? 'Historial de pagos — jornada' : 'Historial de pagos';

        ob_start();
        include BASE_PATH . '/app/views/payments/pdf_historial.php';
        $html = ob_get_clean();

        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        $fname = 'historial-pagos-' . date('Y-m-d') . '.pdf';
        $dompdf->stream($fname, ['Attachment' => true]);
        exit;
    }

    /**
     * @param array{jornada_id:?int,mission_id:?int,member_id:?int,referencia:string} $historialFilters
     * @return array{recientes:array<int,array<string,mixed>>,total:int,page:int,per:int}
     */
    public static function fetchHistorialPagos(
        array $historialFilters,
        int $page,
        int $per = 10
    ): array {
        [$w2, $p2] = self::historialWhereSql($historialFilters);
        $page = max(1, $page);
        $total = (int)DB::query(
            "SELECT COUNT(*) c FROM pagos p JOIN entregas e ON e.id=p.entrega_id $w2",
            $p2
        )->fetch()['c'];
        $recientes = DB::query(
            "SELECT p.*, e.id AS entrega_id, e.mission_id, e.jornada_id, u.name AS member_name, m.name AS mission_name, j.name AS jornada_name, uc.name AS creado_por, ucf.name AS confirmado_por_name
             FROM pagos p
             JOIN entregas e ON e.id=p.entrega_id
             JOIN users u ON u.id=e.member_id
             JOIN missions m ON m.id=e.mission_id
             JOIN jornadas j ON j.id=e.jornada_id
             LEFT JOIN users uc ON uc.id=p.created_by
             LEFT JOIN users ucf ON ucf.id=p.confirmado_por
             $w2
             ORDER BY p.fecha DESC
             LIMIT " . (int)$per . ' OFFSET ' . (int)(($page - 1) * $per),
            $p2
        )->fetchAll();
        return ['recientes' => $recientes, 'total' => $total, 'page' => $page, 'per' => $per];
    }

    public static function historialFragment(): void {
        require_login();
        if (!self::canAccessPaymentsModule()) {
            http_response_code(403);
            echo 'Acceso denegado.';
            return;
        }
        $historialFilters = self::historialFiltersFromRequest();
        $page = pagination_page('pr');
        $paginationRoute = (string)($_GET['embed_route'] ?? 'payments');
        if ($paginationRoute !== 'jornada_show') {
            $paginationRoute = 'payments';
        }
        $paginationExtra = [];
        if ($paginationRoute === 'jornada_show') {
            $jid = (int)($_GET['id'] ?? 0);
            if ($jid > 0) {
                $paginationExtra = ['id' => $jid, 'tab' => 'pagos'];
                if (empty($historialFilters['jornada_id'])) {
                    $historialFilters['jornada_id'] = $jid;
                }
            }
        }
        $hist = self::fetchHistorialPagos($historialFilters, $page);
        $recientes = $hist['recientes'];
        $historialPagination = [
            'total' => $hist['total'],
            'page' => $hist['page'],
            'per' => $hist['per'],
            'param' => 'pr',
            'route' => $paginationRoute,
            'preserveParams' => $paginationRoute === 'payments' ? ['pf', 'pc', 'pr'] : ['pr'],
            'filters' => array_merge(
                $paginationExtra,
                pagination_query_preserve([
                    'hist_jornada_id' => $historialFilters['jornada_id'],
                    'hist_mission_id' => $historialFilters['mission_id'],
                    'hist_member_id' => $historialFilters['member_id'],
                    'hist_referencia' => $historialFilters['referencia'] !== '' ? $historialFilters['referencia'] : null,
                ])
            ),
        ];
        $paymentsEmbedded = $paginationRoute === 'jornada_show';
        $returnJornadaId = $paymentsEmbedded ? (int)($paginationExtra['id'] ?? 0) : null;
        $hideJornadaCol = $paymentsEmbedded;
        include BASE_PATH . '/app/views/payments/_historial_content.php';
    }

    /** @return array<string,mixed> */
    public static function indexData(
        ?int $jornadaId,
        ?int $missionId,
        string $paginationRoute = 'payments',
        array $paginationExtra = [],
        ?array $historialFilters = null
    ): array {
        Pago::ensureSchema();
        $historialFilters ??= self::historialFiltersFromRequest();
        if ($paginationRoute === 'jornada_show' && empty($historialFilters['jornada_id'])) {
            $embedJid = (int)($paginationExtra['id'] ?? 0);
            if ($embedJid > 0) {
                $historialFilters['jornada_id'] = $embedJid;
            }
        }
        $where = 'WHERE (e.hallacas_entregadas - e.hallacas_pagadas) > 0';
        $params = [];
        if ($jornadaId) {
            $where .= ' AND e.jornada_id = ?';
            $params[] = $jornadaId;
        }
        if ($missionId) {
            $where .= ' AND e.mission_id = ?';
            $params[] = $missionId;
        }
        if (Auth::isCoordinator() && !Auth::isAdmin()) {
            $where .= ' AND e.mission_id = ?';
            $params[] = Auth::missionId();
        }

        $perCancelar = 10;
        $perConfirmar = 10;
        $perRecientes = 10;
        $pageCancelar = pagination_page('pc');
        $pageConfirmar = pagination_page('pf');
        $pageRecientes = pagination_page('pr');

        $totalPendientes = (int)DB::query(
            "SELECT COUNT(*) c FROM entregas e $where",
            $params
        )->fetch()['c'];
        $pendientes = DB::query(
            "SELECT e.*, u.name AS member_name, m.name AS mission_name, j.name AS jornada_name, j.fecha
             FROM entregas e
             JOIN users u ON u.id=e.member_id
             JOIN missions m ON m.id=e.mission_id
             JOIN jornadas j ON j.id=e.jornada_id
             $where
             ORDER BY j.fecha DESC, m.name, u.name
             LIMIT " . (int)$perCancelar . ' OFFSET ' . (int)(($pageCancelar - 1) * $perCancelar),
            $params
        )->fetchAll();

        $whereP = 'WHERE p.status="pendiente"';
        $paramsP = [];
        if ($jornadaId) {
            $whereP .= ' AND e.jornada_id = ?';
            $paramsP[] = $jornadaId;
        }
        if ($missionId) {
            $whereP .= ' AND e.mission_id = ?';
            $paramsP[] = $missionId;
        }
        if (Auth::isCoordinator() && !Auth::isAdmin()) {
            $whereP .= ' AND e.mission_id = ?';
            $paramsP[] = Auth::missionId();
        }
        $totalPagosPendientes = (int)DB::query(
            "SELECT COUNT(*) c FROM pagos p JOIN entregas e ON e.id=p.entrega_id $whereP",
            $paramsP
        )->fetch()['c'];
        $pagosPendientes = DB::query(
            "SELECT p.*, e.id AS entrega_id, u.name AS member_name, m.name AS mission_name, j.name AS jornada_name, j.fecha, uc.name AS creado_por
             FROM pagos p
             JOIN entregas e ON e.id=p.entrega_id
             JOIN users u ON u.id=e.member_id
             JOIN missions m ON m.id=e.mission_id
             JOIN jornadas j ON j.id=e.jornada_id
             LEFT JOIN users uc ON uc.id=p.created_by
             $whereP
             ORDER BY p.fecha ASC
             LIMIT " . (int)$perConfirmar . ' OFFSET ' . (int)(($pageConfirmar - 1) * $perConfirmar),
            $paramsP
        )->fetchAll();

        $hist = self::fetchHistorialPagos($historialFilters, $pageRecientes, $perRecientes);
        $recientes = $hist['recientes'];

        $filterPreserve = array_merge(
            pagination_query_preserve([
                'jornada_id' => $jornadaId,
                'mission_id' => $missionId,
            ]),
            $paginationExtra
        );
        $historialFilterPreserve = array_merge(
            $paginationExtra,
            pagination_query_preserve([
                'hist_jornada_id' => $historialFilters['jornada_id'],
                'hist_mission_id' => $historialFilters['mission_id'],
                'hist_member_id' => $historialFilters['member_id'],
                'hist_referencia' => $historialFilters['referencia'] !== '' ? $historialFilters['referencia'] : null,
            ])
        );
        $pagination = [
            'confirmar' => ['total' => $totalPagosPendientes, 'page' => $pageConfirmar, 'per' => $perConfirmar, 'param' => 'pf'],
            'cancelar' => ['total' => $totalPendientes, 'page' => $pageCancelar, 'per' => $perCancelar, 'param' => 'pc'],
            'recientes' => [
                'total' => $hist['total'],
                'page' => $hist['page'],
                'per' => $hist['per'],
                'param' => 'pr',
                'filters' => $historialFilterPreserve,
            ],
            'params' => ['pf', 'pc', 'pr'],
            'filters' => $filterPreserve,
            'route' => $paginationRoute,
        ];

        return compact('pendientes', 'pagosPendientes', 'recientes', 'pagination', 'historialFilters');
    }

    public static function redirectToList(): void {
        $jid = (int)($_POST['return_jornada_id'] ?? 0);
        if ($jid > 0) {
            redirect('jornada_show', ['id' => $jid, 'tab' => 'pagos']);
            return;
        }
        redirect('payments');
    }

    public static function index(): void {
        require_login();
        if (!self::canAccessPaymentsModule()) {
            http_response_code(403);
            die('Acceso denegado.');
        }
        $jornadaId = isset($_GET['jornada_id']) && $_GET['jornada_id'] !== '' ? (int)$_GET['jornada_id'] : null;
        $missionId = isset($_GET['mission_id']) && $_GET['mission_id'] !== '' ? (int)$_GET['mission_id'] : null;
        extract(self::indexData($jornadaId, $missionId));
        $paymentsEmbedded = false;
        $returnJornadaId = null;
        $jornadas = Jornada::all();
        $missions = Mission::all(true);
        $paymentMembers = User::all('member');
        include BASE_PATH . '/app/views/payments/index.php';
    }

    private static function assertCanAccessPayment(array $p): bool {
        if (Auth::isAdmin()) {
            return true;
        }
        if (Auth::isCoordinator() && Auth::missionId() === (int)($p['mission_id'] ?? 0)) {
            return true;
        }
        if (Auth::isJornadaAdmin() && in_array((int)($p['jornada_id'] ?? 0), Auth::jornadaIds(), true)) {
            return true;
        }
        return false;
    }

    public static function canEditPayment(array $p): bool {
        if (!self::assertCanAccessPayment($p)) {
            return false;
        }
        if (($p['status'] ?? '') === 'confirmado') {
            return Auth::isAdmin();
        }
        return Auth::isAdmin() || Auth::can('pagos', 'edit');
    }

    /** @return array{0: string, 1: string} */
    private static function parseMetodoMonedaFromPost(): array {
        $metodo = (string)($_POST['metodo'] ?? '');
        if ($metodo === 'otro') {
            $metodo = trim($_POST['metodo_otro'] ?? '');
            if ($metodo === '') {
                $metodo = 'Otro';
            }
            $moneda = (($_POST['metodo_otro_currency'] ?? 'VES') === 'USD') ? 'USD' : 'VES';
        } else {
            $moneda = payment_method_currency($metodo);
        }
        return [$metodo, $moneda];
    }

    private static function captureFromUpload(): ?string {
        if (empty($_FILES['captura']) || !is_array($_FILES['captura']) || ($_FILES['captura']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (($_FILES['captura']['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            return null;
        }
        $tmp = $_FILES['captura']['tmp_name'];
        if (!is_uploaded_file($tmp)) {
            return null;
        }
        $size = (int)($_FILES['captura']['size'] ?? 0);
        if ($size <= 0 || $size > 4 * 1024 * 1024) {
            return null;
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? finfo_file($finfo, $tmp) : 'application/octet-stream';
        if ($finfo) {
            finfo_close($finfo);
        }
        if (strpos($mime, 'image/') !== 0) {
            return null;
        }
        $raw = file_get_contents($tmp);
        if ($raw === false) {
            return null;
        }
        return 'data:' . $mime . ';base64,' . base64_encode($raw);
    }

    public static function edit(): void {
        require_login();
        if (!Auth::can('pagos', 'edit') && !Auth::isAdmin()) {
            http_response_code(403);
            die('Acceso denegado.');
        }
        $id = (int)($_GET['id'] ?? 0);
        $pago = Pago::findDetailed($id);
        if (!$pago || !self::canEditPayment($pago)) {
            flash('error', 'No autorizado o pago no encontrado');
            redirect('payments');
            return;
        }
        $returnJornadaId = isset($_GET['jornada_id']) && $_GET['jornada_id'] !== '' ? (int)$_GET['jornada_id'] : null;
        include BASE_PATH . '/app/views/payments/edit.php';
    }

    public static function update(): void {
        require_login();
        if (!csrf_verify()) {
            flash('error', 'CSRF inválido');
            redirect('payments');
        }
        if (!Auth::can('pagos', 'edit') && !Auth::isAdmin()) {
            flash('error', 'No tiene permiso para corregir pagos');
            redirect('payments');
            return;
        }
        $id = (int)($_POST['pago_id'] ?? 0);
        $pago = Pago::findDetailed($id);
        if (!$pago || !self::canEditPayment($pago)) {
            flash('error', 'No autorizado');
            self::redirectToList();
            return;
        }
        [$metodo, $moneda] = self::parseMetodoMonedaFromPost();
        $referencia = trim($_POST['referencia'] ?? '');
        if (payment_requires_referencia($metodo) && $referencia === '') {
            flash('error', 'La referencia es obligatoria para pago móvil');
            redirect('payment_edit', array_filter([
                'id' => $id,
                'jornada_id' => (int)($_POST['return_jornada_id'] ?? 0) ?: null,
            ]));
            return;
        }
        $fechaPago = parse_date_input((string)($_POST['fecha_pago'] ?? ''));
        if ($fechaPago === null) {
            flash('error', 'Indique la fecha en que se realizó el pago');
            redirect('payment_edit', array_filter([
                'id' => $id,
                'jornada_id' => (int)($_POST['return_jornada_id'] ?? 0) ?: null,
            ]));
            return;
        }
        $tasa = (isset($_POST['tasa']) && $_POST['tasa'] !== '') ? (float)$_POST['tasa'] : null;
        $captura = self::captureFromUpload();
        $payload = [
            'hallacas' => (int)($_POST['hallacas'] ?? 0),
            'monto' => (float)($_POST['monto'] ?? 0),
            'moneda' => $moneda,
            'metodo' => $metodo,
            'referencia' => $referencia !== '' ? $referencia : null,
            'tasa' => $tasa,
            'notes' => trim($_POST['notes'] ?? '') ?: null,
            'correccion_nota' => trim($_POST['correccion_nota'] ?? ''),
            'fecha_pago' => $fechaPago,
        ];
        if ($captura !== null) {
            $payload['captura'] = $captura;
        }
        $err = Pago::update($id, $payload);
        if ($err !== null) {
            flash('error', $err);
            redirect('payment_edit', array_filter([
                'id' => $id,
                'jornada_id' => (int)($_POST['return_jornada_id'] ?? 0) ?: null,
            ]));
            return;
        }
        flash('success', 'Pago corregido');
        self::redirectToList();
    }

    public static function show(): void {
        require_login();
        if (!Auth::can('pagos', 'create') && !Auth::can('pagos', 'edit') && !Auth::isAdmin()) {
            http_response_code(403);
            die('Acceso denegado.');
        }
        $id = (int)($_GET['id'] ?? 0);
        $pago = Pago::findDetailed($id);
        if (!$pago || !self::assertCanAccessPayment($pago)) {
            flash('error', 'Pago no encontrado');
            redirect('payments');
            return;
        }
        $montoUsd = Pago::montoUsd($pago);
        include BASE_PATH . '/app/views/payments/show.php';
    }

    public static function captura(): void {
        require_login();
        if (!Auth::can('pagos', 'create') && !Auth::can('pagos', 'edit') && !Auth::isAdmin()) {
            http_response_code(403);
            die('Acceso denegado.');
        }
        $id = (int)($_GET['id'] ?? 0);
        $pago = Pago::findDetailed($id);
        if (!$pago || !self::assertCanAccessPayment($pago)) {
            http_response_code(404);
            die('No encontrado');
        }
        $raw = (string)($pago['captura'] ?? '');
        if ($raw === '') {
            http_response_code(404);
            die('Sin captura');
        }
        if (!str_starts_with($raw, 'data:')) {
            http_response_code(400);
            die('Formato no soportado');
        }
        if (!preg_match('#^data:([^;]+);base64,(.+)$#s', $raw, $m)) {
            http_response_code(400);
            die('Formato inválido');
        }
        $mime = $m[1];
        $bin = base64_decode($m[2], true);
        if ($bin === false) {
            http_response_code(400);
            die('Datos inválidos');
        }
        $ext = 'jpg';
        if (str_contains($mime, 'png')) {
            $ext = 'png';
        } elseif (str_contains($mime, 'webp')) {
            $ext = 'webp';
        }
        $download = isset($_GET['download']);
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . strlen($bin));
        if ($download) {
            header('Content-Disposition: attachment; filename="captura-pago-' . $id . '.' . $ext . '"');
        } else {
            header('Content-Disposition: inline; filename="captura-pago-' . $id . '.' . $ext . '"');
        }
        echo $bin;
        exit;
    }

    public static function confirm(): void {
        require_login();
        if (!Auth::can('pagos', 'edit')) {
            flash('error', 'No tiene permiso para confirmar pagos');
            redirect('payments');
            return;
        }
        if (!csrf_verify()) { flash('error','CSRF inválido'); redirect('payments'); }
        $id = (int)($_POST['pago_id'] ?? 0);
        if (Pago::confirmar($id, (int)Auth::user()['id'])) {
            flash('success','Pago confirmado y aplicado a la entrega');
        } else {
            flash('error','No se pudo confirmar el pago');
        }
        self::redirectToList();
    }


    public static function delete(): void {
        require_login();
        if (!csrf_verify()) {
            flash('error', 'CSRF inválido');
            redirect('payments');
        }
        if (!Auth::can('pagos', 'delete')) {
            flash('error', 'No tiene permiso para eliminar pagos');
            redirect('payments');
            return;
        }
        $id = (int)($_POST['pago_id'] ?? 0);
        $p = Pago::find($id);
        if (!$p) {
            flash('error', 'Pago no encontrado');
            redirect('payments');
            return;
        }
        $e = Entrega::find((int)$p['entrega_id']);
        if (!$e) {
            flash('error', 'Entrega no encontrada');
            redirect('payments');
            return;
        }
        if (!Auth::isAdmin()) {
            if (Auth::isCoordinator() && Auth::missionId() !== (int)$e['mission_id']) {
                flash('error', 'No autorizado');
                redirect('payments');
                return;
            }
            if (Auth::isJornadaAdmin() && !in_array((int)$e['jornada_id'], Auth::jornadaIds(), true)) {
                flash('error', 'No autorizado');
                redirect('payments');
                return;
            }
            if ($p['status'] === 'confirmado') {
                flash('error', 'Solo el administrador puede eliminar pagos ya confirmados');
                redirect('payments');
                return;
            }
        }
        try {
            Pago::delete($id);
            flash('success', 'Pago eliminado');
        } catch (Throwable $ex) {
            flash('error', $ex->getMessage());
        }
        self::redirectToList();
    }

    public static function storeMethod(): void {
        require_role('admin');
        if (!csrf_verify()) { flash('error','CSRF inválido'); redirect('payments'); }
        $method = trim($_POST['new_payment_method'] ?? '');
        $currency = (($_POST['new_payment_method_currency'] ?? 'VES') === 'USD') ? 'USD' : 'VES';
        if ($method === '') { flash('error','Indique el nombre del método'); redirect('payments'); return; }
        $methods = payment_methods();
        $names = array_column($methods, 'name');
        if (!in_array($method, $names, true)) {
            $methods[] = ['name' => $method, 'currency' => $currency];
            set_setting('payment_methods', json_encode($methods, JSON_UNESCAPED_UNICODE));
        }
        flash('success','Método de pago agregado');
        redirect('payments');
    }
}
