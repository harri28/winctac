<?php
// ============================================================
// VALIDAR EN CAJA — el cajero (o un admin) busca al cliente del CRM por su
// DNI exacto, compara el DNI físico con el nombre del CRM y el de la cuenta
// web, y lo valida (libera los puntos retenidos) o lo rechaza con motivo
// (spec clientes-crm-puntos §6.2).
//
// Sin listado: el cajero solo ve el registro que busca (spec §8), y nunca el
// importe ni los puntos (solo el rol admin). La búsqueda va por POST para que
// el DNI no quede en la URL, el historial ni los logs del servidor.
// ============================================================
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/includes/roles.php';
if (empty($_SESSION['admin_id'])) {
    header('Location: ' . BASE_URL . '/admin/login.php');
    exit;
}
requireRol(['admin', 'cajero']);

$adminPage  = 'validar_cliente';
$adminTitle = 'Validar en caja';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/../includes/crm.php';

$pdo     = getDB();
$adminId = (int) $_SESSION['admin_id'];
$rol     = adminRol();
$esAdmin = $rol === 'admin';
$success = '';
$error   = '';
$dni     = '';
$fila    = null;

// Ejecuta $accion(crmId) con la fila del DNI bloqueada, solo si sigue vinculada a
// la misma cuenta que vio el cajero en pantalla (si cambió, hay que volver a mirar).
function validarClienteAccion(PDO $pdo, string $dni, int $cuentaVista, callable $accion) {
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id, cliente_id FROM crm_clientes WHERE tienda_id = ? AND dni = ? FOR UPDATE');
        $st->execute([TIENDA_ID, $dni]);
        $c = $st->fetch();
        if (!$c) throw new RuntimeException('No hay ningún cliente del CRM con ese DNI.');
        if ((int) $c['cliente_id'] !== $cuentaVista) {
            throw new RuntimeException('Los datos de este cliente cambiaron mientras los revisabas: búscalo de nuevo y vuelve a verificar.');
        }
        $r = $accion((int) $c['id']);
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

$accion = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['accion'] ?? '') : '';
if ($accion !== '') {
    $dni = normalizarDocumento((string) ($_POST['dni'] ?? ''));
    $cuentaVista = (int) ($_POST['cuenta'] ?? 0);
    $nota = (string) ($_POST['nota'] ?? '');
    try {
        if (!documentoValido($dni)) {
            throw new RuntimeException('Escribe un DNI válido: 8 dígitos (o de 9 a 12 caracteres si es carné de extranjería).');
        }
        if ($accion === 'validar') {
            if (($_POST['verificado'] ?? '') !== '1') {
                throw new RuntimeException('Marca la casilla "Verifiqué el DNI físico y corresponde a esta persona" antes de validar.');
            }
            $puntos = validarClienteAccion($pdo, $dni, $cuentaVista, fn(int $id) => crmValidar($pdo, $id, $adminId, $rol, $nota));
            $success = $esAdmin
                ? 'Cliente validado: se liberaron ' . number_format($puntos) . ' puntos a su cuenta web.'
                : 'Cliente validado. Sus compras de la tienda ya quedaron activas en su cuenta web.';
        } elseif ($accion === 'rechazar') {
            validarClienteAccion($pdo, $dni, $cuentaVista, fn(int $id) => crmRechazar($pdo, $id, $adminId, $rol, $nota));
            $success = 'Validación rechazada. Quedó registrado el motivo.';
        } elseif ($accion === 'reabrir') {   // crmReabrir exige rol admin
            validarClienteAccion($pdo, $dni, $cuentaVista, fn(int $id) => crmReabrir($pdo, $id, $adminId, $nota));
            $success = 'Cliente reabierto: quedó en revisión.';
        }
    } catch (PDOException $e) {
        error_log('validar-cliente ' . $accion . ': ' . $e->getMessage());
        $error = 'No se pudo completar la operación (error de base de datos). Inténtalo de nuevo.';
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }

    // Muestra el registro buscado (o su estado tras la acción)
    if (documentoValido($dni)) {
        $st = $pdo->prepare("SELECT cc.id, cc.dni, cc.nombre_crm, cc.importe_acumulado, cc.estado, cc.coincidencia_nombre, cc.alerta,
                cc.cliente_id, cc.validado_at, cc.nota_validacion, au.nombre AS validado_por_nombre,
                cl.nombre AS web_nombre, cl.apellidos AS web_apellidos, cl.email AS web_email, cl.activo AS web_activo
            FROM crm_clientes cc
            LEFT JOIN clientes cl ON cl.id = cc.cliente_id
            LEFT JOIN admin_usuarios au ON au.id = cc.validado_por
            WHERE cc.tienda_id = ? AND cc.dni = ?");
        $st->execute([TIENDA_ID, $dni]);
        $fila = $st->fetch() ?: null;
        if (!$fila && $accion === 'buscar') $error = 'No hay ningún cliente del CRM con el DNI ' . $dni . '.';
        if ($fila && $esAdmin) {
            $st = $pdo->prepare("SELECT COALESCE(SUM(puntos) FILTER (WHERE estado = 'retenido'), 0) AS retenidos,
                    COALESCE(SUM(puntos) FILTER (WHERE estado = 'acreditado'), 0) AS acreditados
                FROM crm_saldos WHERE crm_cliente_id = ?");
            $st->execute([$fila['id']]);
            $fila += $st->fetch();
        }
    }
}
?>

<?php adminSeccionTabs('fidelizacion'); ?>

<p style="color:var(--text-muted);font-size:.85rem;margin:-8px 0 18px">
    Busca al cliente por su DNI, pídele el <strong>DNI físico</strong> y compáralo con el nombre del CRM y el de su cuenta web.
    Al validarlo se activan en su cuenta las compras que hizo en la tienda.
    <?php if ($esAdmin): ?>Para ver el padrón completo ve a <a href="<?= BASE_URL ?>/admin/clientes-crm.php">Clientes CRM</a>.<?php endif; ?>
</p>

<?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<div class="card" style="max-width:720px;margin-bottom:20px">
    <div class="card-title"><i class="fas fa-magnifying-glass"></i> Buscar por DNI</div>
    <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
        <input type="hidden" name="accion" value="buscar">
        <div class="form-group" style="margin:0;flex:1;min-width:200px">
            <label class="form-label" for="dni">DNI o carné de extranjería</label>
            <input type="text" id="dni" name="dni" class="form-control" maxlength="20" autocomplete="off" required autofocus
                value="<?= htmlspecialchars($dni) ?>" placeholder="Ej. 41234567">
        </div>
        <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Buscar</button>
    </form>
</div>

<?php if ($fila):
    [$lblE, $bgE, $fgE] = CRM_ESTADOS[$fila['estado']] ?? [$fila['estado'], '#f1f5f9', '#475569'];
    $cuenta = (int) $fila['cliente_id'];
    $campoOcultos = '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken()) . '">'
        . '<input type="hidden" name="dni" value="' . htmlspecialchars($fila['dni']) . '">'
        . '<input type="hidden" name="cuenta" value="' . $cuenta . '">';
    $puedeRevisar = $fila['estado'] === 'por_validar' || ($esAdmin && $fila['estado'] === 'en_revision');
?>
<div class="card" style="max-width:720px">
    <div class="card-title" style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
        <span><i class="fas fa-id-card"></i> DNI <span style="font-family:monospace"><?= htmlspecialchars($fila['dni']) ?></span></span>
        <span class="badge" style="background:<?= $bgE ?>;color:<?= $fgE ?>"><?= htmlspecialchars($lblE) ?></span>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px;margin-bottom:16px">
        <div>
            <div style="font-size:.78rem;color:var(--text-muted)">Nombre en el CRM (tienda física)</div>
            <div style="font-size:1.05rem;font-weight:700"><?= htmlspecialchars($fila['nombre_crm'] !== '' ? $fila['nombre_crm'] : '—') ?></div>
        </div>
        <div>
            <div style="font-size:.78rem;color:var(--text-muted)">Cuenta web</div>
            <?php if ($fila['cliente_id'] !== null): ?>
            <div style="font-size:1.05rem;font-weight:700"><?= htmlspecialchars(trim($fila['web_nombre'] . ' ' . $fila['web_apellidos'])) ?></div>
            <div style="font-size:.85rem;color:var(--text-muted)"><?= htmlspecialchars((string) $fila['web_email']) ?>
                <?php if (!$fila['web_activo']): ?><span class="badge" style="background:#f1f5f9;color:#94a3b8">inactiva</span><?php endif; ?></div>
            <?php else: ?>
            <div style="color:var(--text-muted)">Sin cuenta</div>
            <?php endif; ?>
        </div>
        <?php if ($fila['coincidencia_nombre'] !== null): ?>
        <div>
            <div style="font-size:.78rem;color:var(--text-muted)">Coincidencia de nombres</div>
            <div style="font-size:1.05rem;font-weight:700"><?= (int) $fila['coincidencia_nombre'] ?>%</div>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($esAdmin): ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:14px;padding:12px;background:var(--bg, #f8fafc);border-radius:8px;margin-bottom:16px">
        <div><div style="font-size:.78rem;color:var(--text-muted)">Importe acumulado</div><div style="font-weight:700"><?= formatMoney((float) $fila['importe_acumulado']) ?></div></div>
        <div><div style="font-size:.78rem;color:var(--text-muted)"><i class="fas fa-lock"></i> Puntos retenidos</div><div style="font-weight:700"><?= number_format($fila['retenidos']) ?></div></div>
        <div><div style="font-size:.78rem;color:var(--text-muted)"><i class="fas fa-star"></i> Puntos acreditados</div><div style="font-weight:700"><?= number_format($fila['acreditados']) ?></div></div>
    </div>
    <?php if ($fila['alerta'] !== ''): ?>
    <div class="alert alert-warning" style="font-size:.85rem"><i class="fas fa-triangle-exclamation"></i> <?= htmlspecialchars($fila['alerta']) ?></div>
    <?php endif; ?>
    <?php if ($fila['nota_validacion'] !== ''): ?>
    <details style="font-size:.85rem;margin-bottom:16px">
        <summary>Historial de validación</summary>
        <div style="white-space:pre-wrap;margin-top:6px;color:var(--text-muted)"><?= htmlspecialchars($fila['nota_validacion']) ?></div>
    </details>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($fila['estado'] === 'sin_cuenta'): ?>
    <div class="alert alert-info">Esta persona aún <strong>no tiene cuenta en la tienda web</strong>. Pídele que se registre en la web con este DNI;
        después podrás validarla aquí.</div>

    <?php elseif ($fila['estado'] === 'validado'): ?>
    <div class="alert alert-success"><i class="fas fa-circle-check"></i> <?= 'Ya validado'
        . ($fila['validado_at'] ? ' el ' . date('d/m/Y H:i', strtotime($fila['validado_at'])) : '')
        . ($esAdmin && $fila['validado_por_nombre'] !== null ? ' por ' . htmlspecialchars($fila['validado_por_nombre']) : '') ?>.</div>

    <?php elseif ($fila['estado'] === 'en_revision' && !$esAdmin): ?>
    <div class="alert alert-warning">El nombre de la cuenta web no coincide con el del CRM. <strong>Un administrador debe revisarlo</strong>; no se puede validar en caja.</div>

    <?php elseif ($fila['estado'] === 'rechazado'): ?>
        <?php if ($esAdmin): ?>
    <div class="alert alert-error">Validación rechazada. Puedes reabrirlo para revisarlo de nuevo (queda en revisión).</div>
    <form method="POST" style="display:flex;flex-direction:column;gap:8px">
        <?= $campoOcultos ?>
        <input type="hidden" name="accion" value="reabrir">
        <label class="form-label" for="nota-reabrir">Motivo para reabrir</label>
        <textarea id="nota-reabrir" name="nota" class="form-control" rows="2" maxlength="500" required></textarea>
        <div><button type="submit" class="btn btn-secondary"><i class="fas fa-rotate-left"></i> Reabrir</button></div>
    </form>
        <?php else: ?>
    <div class="alert alert-error">Validación rechazada. Solo un administrador puede reabrirla.</div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($puedeRevisar && $fila['cliente_id'] !== null): ?>
    <form method="POST" style="border-top:1px solid var(--border);padding-top:16px;display:flex;flex-direction:column;gap:10px">
        <?= $campoOcultos ?>
        <input type="hidden" name="accion" value="validar">
        <label style="display:flex;gap:8px;align-items:flex-start;font-weight:600">
            <input type="checkbox" name="verificado" value="1" required style="margin-top:3px">
            Verifiqué el DNI físico y corresponde a esta persona
        </label>
        <textarea name="nota" class="form-control" rows="2" maxlength="500" placeholder="Nota (opcional)"></textarea>
        <div><button type="submit" class="btn btn-success"><i class="fas fa-check"></i> Validar y liberar</button></div>
    </form>

    <details style="margin-top:16px">
        <summary style="cursor:pointer;color:var(--danger);font-weight:600"><i class="fas fa-ban"></i> Rechazar</summary>
        <form method="POST" style="display:flex;flex-direction:column;gap:8px;margin-top:8px">
            <?= $campoOcultos ?>
            <input type="hidden" name="accion" value="rechazar">
            <label class="form-label" for="nota-rechazo">Motivo del rechazo</label>
            <textarea id="nota-rechazo" name="nota" class="form-control" rows="2" maxlength="500" required
                placeholder="Ej. el DNI físico es de otra persona, no trajo su DNI…"></textarea>
            <div><button type="submit" class="btn btn-danger"><i class="fas fa-ban"></i> Rechazar validación</button></div>
        </form>
    </details>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
