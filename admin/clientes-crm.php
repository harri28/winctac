<?php
// ============================================================
// CLIENTES CRM — carga del padrón del CRM (archivo hoy, API mañana),
// listado del padrón y rechazar / reabrir con motivo. Solo rol admin: son
// datos personales (spec §8). La validación se hace en validar-cliente.php.
//
// Mismo flujo que Importar productos: archivo + fecha de corte → vista
// previa (crmAplicarCarga simulada, con rollback) → Aplicar con el token de
// sesión. Las filas viajan entre ambos pasos en un JSON del temp del sistema,
// nunca en uploads/; el archivo subido no se guarda, solo su huella sha256.
// ============================================================
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/includes/roles.php';
if (empty($_SESSION['admin_id'])) {
    header('Location: ' . BASE_URL . '/admin/login.php');
    exit;
}
requireRol(['admin']);

$adminPage  = 'clientes_crm';
$adminTitle = 'Clientes CRM';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/../includes/crm.php';

$pdo      = getDB();
$adminId  = (int) $_SESSION['admin_id'];
$success  = '';
$error    = '';
$prep     = null;   // filas preparadas (válidas, errores, advertencias)
$preview  = null;   // paso 1: carga simulada
$aplicado = null;   // paso 2: carga real
$archivo  = '';
$corte    = '';

function crmCargaRutaTemporal(string $token): string {
    return sys_get_temp_dir() . '/crm_carga_' . preg_replace('/[^a-f0-9]/', '', $token) . '.json';
}
// Borra la vista previa pendiente (archivo temporal + sesión).
function crmCargaDescartar(): void {
    if (!empty($_SESSION['crm_carga']['token'])) @unlink(crmCargaRutaTemporal($_SESSION['crm_carga']['token']));
    unset($_SESSION['crm_carga']);
}
// Vistas previas abandonadas (de cualquier sesión): el JSON lleva el padrón
// completo (datos personales), así que no sobrevive más de 2 horas.
function crmCargaBarrerTemporales(): void {
    foreach (glob(sys_get_temp_dir() . '/crm_carga_*.json') ?: [] as $f) {
        if (@filemtime($f) < time() - 2 * 3600) @unlink($f);
    }
}
crmCargaBarrerTemporales();

$accion = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['accion'] ?? '') : '';

