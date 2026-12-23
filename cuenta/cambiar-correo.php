<?php
// Cambio de correo de la TIENDA. Dos pasos: 1) nuevo correo; 2) código enviado al NUEVO
// correo. Solo al confirmar se cambia el correo.
// No se llama al ERP.
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth_cliente.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/correo.php';

requireClienteAuth();

$pdo        = getDB();
$clienteId  = clienteId();
$clave      = loginClave('cambiar-correo:' . $clienteId);

// Estado entre pasos (Post/Redirect/Get: los mensajes se muestran una sola vez).
$estado = $_SESSION['cambio_correo'] ?? ['paso' => 'datos', 'nuevo' => '', 'error' => '', 'info' => ''];

// Correo actual y nombre
$stCli = $pdo->prepare('SELECT nombre, email, password_hash FROM clientes WHERE id = ? AND activo = TRUE');
$stCli->execute([$clienteId]);
$cli = $stCli->fetch();

// ¿Ese correo ya lo usa otra cuenta?
function correoEnUsoPorOtro(PDO $pdo, string $correo, int $clienteId): bool {
    $st = $pdo->prepare('SELECT 1 FROM clientes WHERE LOWER(email) = ? AND id <> ?');
    $st->execute([$correo, $clienteId]);
    return (bool) $st->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = (string) ($_POST['accion'] ?? '');
    $paso   = (string) ($estado['paso'] ?? 'datos');
    $nuevo  = (string) ($estado['nuevo'] ?? '');
    $error  = '';
    $info   = '';

    if (!csrfTokenValido($_POST['csrf_token'] ?? null)) {
        $error = 'La solicitud no es válida. Recarga la página e intenta de nuevo.';

    } elseif ($accion === 'reiniciar') {
        $paso  = 'datos';
        $nuevo = '';

    } elseif ($accion === 'enviar') {
        $nuevo = strtolower(trim((string) ($_POST['nuevo'] ?? '')));
        if (!filter_var($nuevo, FILTER_VALIDATE_EMAIL)) {
            $error = 'Ingresa un correo electrónico válido.';
        } elseif (!$cli) {
            $error = 'Tu cuenta no está disponible en este momento.';
        } elseif (strtolower((string) $cli['email']) === $nuevo) {
            $error = 'Ese ya es tu correo actual.';
        } elseif (correoEnUsoPorOtro($pdo, $nuevo, $clienteId)) {
            $error = 'Ese correo ya está registrado en otra cuenta.';
        } else {
            $envio = verificacionCorreoEnviar($pdo, $nuevo, (string) $cli['nombre']);
            if ($envio['ok']) {
                limpiarIntentos($pdo, $clave);
                $paso = 'codigo';
                $info = 'Te enviamos un código de 6 dígitos a tu nuevo correo. Revisa también la carpeta de spam.';
            } else {
                $error = $envio['error'];
            }
        }

    } elseif ($accion === 'reenviar' && $paso === 'codigo') {
        $envio = verificacionCorreoEnviar($pdo, $nuevo, (string) ($cli['nombre'] ?? ''));
        if ($envio['ok']) {
            $info = 'Te enviamos un código nuevo a tu correo.';
        } else {
            $error = $envio['error'];
        }

    } elseif ($accion === 'confirmar' && $paso === 'codigo') {
        $r = verificacionCorreoConfirmar($pdo, $nuevo, trim((string) ($_POST['codigo'] ?? '')));
        if (!$r['ok']) {
            $error = $r['error'];
        } elseif (correoEnUsoPorOtro($pdo, $nuevo, $clienteId)) {
            $error = 'Ese correo ya está registrado en otra cuenta.';
            $paso  = 'datos';
            $nuevo = '';
        } else {
            $pdo->prepare('UPDATE clientes SET email = ? WHERE id = ?')->execute([$nuevo, $clienteId]);
            unset($_SESSION['cambio_correo']);
            setFlashToast('Tu correo se cambió correctamente.', 'info');
            header('Location: ' . BASE_URL . '/cuenta/configuracion');
            exit;
        }
    }

    $_SESSION['cambio_correo'] = ['paso' => $paso, 'nuevo' => $nuevo, 'error' => $error, 'info' => $info];
    header('Location: ' . $_SERVER['REQUEST_URI']);
    exit;
}

