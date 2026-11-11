<?php
// ============================================================
// AUDITORÍA — cargas del CRM, conciliación (los cuatro controles de la spec
// clientes-crm-puntos §7), pasivo de puntos, alertas de importe menor y
// bitácora (auditoria_eventos + ajustes manuales de puntos). Solo lectura.
// Solo rol admin. Cada sección se exporta a CSV con ?export=cargas|conciliacion|bitacora.
// ============================================================
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/includes/roles.php';
if (empty($_SESSION['admin_id'])) {
    header('Location: ' . BASE_URL . '/admin/login.php');
    exit;
}
requireRol(['admin']);
require_once __DIR__ . '/../includes/crm.php';

$pdo = getDB();

const AUD_ACCIONES = [
    'crm_carga'          => 'Carga del CRM',
    'crm_vinculo'        => 'Vínculo con cuenta web',
    'crm_validar'        => 'Validación en caja',
    'crm_rechazar'       => 'Rechazo',
    'crm_reabrir'        => 'Reapertura',
    'crm_desvincular'    => 'Desvinculación (anonimización)',
    'cliente_anonimizar' => 'Cuenta anonimizada',
    'ajuste_admin'       => 'Ajuste manual de puntos',
    'usuario_crear'      => 'Usuario creado',
    'usuario_rol'        => 'Cambio de rol',
    'usuario_activar'    => 'Usuario activado',
    'usuario_desactivar' => 'Usuario desactivado',
    'usuario_password'   => 'Cambio de contraseña',
];