if ($accion === 'previsualizar') {
    crmCargaDescartar();
    $corte = trim($_POST['fecha_corte'] ?? '');
    try {
        if (empty($_FILES['archivo']['tmp_name']) || $_FILES['archivo']['error'] !== UPLOAD_ERR_OK) {
            $codigoError = $_FILES['archivo']['error'] ?? UPLOAD_ERR_NO_FILE;
            throw new RuntimeException(in_array($codigoError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'El archivo es demasiado grande (máximo 10 MB).' : 'Selecciona el archivo de clientes del CRM.');
        }
        if (filesize($_FILES['archivo']['tmp_name']) > 10 * 1024 * 1024) throw new RuntimeException('El archivo es demasiado grande (máximo 10 MB).');
        $dt = DateTime::createFromFormat('!Y-m-d', $corte);
        if ($corte === '' || !$dt || $dt->format('Y-m-d') !== $corte) throw new RuntimeException('Indica la fecha de corte del archivo (hasta qué día cubre el importe).');
        if ($corte > date('Y-m-d')) throw new RuntimeException('La fecha de corte no puede ser posterior a hoy.');

        $archivo = mb_substr(basename($_FILES['archivo']['name']), 0, 200);
        $sha256  = hash_file('sha256', $_FILES['archivo']['tmp_name']);
        $mapeo   = crmMapearArchivo(erpLeerArchivo($_FILES['archivo']['tmp_name'], $archivo));
        if ($mapeo['error']) throw new RuntimeException($mapeo['error']);
        if (!$mapeo['filas']) throw new RuntimeException('El archivo no tiene filas de clientes debajo de los encabezados.');

        $prep = crmPrepararCarga($mapeo['filas']);
        $prep['filas_leidas'] = count($mapeo['filas']);
        $meta = [
            'origen' => 'archivo', 'referencia' => $archivo, 'sha256' => $sha256, 'fecha_corte' => $corte,
            'admin_id' => $adminId, 'errores' => $prep['errores'], 'advertencias' => $prep['advertencias'],
            'filas_leidas' => $prep['filas_leidas'],
        ];
        $simulada = crmAplicarCarga($pdo, $prep['validas'], $meta, true);

        $token = bin2hex(random_bytes(16));
        $ruta  = crmCargaRutaTemporal($token);
        $json  = json_encode(['validas' => $prep['validas'], 'meta' => $meta], JSON_UNESCAPED_UNICODE);
        // umask 0077: el archivo nace sin permisos para grupo/otros (antes del chmod)
        $umaskPrevio = umask(0077);
        try {
            $guardado = $json !== false && file_put_contents($ruta, $json) !== false;
        } finally {
            umask($umaskPrevio);
        }
        if (!$guardado) {
            @unlink($ruta);
            throw new RuntimeException('No se pudo guardar la vista previa en el servidor. Inténtalo de nuevo.');
        }
        @chmod($ruta, 0600);
        $_SESSION['crm_carga'] = ['token' => $token, 'archivo' => $archivo, 'tienda_id' => TIENDA_ID];
        $preview = $simulada;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

if ($accion === 'aplicar') {
    $carga = $_SESSION['crm_carga'] ?? null;
    $ruta  = $carga ? crmCargaRutaTemporal($carga['token']) : '';
    if (!$carga || $carga['tienda_id'] !== TIENDA_ID || !is_file($ruta) || !hash_equals($carga['token'], (string) ($_POST['token'] ?? ''))) {
        $error = 'La vista previa expiró. Vuelve a subir el archivo.';
    } else {
        try {
            $datos = json_decode(file_get_contents($ruta), true) ?: [];
            $meta = $datos['meta'] ?? [];
            $meta['admin_id'] = $adminId;
            $aplicado = crmAplicarCarga($pdo, $datos['validas'] ?? [], $meta, false);
            $archivo = $carga['archivo'];
            $success = 'Carga #' . $aplicado['carga_id'] . ' aplicada: ' . number_format($aplicado['nuevos']) . ' DNI nuevos, '
                . number_format($aplicado['aumentos']) . ' con aumento y ' . number_format($aplicado['puntos_generados']) . ' puntos generados (retenidos hasta validar la identidad).';
        } catch (Throwable $e) {
            $error = 'No se pudo aplicar la carga (no se guardó nada): ' . $e->getMessage();
        }
        crmCargaDescartar();
    }
}

if ($accion === 'cancelar') crmCargaDescartar();

// Rechazar / reabrir desde el padrón (solo admin; la validación se hace en
// Validar en caja, con el DNI físico a la vista).
if (in_array($accion, ['rechazar', 'reabrir'], true)) {
    try {
        $crmId = (int) ($_POST['crm_id'] ?? 0);
        $nota  = (string) ($_POST['nota'] ?? '');
        if ($accion === 'rechazar') {
            crmRechazar($pdo, $crmId, $adminId, adminRol(), $nota);
            $success = 'Cliente del CRM rechazado. Sus puntos siguen retenidos; puedes reabrirlo con un motivo.';
        } else {
            crmReabrir($pdo, $crmId, $adminId, $nota);
            $success = 'Cliente del CRM reabierto: quedó en revisión.';
        }
    } catch (PDOException $e) {
        error_log('clientes-crm ' . $accion . ': ' . $e->getMessage());
        $error = 'No se pudo guardar el cambio (error de base de datos). Inténtalo de nuevo.';
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}

// ── Padrón ──
$porPagina = 20;
$q        = trim((string) ($_GET['q'] ?? ''));
$fEstado  = (string) ($_GET['estado'] ?? '');
$fAlerta  = !empty($_GET['alerta']);
$pagina   = max(1, (int) ($_GET['p'] ?? 1));

$where  = ['cc.tienda_id = ?'];
$params = [TIENDA_ID];
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where[] = '(cc.dni ILIKE ? OR cc.nombre_crm ILIKE ?)';
    array_push($params, '%' . addcslashes(normalizarDocumento($q), '%_\\') . '%', $like);
}
if (isset(CRM_ESTADOS[$fEstado])) { $where[] = 'cc.estado = ?'; $params[] = $fEstado; }
if ($fAlerta) $where[] = "cc.alerta <> ''";
$sqlWhere = implode(' AND ', $where);

$st = $pdo->prepare("SELECT COUNT(*) FROM crm_clientes cc WHERE $sqlWhere");
$st->execute($params);
$totalFilas = (int) $st->fetchColumn();
$paginas = max(1, (int) ceil($totalFilas / $porPagina));
$pagina = min($pagina, $paginas);

$st = $pdo->prepare("SELECT cc.id, cc.dni, cc.nombre_crm, cc.importe_acumulado, cc.estado, cc.alerta, cc.coincidencia_nombre,
        cl.nombre AS web_nombre, cl.apellidos AS web_apellidos, cl.activo AS web_activo,
        COALESCE(s.retenidos, 0) AS retenidos, COALESCE(s.acreditados, 0) AS acreditados
    FROM crm_clientes cc
    LEFT JOIN clientes cl ON cl.id = cc.cliente_id
    LEFT JOIN LATERAL (
        SELECT SUM(puntos) FILTER (WHERE estado = 'retenido') AS retenidos,
               SUM(puntos) FILTER (WHERE estado = 'acreditado') AS acreditados
        FROM crm_saldos WHERE crm_cliente_id = cc.id
    ) s ON TRUE
    WHERE $sqlWhere
    ORDER BY (cc.alerta <> '') DESC, cc.nombre_crm, cc.id
    LIMIT $porPagina OFFSET " . (($pagina - 1) * $porPagina));
$st->execute($params);
$padron = $st->fetchAll();

$st = $pdo->prepare("SELECT cc.estado, COUNT(*) AS n FROM crm_clientes cc WHERE cc.tienda_id = ? GROUP BY cc.estado");
$st->execute([TIENDA_ID]);
$porEstado = array_fill_keys(array_keys(CRM_ESTADOS), 0);
foreach ($st as $r) $porEstado[$r['estado']] = (int) $r['n'];

$st = $pdo->prepare("SELECT COALESCE(SUM(s.puntos) FILTER (WHERE s.estado = 'retenido'), 0) AS retenidos,
        COALESCE(SUM(s.puntos) FILTER (WHERE s.estado = 'acreditado'), 0) AS acreditados
    FROM crm_saldos s JOIN crm_clientes cc ON cc.id = s.crm_cliente_id WHERE cc.tienda_id = ?");
$st->execute([TIENDA_ID]);
$totPuntos = $st->fetch();

$st = $pdo->prepare('SELECT id, fecha_corte, referencia, created_at FROM crm_cargas WHERE tienda_id = ? ORDER BY fecha_corte DESC LIMIT 1');
$st->execute([TIENDA_ID]);
$ultimaCarga = $st->fetch();

$cfgP   = getShopConfig();
$porSol = rtrim(rtrim(number_format((float) ($cfgP['puntos_por_sol'] ?? 1), 2), '0'), '.');
$urlPagina = fn(int $p) => BASE_URL . '/admin/clientes-crm.php?' . http_build_query(array_filter(
    ['q' => $q, 'estado' => isset(CRM_ESTADOS[$fEstado]) ? $fEstado : '', 'alerta' => $fAlerta ? '1' : '', 'p' => $p > 1 ? $p : ''],
    fn($v) => $v !== ''));
$resultado = $aplicado ?? $preview;
?>

<?php adminSeccionTabs('fidelizacion'); ?>

<p style="color:var(--text-muted);font-size:.85rem;margin:-8px 0 18px">
    Padrón de clientes del CRM de la tienda física. Cada carga es una <strong>instantánea</strong> del importe acumulado por DNI a una
    fecha de corte: solo se generan puntos por la diferencia frente a la carga anterior, y quedan <strong>retenidos</strong> hasta que
    se valide la identidad del cliente con su DNI. Regla actual: <strong><?= $porSol ?> punto(s) por cada S/ 1</strong>.
</p>

<?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
<?php if (empty($cfgP['puntos_activo'])): ?>
<div class="alert alert-error">El programa de puntos está desactivado. Actívalo en <a href="<?= BASE_URL ?>/admin/puntos.php">Programa de puntos</a> para cargar el CRM.</div>
<?php endif; ?>

<?php if ($prep): ?>
<div class="card" style="margin-bottom:20px">
    <div class="card-title">
        <i class="fas fa-eye"></i> <?= $preview ? 'Vista previa — todavía no se guardó nada' : 'Revisión del archivo' ?>
        <span style="font-weight:400;color:var(--text-muted)">· <?= htmlspecialchars($archivo) ?> · corte <?= htmlspecialchars(date('d/m/Y', strtotime($corte))) ?></span>
    </div>
    <div class="dash-kpi-grid" style="margin-bottom:16px">
        <?php foreach ([
            ['Filas leídas', number_format($prep['filas_leidas']), 'fa-list'],
            ['Filas válidas', number_format(count($prep['validas'])), 'fa-check'],
            ['Advertencias', number_format(count($prep['advertencias'])), 'fa-circle-info'],
            ['Con error (se omiten)', number_format(count($prep['errores'])), 'fa-triangle-exclamation'],
        ] as [$lbl, $val, $ico]): ?>
        <div class="card" style="padding:14px">
            <div style="font-size:.78rem;color:var(--text-muted)"><i class="fas <?= $ico ?>"></i> <?= $lbl ?></div>
            <div style="font-size:1.4rem;font-weight:800"><?= $val ?></div>
        </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($resultado): ?>
    <?php if (!$prep): ?>
<div class="card" style="margin-bottom:20px">
    <div class="card-title"><i class="fas fa-circle-check"></i> Resultado de la carga #<?= (int) $aplicado['carga_id'] ?>
        <span style="font-weight:400;color:var(--text-muted)">· <?= htmlspecialchars($archivo) ?></span></div>
    <?php endif; ?>
    <div class="dash-kpi-grid" style="margin-bottom:16px">
        <?php foreach ([
            ['DNI nuevos', number_format($resultado['nuevos']), 'fa-user-plus'],
            ['Con aumento', number_format($resultado['aumentos']), 'fa-arrow-trend-up'],
            ['Sin cambios', number_format($resultado['sin_cambios']), 'fa-equals'],
            ['Con disminución (revisar)', number_format($resultado['disminuciones']), 'fa-arrow-trend-down'],
            ['Vinculados a cuentas existentes', number_format($resultado['vinculados']), 'fa-link'],
            ['Acreditados al momento (ya validados)', number_format($resultado['acreditados_directo']), 'fa-star'],
            ['Importe total', formatMoney((float) $resultado['importe_total']), 'fa-coins'],
            ['Puntos generados', number_format($resultado['puntos_generados']), 'fa-star-half-stroke'],
            ['Ratio', $porSol . ' pto(s) por S/ 1', 'fa-scale-balanced'],
        ] as [$lbl, $val, $ico]): ?>
        <div class="card" style="padding:14px">
            <div style="font-size:.78rem;color:var(--text-muted)"><i class="fas <?= $ico ?>"></i> <?= $lbl ?></div>
            <div style="font-size:1.4rem;font-weight:800"><?= $val ?></div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php if (!$prep): ?></div><?php endif; ?>
<?php endif; ?>

<?php if ($prep): ?>
    <?php foreach ([['Errores', $prep['errores'], 'var(--danger)', 'se omiten, el resto se carga'], ['Advertencias', $prep['advertencias'], 'var(--text)', 'se cargan igual']] as [$tit, $lista, $color, $nota]):
        if (!$lista) continue; ?>
    <details style="margin-top:10px;font-size:.85rem"<?= $tit === 'Errores' ? ' open' : '' ?>>
        <summary><?= $tit ?> (<?= count($lista) ?>) — <?= $nota ?></summary>
        <ul style="margin:6px 0 0 18px;color:<?= $color ?>">
            <?php foreach (array_slice($lista, 0, 100) as $m): ?><li><?= htmlspecialchars($m) ?></li><?php endforeach; ?>
        </ul>
        <?php if (count($lista) > 100): ?><div class="form-hint">Se muestran las primeras 100.</div><?php endif; ?>
    </details>
    <?php endforeach; ?>

    <?php if ($preview): ?>
    <form method="POST" style="display:flex;gap:10px;margin-top:16px;flex-wrap:wrap" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').innerHTML='<i class=\'fas fa-spinner fa-spin\'></i> Aplicando…'">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
        <input type="hidden" name="accion" value="aplicar">
        <input type="hidden" name="token" value="<?= htmlspecialchars($_SESSION['crm_carga']['token'] ?? '') ?>">
        <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Aplicar carga (<?= number_format(count($prep['validas'])) ?> DNI)</button>
    </form>
    <form method="POST" style="margin-top:8px">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
        <input type="hidden" name="accion" value="cancelar">
        <button type="submit" class="btn btn-secondary"><i class="fas fa-times"></i> Cancelar</button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!$preview): ?>
<div class="card" style="max-width:720px;margin-bottom:20px">
    <div class="card-title"><i class="fas fa-file-excel" style="color:#16a34a"></i> Cargar clientes del CRM</div>
    <p style="font-size:.85rem;color:var(--text-muted);margin-bottom:10px">
        Excel (.xlsx) o CSV con las columnas <code>Codigo · DNI · Nombre · Importe</code> (importe acumulado de compras a la fecha de corte).
        El archivo no se guarda: solo su huella, para no cargarlo dos veces.
        <?php if ($ultimaCarga): ?>
        La fecha de corte debe ser posterior a la de la última carga (<strong><?= date('d/m/Y', strtotime($ultimaCarga['fecha_corte'])) ?></strong>).
        <?php endif; ?>
    </p>
    <form method="POST" enctype="multipart/form-data" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').innerHTML='<i class=\'fas fa-spinner fa-spin\'></i> Leyendo archivo…'">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
        <input type="hidden" name="accion" value="previsualizar">
        <div style="display:grid;grid-template-columns:2fr 1fr;gap:12px">
            <div class="form-group">
                <label class="form-label">Archivo (.xlsx o .csv, máx. 10 MB)</label>
                <input type="file" name="archivo" class="form-control" accept=".xlsx,.csv,.txt" required>
            </div>
            <div class="form-group">
                <label class="form-label">Fecha de corte</label>
                <input type="date" name="fecha_corte" class="form-control" value="<?= htmlspecialchars($corte) ?>" max="<?= date('Y-m-d') ?>" required>
            </div>
        </div>
        <button type="submit" class="btn btn-primary"><i class="fas fa-eye"></i> Ver vista previa</button>
    </form>
</div>
<?php endif; ?>

<div class="dash-kpi-grid" style="margin-bottom:20px">
    <?php foreach (CRM_ESTADOS as $k => [$lbl]): ?>
    <div class="card" style="padding:14px">
        <div style="font-size:.78rem;color:var(--text-muted)"><?= $lbl ?></div>
        <div style="font-size:1.4rem;font-weight:800"><?= number_format($porEstado[$k]) ?></div>
    </div>
    <?php endforeach; ?>
    <div class="card" style="padding:14px">
        <div style="font-size:.78rem;color:var(--text-muted)"><i class="fas fa-lock"></i> Puntos retenidos</div>
        <div style="font-size:1.4rem;font-weight:800"><?= number_format($totPuntos['retenidos']) ?></div>
    </div>
    <div class="card" style="padding:14px">
        <div style="font-size:.78rem;color:var(--text-muted)"><i class="fas fa-star"></i> Puntos acreditados</div>
        <div style="font-size:1.4rem;font-weight:800"><?= number_format($totPuntos['acreditados']) ?></div>
    </div>
</div>

<div class="card">
    <div class="card-title"><i class="fas fa-address-book"></i> Padrón (<?= number_format($totalFilas) ?>)</div>
    <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:14px">
        <input type="text" name="q" class="form-control" style="max-width:260px" placeholder="Buscar por DNI o nombre" value="<?= htmlspecialchars($q) ?>">
        <select name="estado" class="form-control" style="max-width:200px">
            <option value="">Todos los estados</option>
            <?php foreach (CRM_ESTADOS as $k => [$lbl]): ?>
            <option value="<?= $k ?>"<?= $fEstado === $k ? ' selected' : '' ?>><?= $lbl ?></option>
            <?php endforeach; ?>
        </select>
        <label style="font-size:.85rem;display:flex;gap:6px;align-items:center">
            <input type="checkbox" name="alerta" value="1"<?= $fAlerta ? ' checked' : '' ?>> Solo con alerta
        </label>
        <button type="submit" class="btn btn-secondary"><i class="fas fa-search"></i> Filtrar</button>
        <?php if ($q !== '' || $fEstado !== '' || $fAlerta): ?><a href="<?= BASE_URL ?>/admin/clientes-crm.php" style="font-size:.85rem">Limpiar</a><?php endif; ?>
    </form>

    <?php if (!$padron): ?>
    <div class="empty-state" style="padding:30px"><i class="fas fa-address-book"></i><h3><?= $totalFilas || $q !== '' || $fEstado !== '' || $fAlerta ? 'Sin resultados' : 'Aún no hay clientes del CRM cargados' ?></h3></div>
    <?php else: ?>
    <div class="table-wrapper">
        <table class="data-table">
            <thead><tr><th>DNI</th><th>Nombre CRM</th><th>Cuenta web</th><th style="text-align:right">Importe acumulado</th>
                <th style="text-align:right">Pts retenidos</th><th style="text-align:right">Pts acreditados</th><th>Estado</th><th>Alerta</th><th>Acciones</th></tr></thead>
            <tbody>
            <?php foreach ($padron as $c): [$lblE, $bgE, $fgE] = CRM_ESTADOS[$c['estado']] ?? [$c['estado'], '#f1f5f9', '#475569']; ?>
            <tr>
                <td style="font-family:monospace"><?= htmlspecialchars($c['dni']) ?></td>
                <td><?= htmlspecialchars($c['nombre_crm']) ?></td>
                <td style="font-size:.85rem">
                    <?php if ($c['web_nombre'] !== null): ?>
                        <?= htmlspecialchars(trim($c['web_nombre'] . ' ' . $c['web_apellidos'])) ?>
                        <?php if ($c['coincidencia_nombre'] !== null): ?><span style="color:var(--text-muted)">(<?= (int) $c['coincidencia_nombre'] ?>%)</span><?php endif; ?>
                        <?php if (!$c['web_activo']): ?><span class="badge" style="background:#f1f5f9;color:#94a3b8">inactiva</span><?php endif; ?>
                    <?php else: ?><span style="color:var(--text-muted)">—</span><?php endif; ?>
                </td>
                <td style="text-align:right"><?= formatMoney((float) $c['importe_acumulado']) ?></td>
                <td style="text-align:right"><?= number_format($c['retenidos']) ?></td>
                <td style="text-align:right"><?= number_format($c['acreditados']) ?></td>
                <td><span class="badge" style="background:<?= $bgE ?>;color:<?= $fgE ?>"><?= htmlspecialchars($lblE) ?></span></td>
                <td style="font-size:.8rem;max-width:280px;color:var(--danger)"><?= $c['alerta'] !== '' ? htmlspecialchars($c['alerta']) : '' ?></td>
                <td style="font-size:.8rem;min-width:150px">
                    <?php $accionFila = in_array($c['estado'], ['por_validar', 'en_revision'], true) ? 'rechazar' : ($c['estado'] === 'rechazado' ? 'reabrir' : '');
                    if ($accionFila): ?>
                    <details>
                        <summary style="cursor:pointer;color:<?= $accionFila === 'rechazar' ? 'var(--danger)' : 'var(--primary)' ?>">
                            <i class="fas <?= $accionFila === 'rechazar' ? 'fa-ban' : 'fa-rotate-left' ?>"></i> <?= $accionFila === 'rechazar' ? 'Rechazar' : 'Reabrir' ?>
                        </summary>
                        <form method="POST" style="display:flex;flex-direction:column;gap:6px;margin-top:6px">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                            <input type="hidden" name="accion" value="<?= $accionFila ?>">
                            <input type="hidden" name="crm_id" value="<?= (int) $c['id'] ?>">
                            <textarea name="nota" class="form-control" rows="2" maxlength="500" required
                                placeholder="<?= $accionFila === 'rechazar' ? 'Motivo del rechazo' : 'Motivo para reabrir' ?>"></textarea>
                            <button type="submit" class="btn <?= $accionFila === 'rechazar' ? 'btn-danger' : 'btn-secondary' ?>" style="padding:4px 10px;font-size:.8rem">
                                <?= $accionFila === 'rechazar' ? 'Confirmar rechazo' : 'Reabrir (pasa a revisión)' ?>
                            </button>
                        </form>
                    </details>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($paginas > 1): ?>
    <div style="display:flex;gap:10px;justify-content:center;align-items:center;margin-top:14px;font-size:.85rem">
        <?php if ($pagina > 1): ?><a class="btn btn-secondary" href="<?= htmlspecialchars($urlPagina($pagina - 1)) ?>"><i class="fas fa-chevron-left"></i> Anterior</a><?php endif; ?>
        <span>Página <?= $pagina ?> de <?= $paginas ?></span>
        <?php if ($pagina < $paginas): ?><a class="btn btn-secondary" href="<?= htmlspecialchars($urlPagina($pagina + 1)) ?>">Siguiente <i class="fas fa-chevron-right"></i></a><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