// GET: se muestran los mensajes y se limpian para que una recarga no los repita.
$paso  = (string) ($estado['paso'] ?? 'datos');
$nuevo = (string) ($estado['nuevo'] ?? '');
$error = (string) ($estado['error'] ?? '');
$info  = (string) ($estado['info'] ?? '');
if (isset($_SESSION['cambio_correo'])) {
    $_SESSION['cambio_correo']['error'] = '';
    $_SESSION['cambio_correo']['info']  = '';
}

$pageTitle   = 'Cambiar correo';
$currentPage = 'cuenta';
$cuentaActiva = 'configuracion';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-wrapper">
    <div class="container">
        <div class="cuenta-layout">
            <?php require __DIR__ . '/../includes/cuenta_sidebar.php'; ?>
            <div class="cuenta-main">
        <div class="auth-wrapper" style="max-width:520px">
            <div class="auth-card">
                <div class="auth-title"><i class="fas fa-envelope" style="color:var(--primary)"></i> Cambiar correo</div>
                <div class="auth-sub">
                    <?= $paso === 'codigo' ? 'Ingresa el código que enviamos a tu nuevo correo' : 'Escribe el nuevo correo y te enviaremos un código para confirmarlo' ?>
                </div>

                <?php if ($info): ?>
                <div class="alert" style="background:var(--primary-bg);color:var(--text);font-size:.85rem;border-left:4px solid var(--primary)"><?= htmlspecialchars($info) ?></div>
                <?php endif; ?>
                <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <?php if ($paso === 'codigo'): ?>
                <form method="POST" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <div class="form-group">
                        <label class="form-label">Nuevo correo</label>
                        <div style="padding:10px 0;font-weight:600;word-break:break-all"><?= htmlspecialchars($nuevo) ?></div>
                    </div>
                    <div class="form-group" style="margin-top:8px">
                        <label class="form-label">Código de verificación <span style="color:var(--danger)">*</span></label>
                        <input type="text" name="codigo" class="form-control" maxlength="6" inputmode="numeric" placeholder="6 dígitos" required autofocus style="letter-spacing:.3em;font-size:1.2rem;text-align:center">
                    </div>
                    <button type="submit" name="accion" value="confirmar" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-check"></i> Confirmar cambio
                    </button>
                    <div style="text-align:center;margin-top:12px;font-size:.88rem">
                        ¿No llegó? <button type="submit" name="accion" value="reenviar" formnovalidate style="background:none;border:none;color:var(--primary);cursor:pointer;padding:0;font:inherit;text-decoration:underline">Reenviar código</button>
                        · <button type="submit" name="accion" value="reiniciar" formnovalidate style="background:none;border:none;color:var(--primary);cursor:pointer;padding:0;font:inherit;text-decoration:underline">Usar otro correo</button>
                    </div>
                </form>
                <?php else: ?>
                <form method="POST" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <div class="form-group">
                        <label class="form-label">Correo actual</label>
                        <div style="padding:10px 0;font-weight:600;word-break:break-all"><?= htmlspecialchars((string) ($cli['email'] ?? '')) ?></div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Nuevo correo <span style="color:var(--danger)">*</span></label>
                        <input type="email" name="nuevo" class="form-control" placeholder="tu@correo.com" required>
                    </div>
                    <button type="submit" name="accion" value="enviar" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-paper-plane"></i> Enviar código al nuevo correo
                    </button>
                </form>
                <?php endif; ?>

                <div style="text-align:center;margin-top:20px;font-size:.9rem">
                    <a href="<?= BASE_URL ?>/cuenta/configuracion" style="color:var(--primary)">Volver a configuración</a>
                </div>
            </div>
        </div>
    </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