function audCargas(PDO $pdo): array {
    $st = $pdo->prepare('SELECT cg.*, a.nombre AS usuario FROM crm_cargas cg LEFT JOIN admin_usuarios a ON a.id = cg.admin_id
        WHERE cg.tienda_id = ? ORDER BY cg.fecha_corte DESC, cg.id DESC');
    $st->execute([TIENDA_ID]);
    return $st->fetchAll();
}

// Últimos 200 eventos de la bitácora y últimos 200 ajustes manuales de puntos
// hechos por usuarios de esta tienda, mezclados por fecha.
function audBitacora(PDO $pdo): array {
    $st = $pdo->prepare("SELECT * FROM (
        (SELECT e.created_at AS fecha, e.accion, e.entidad, e.entidad_id, e.detalle, a.nombre AS usuario, a.rol,
                NULL::integer AS puntos, '' AS nota, '' AS cliente
         FROM auditoria_eventos e LEFT JOIN admin_usuarios a ON a.id = e.admin_id
         WHERE e.tienda_id = ? ORDER BY e.id DESC LIMIT 200)
        UNION ALL
        (SELECT m.created_at, 'ajuste_admin', 'cliente', m.cliente_id, '', a.nombre, a.rol,
                m.puntos, COALESCE(m.nota, ''), TRIM(c.nombre || ' ' || COALESCE(c.apellidos, ''))
         FROM puntos_movimientos m JOIN admin_usuarios a ON a.id = m.admin_id JOIN clientes c ON c.id = m.cliente_id
         WHERE m.tipo = 'ajuste_admin' AND a.tienda_id = ? ORDER BY m.id DESC LIMIT 200)
    ) b ORDER BY fecha DESC");
    $st->execute([TIENDA_ID, TIENDA_ID]);
    $filas = [];
    foreach ($st as $r) {
        $d = json_decode((string) $r['detalle'], true) ?: [];
        $motivo = $r['accion'] === 'ajuste_admin' ? $r['nota'] : (string) ($d['nota'] ?? ($d['motivo'] ?? ''));
        unset($d['nota'], $d['motivo']);
        if ($r['accion'] === 'ajuste_admin') $d = ['cliente' => $r['cliente'], 'puntos' => (int) $r['puntos']];
        $filas[] = [
            'fecha' => $r['fecha'],
            'usuario' => $r['usuario'] === null ? 'Sistema' : $r['usuario'] . ' (' . $r['rol'] . ')',
            'accion' => AUD_ACCIONES[$r['accion']] ?? $r['accion'],
            'entidad' => $r['entidad'] . ($r['entidad_id'] !== null ? ' #' . $r['entidad_id'] : ''),
            'motivo' => $motivo,
            'detalle' => audTexto($d),
        ];
    }
    return $filas;
}

// "clave: valor; …" para el detalle de un evento o una diferencia.
function audTexto(array $d): string {
    $partes = [];
    foreach ($d as $k => $v) {
        if (is_array($v)) $v = implode(', ', array_map(fn($x) => is_scalar($x) ? (string) $x : json_encode($x), $v));
        elseif (is_bool($v)) $v = $v ? 'sí' : 'no';
        elseif ($v === null) $v = '—';
        $partes[] = str_replace('_', ' ', (string) $k) . ': ' . $v;
    }
    return implode('; ', $partes);
}

// Evita que Excel interprete como fórmula un texto que empieza por = + - @.
function audCelda($v) {
    if (is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !is_numeric($v)) return "'" . $v;
    return $v;
}

// ── Exportar CSV ─────────────────────────────────────────────
$export = (string) ($_GET['export'] ?? '');
if (in_array($export, ['cargas', 'conciliacion', 'bitacora'], true)) {
    header('Content-Type: text/csv; charset=utf-8');
    // Datos personales: que ni el navegador ni un proxy guarden copia
    header('Cache-Control: no-store');
    header('Pragma: no-cache');
    header('Content-Disposition: attachment; filename="auditoria_' . $export . '_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $fila = fn(array $r) => fputcsv($out, array_map('audCelda', $r));
    switch ($export) {
        case 'cargas':
            $fila(['Fecha', 'Usuario', 'Origen', 'Archivo', 'Huella sha256', 'Fecha de corte', 'Filas leídas', 'Filas válidas', 'Nuevos',
                'Aumentos', 'Sin cambios', 'Disminuciones', 'Errores', 'Importe total (S/)', 'Puntos por sol', 'Puntos generados']);
            foreach (audCargas($pdo) as $c) {
                $fila([date('Y-m-d H:i', strtotime($c['created_at'])), $c['usuario'] ?? 'Sistema', $c['origen'], $c['referencia'], $c['sha256'],
                    $c['fecha_corte'], $c['filas_leidas'], $c['filas_validas'], $c['nuevos'], $c['aumentos'], $c['sin_cambios'],
                    $c['disminuciones'], $c['errores'], number_format((float) $c['importe_total'], 2, '.', ''), $c['puntos_por_sol'], $c['puntos_generados']]);
            }
            break;
        case 'conciliacion':
            $fila(['Control', 'Resultado', 'Resumen', 'Diferencia']);
            foreach (crmConciliacion($pdo) as $c) {
                if (!$c['diferencias']) $fila([$c['control'], 'OK', $c['resumen'], '']);
                foreach ($c['diferencias'] as $d) $fila([$c['control'], 'CON DIFERENCIAS', $c['resumen'], audTexto($d)]);
            }
            break;
        case 'bitacora':
            $fila(['Fecha', 'Usuario', 'Acción', 'Entidad', 'Motivo', 'Detalle']);
            foreach (audBitacora($pdo) as $b) {
                $fila([date('Y-m-d H:i:s', strtotime($b['fecha'])), $b['usuario'], $b['accion'], $b['entidad'], $b['motivo'], $b['detalle']]);
            }
            break;
    }
    fclose($out);
    exit;
}

$adminPage  = 'auditoria';
$adminTitle = 'Auditoría';
require_once __DIR__ . '/includes/header.php';

$cargas       = audCargas($pdo);
$conciliacion = crmConciliacion($pdo);
$pasivo       = crmPasivo($pdo);
$bitacora     = audBitacora($pdo);
$st = $pdo->prepare("SELECT id, dni, nombre_crm, importe_acumulado, estado, alerta, updated_at FROM crm_clientes
    WHERE tienda_id = ? AND alerta <> '' ORDER BY updated_at DESC, id DESC LIMIT 100");
$st->execute([TIENDA_ID]);
$alertas = $st->fetchAll();
$st = $pdo->prepare("SELECT COUNT(*) FROM crm_clientes WHERE tienda_id = ? AND alerta <> ''");
$st->execute([TIENDA_ID]);
$totalAlertas = (int) $st->fetchColumn();
$todoOk = !in_array(false, array_column($conciliacion, 'ok'), true);
$soles = fn(?float $v) => $v === null ? '—' : formatMoney($v);
$exportar = fn(string $sec) => '<a href="' . BASE_URL . '/admin/auditoria.php?export=' . $sec . '" class="btn btn-secondary" style="font-size:.8rem;padding:5px 10px;margin-left:auto">'
    . '<i class="fas fa-file-csv"></i> Exportar CSV</a>';
?>

<?php adminSeccionTabs('fidelizacion'); ?>

<p style="color:var(--text-muted);font-size:.85rem;margin:-8px 0 18px">
    Control del saldo inicial de puntos del CRM: qué se cargó, si los puntos cuadran, cuánto se debe a los clientes y quién hizo cada
    validación, rechazo o ajuste. Esta pantalla solo lee: nada se corrige desde aquí.
</p>

<!-- Conciliación -->
<div class="card" style="margin-bottom:20px">
    <div class="card-title" style="display:flex;align-items:center;gap:8px">
        <i class="fas fa-scale-balanced"></i> Conciliación
        <span class="badge" style="background:<?= $todoOk ? '#dcfce7' : '#fee2e2' ?>;color:<?= $todoOk ? '#166534' : '#991b1b' ?>">
            <?= $todoOk ? 'Todo cuadra' : 'Hay diferencias' ?></span>
        <?= $exportar('conciliacion') ?>
    </div>
    <?php foreach ($conciliacion as $i => $c): ?>
    <div style="border:1px solid <?= $c['ok'] ? '#bbf7d0' : '#fecaca' ?>;background:<?= $c['ok'] ? '#f0fdf4' : '#fef2f2' ?>;border-radius:8px;padding:12px 14px;margin-bottom:10px">
        <div style="display:flex;gap:8px;align-items:center;font-weight:700;font-size:.9rem;color:<?= $c['ok'] ? '#166534' : '#991b1b' ?>">
            <i class="fas <?= $c['ok'] ? 'fa-circle-check' : 'fa-circle-xmark' ?>"></i> <?= $i + 1 ?>. <?= htmlspecialchars($c['control']) ?>
        </div>
        <div style="font-size:.82rem;color:var(--text-muted);margin-top:2px"><?= htmlspecialchars($c['resumen'] ?? '') ?></div>
        <?php if ($c['diferencias']): $cols = array_keys($c['diferencias'][0]); ?>
        <div class="table-wrapper" style="margin-top:10px">
            <table class="data-table" style="font-size:.8rem">
                <thead><tr><?php foreach ($cols as $k): ?><th><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $k))) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach (array_slice($c['diferencias'], 0, 100) as $d): ?>
                <tr><?php foreach ($cols as $k): $v = $d[$k] ?? null; ?>
                    <td><?= htmlspecialchars(is_array($v) ? implode(', ', $v) : ($v === null ? '—' : (string) $v)) ?></td>
                <?php endforeach; ?></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (count($c['diferencias']) > 100): ?><div class="form-hint">Se muestran 100 de <?= count($c['diferencias']) ?>; el CSV las trae todas.</div><?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</div>

