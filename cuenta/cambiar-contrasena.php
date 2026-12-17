<?php
// Cambio de contraseña: exige la contraseña actual (la verifica el ERP).
// El código de cliente sale de la sesión, nunca del formulario.
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth_cliente.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/fidelizacion_api.php';

requireClienteAuth();

$ok = '';
$error = '';
$pdo = getDB();
$cliente = $pdo->prepare('SELECT codigo_erp FROM clientes WHERE id = ?');
$cliente->execute([clienteId()]);
$codigoErp = trim((string) ($cliente->fetchColumn() ?: ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $actual    = (string) ($_POST['actual'] ?? '');
    $nueva     = (string) ($_POST['nueva'] ?? '');
    $confirma  = (string) ($_POST['confirma'] ?? '');
    $clave     = loginClave('cambiar-pass:' . clienteId());

    if (!csrfTokenValido($_POST['csrf_token'] ?? null)) {
        $error = 'La solicitud no es válida. Recarga la página e intenta de nuevo.';
    } elseif ($codigoErp === '') {
        $error = 'Tu cuenta aún no está vinculada al programa de puntos.';
    } elseif ($bloqueado = loginBloqueado($pdo, $clave)) {
        $error = 'Demasiados intentos. Intenta de nuevo en ' . ceil($bloqueado / 60) . ' minuto(s).';
    } elseif ($actual === '' || $nueva === '' || $confirma === '') {
        $error = 'Completa los tres campos.';
    } elseif (!preg_match('/^(?=.*[A-Za-z])(?=.*\d)\S{8,12}$/', $nueva)) {
        $error = 'La nueva contraseña debe tener entre 8 y 12 caracteres, con al menos una letra y un número, y sin espacios.';
    } elseif ($nueva !== $confirma) {
        $error = 'La confirmación no coincide con la nueva contraseña.';
    } elseif ($nueva === $actual) {
        $error = 'La nueva contraseña debe ser distinta de la actual.';
    } else {
        registrarIntentoFallido($pdo, $clave);
        $r = fidCambiarContrasena($pdo, $codigoErp, $actual, $nueva);
        if ($r['ok']) {
            // El ERP acepta: se actualiza también la contraseña de nuestra base.
            $pdo->prepare('UPDATE clientes SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($nueva, PASSWORD_DEFAULT), clienteId()]);
            limpiarIntentos($pdo, $clave);
            $ok = $r['mensaje'];
        } else {
            $error = $r['mensaje'];
        }
    }
}

$pageTitle   = 'Cambiar contraseña';
$currentPage = 'puntos';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-wrapper">
    <div class="container">
        <div class="cuenta-layout">
            <?php $cuentaActiva = 'configuracion'; require __DIR__ . '/../includes/cuenta_sidebar.php'; ?>
            <div class="cuenta-main">
        <div class="auth-wrapper" style="max-width:520px">
            <div class="auth-card">
                <div class="auth-title"><i class="fas fa-key" style="color:var(--primary)"></i> Cambiar contraseña</div>
                <div class="auth-sub">Confirma tu contraseña actual para cambiarla</div>

                <?php if ($ok): ?>
                <div class="alert alert-success"><?= htmlspecialchars($ok) ?></div>
                <?php endif; ?>
                <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <div class="form-group">
                        <label class="form-label">Contraseña actual</label>
                        <input type="password" name="actual" class="form-control" autocomplete="current-password" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Nueva contraseña</label>
                        <input type="password" name="nueva" class="form-control" minlength="8" maxlength="12" autocomplete="new-password" placeholder="8 a 12 caracteres" required>
                        <div class="form-hint">Entre 8 y 12 caracteres, con al menos una letra y un número, sin espacios.</div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Confirmar nueva contraseña</label>
                        <input type="password" name="confirma" class="form-control" minlength="8" maxlength="12" autocomplete="new-password" required>
                    </div>
                    <button type="submit" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-save"></i> Cambiar contraseña
                    </button>
                </form>

                <div style="text-align:center;margin-top:20px;font-size:.9rem">
                    <a href="<?= BASE_URL ?>/cuenta/puntos">Volver a mis puntos</a>
                </div>
            </div>
        </div>
    </div>
    </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