<!-- Pasivo -->
<div class="card" style="margin-bottom:20px">
    <div class="card-title"><i class="fas fa-coins"></i> Pasivo del saldo CRM</div>
    <div class="dash-kpi-grid" style="margin-bottom:10px">
        <?php foreach ([
            ['Puntos retenidos (aún no liberados)', number_format($pasivo['puntos_retenidos']), $soles($pasivo['soles_retenidos']), 'fa-lock'],
            ['Puntos disponibles (acreditados, sin canjear)', number_format($pasivo['puntos_disponibles']), $soles($pasivo['soles_disponibles']), 'fa-star'],
        ] as [$lbl, $pts, $sol, $ico]): ?>
        <div class="card" style="padding:14px">
            <div style="font-size:.78rem;color:var(--text-muted)"><i class="fas <?= $ico ?>"></i> <?= $lbl ?></div>
            <div style="font-size:1.4rem;font-weight:800"><?= $pts ?></div>
            <div style="font-size:.85rem;color:var(--text-muted)">≈ <?= $sol ?></div>
        </div>
        <?php endforeach; ?>
    </div>
    <p class="form-hint" style="margin:0">
        <?php if ($pasivo['soles_por_punto'] === null): ?>
        No hay una recompensa activa de tipo monto: no se puede estimar el equivalente en soles.
        <?php else: ?>
        Equivalencia: S/ <?= rtrim(rtrim(number_format($pasivo['soles_por_punto'], 4), '0'), '.') ?> por punto (la recompensa activa de tipo monto que más vale por punto).
        <?php endif; ?>
        Disponibles por cuenta = lo menor entre su saldo actual y lo recibido del CRM (se supone que lo canjeado salió primero de otros puntos).
    </p>
</div>

<!-- Alertas de importe menor -->
<div class="card" style="margin-bottom:20px">
    <div class="card-title" style="display:flex;align-items:center;gap:8px">
        <i class="fas fa-triangle-exclamation" style="color:var(--danger)"></i> Importes menores por revisar (<?= number_format($totalAlertas) ?>)
        <?php if ($totalAlertas): ?><a href="<?= BASE_URL ?>/admin/clientes-crm.php?alerta=1" style="margin-left:auto;font-size:.82rem">Ver en Clientes CRM <i class="fas fa-arrow-right"></i></a><?php endif; ?>
    </div>
    <?php if (!$alertas): ?>
    <p style="font-size:.85rem;color:var(--text-muted);margin:0">Ninguna carga trajo un importe menor al vigente.</p>
    <?php else: ?>
    <div class="table-wrapper">
        <table class="data-table" style="font-size:.82rem">
            <thead><tr><th>DNI</th><th>Nombre CRM</th><th style="text-align:right">Importe vigente</th><th>Estado</th><th>Alerta</th></tr></thead>
            <tbody>
            <?php foreach ($alertas as $a): [$lblE, $bgE, $fgE] = CRM_ESTADOS[$a['estado']] ?? [$a['estado'], '#f1f5f9', '#475569']; ?>
            <tr>
                <td style="font-family:monospace"><a href="<?= BASE_URL ?>/admin/clientes-crm.php?alerta=1&amp;q=<?= urlencode($a['dni']) ?>"><?= htmlspecialchars($a['dni']) ?></a></td>
                <td><?= htmlspecialchars($a['nombre_crm']) ?></td>
                <td style="text-align:right"><?= formatMoney((float) $a['importe_acumulado']) ?></td>
                <td><span class="badge" style="background:<?= $bgE ?>;color:<?= $fgE ?>"><?= htmlspecialchars($lblE) ?></span></td>
                <td style="color:var(--danger);max-width:420px"><?= htmlspecialchars($a['alerta']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($totalAlertas > count($alertas)): ?><div class="form-hint">Se muestran las <?= count($alertas) ?> más recientes.</div><?php endif; ?>
    <?php endif; ?>
</div>

<!-- Cargas -->
<div class="card" style="margin-bottom:20px">
    <div class="card-title" style="display:flex;align-items:center;gap:8px">
        <i class="fas fa-file-import"></i> Cargas del CRM (<?= count($cargas) ?>) <?= $exportar('cargas') ?>
    </div>
    <?php if (!$cargas): ?>
    <p style="font-size:.85rem;color:var(--text-muted);margin:0">Aún no hay cargas. Se hacen desde <a href="<?= BASE_URL ?>/admin/clientes-crm.php">Clientes CRM</a>.</p>
    <?php else: ?>
    <div class="table-wrapper">
        <table class="data-table" style="font-size:.82rem">
            <thead><tr><th>Fecha</th><th>Usuario</th><th>Archivo</th><th>Huella</th><th>Corte</th>
                <th style="text-align:right">Leídas / válidas</th><th style="text-align:right">Nuevos · aum. · sin camb. · dism.</th>
                <th style="text-align:right">Errores</th><th style="text-align:right">Importe total</th><th style="text-align:right">Puntos</th></tr></thead>
            <tbody>
            <?php foreach ($cargas as $c): ?>
            <tr>
                <td><?= date('d/m/Y H:i', strtotime($c['created_at'])) ?></td>
                <td><?= htmlspecialchars($c['usuario'] ?? 'Sistema') ?></td>
                <td><?= htmlspecialchars($c['referencia']) ?> <span style="color:var(--text-muted)">(<?= htmlspecialchars($c['origen']) ?>)</span></td>
                <td style="font-family:monospace" title="<?= htmlspecialchars($c['sha256']) ?>"><?= htmlspecialchars(substr($c['sha256'], 0, 12)) ?>…</td>
                <td><?= date('d/m/Y', strtotime($c['fecha_corte'])) ?></td>
                <td style="text-align:right"><?= number_format($c['filas_leidas']) ?> / <?= number_format($c['filas_validas']) ?></td>
                <td style="text-align:right"><?= number_format($c['nuevos']) ?> · <?= number_format($c['aumentos']) ?> · <?= number_format($c['sin_cambios']) ?> · <?= number_format($c['disminuciones']) ?></td>
                <td style="text-align:right"><?= number_format($c['errores']) ?></td>
                <td style="text-align:right"><?= formatMoney((float) $c['importe_total']) ?></td>
                <td style="text-align:right;font-weight:700"><?= number_format($c['puntos_generados']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<!-- Bitácora -->
<div class="card">
    <div class="card-title" style="display:flex;align-items:center;gap:8px">
        <i class="fas fa-clipboard-list"></i> Bitácora <span style="font-weight:400;color:var(--text-muted);font-size:.82rem">· últimos 200 eventos y 200 ajustes manuales de puntos</span>
        <?= $exportar('bitacora') ?>
    </div>
    <?php if (!$bitacora): ?>
    <p style="font-size:.85rem;color:var(--text-muted);margin:0">Sin eventos registrados.</p>
    <?php else: ?>
    <div class="table-wrapper">
        <table class="data-table" style="font-size:.8rem">
            <thead><tr><th>Fecha</th><th>Usuario</th><th>Acción</th><th>Sobre</th><th>Motivo</th><th>Detalle</th></tr></thead>
            <tbody>
            <?php foreach ($bitacora as $b): ?>
            <tr>
                <td style="white-space:nowrap"><?= date('d/m/Y H:i', strtotime($b['fecha'])) ?></td>
                <td><?= htmlspecialchars($b['usuario']) ?></td>
                <td style="font-weight:600"><?= htmlspecialchars($b['accion']) ?></td>
                <td style="white-space:nowrap"><?= htmlspecialchars($b['entidad']) ?></td>
                <td style="max-width:240px"><?= htmlspecialchars($b['motivo']) ?></td>
                <td style="max-width:380px;color:var(--text-muted)"><?= htmlspecialchars($b['detalle']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
