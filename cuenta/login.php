<?php
// Todo lo que pueda terminar en header('Location: ...') debe resolverse
// ANTES de includes/header.php: ese archivo ya imprime HTML, así que un
// redirect después fallaría en silencio (headers already sent).
//
// Ingreso SOLO con correo: se envía un código de 6 dígitos y, si es correcto, se entra.
// No se pide contraseña (la contraseña solo se usa al crear la cuenta, porque el ERP la exige).
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth_cliente.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/correo.php';

if (clienteLogueado()) {
    header('Location: ' . redirectInterno($_GET['redirect'] ?? null));
    exit;
}

$pdo = getDB();

// Post/Redirect/Get: el resultado de un POST se guarda en sesión y se muestra en un GET.
// Así recargar la página no reenvía el formulario.
$flash = $_SESSION['login_flash'] ?? null;
unset($_SESSION['login_flash']);

$paso  = 'correo';   // correo → codigo
$email = '';
$error = '';
$info  = '';
if ($flash) {
    $paso  = (string) $flash['paso'];
    $email = (string) $flash['email'];
    $error = (string) $flash['error'];
    $info  = (string) $flash['info'];
}

// Cliente activo con ese correo (sin distinguir mayúsculas).
function loginClientePorCorreo(PDO $pdo, string $email): ?array {
    $st = $pdo->prepare('SELECT * FROM clientes WHERE LOWER(email) = ? AND activo = TRUE LIMIT 1');
    $st->execute([$email]);
    $fila = $st->fetch();
    return $fila ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = (string) ($_POST['accion'] ?? '');
    $email  = strtolower(trim((string) ($_POST['email'] ?? '')));
    $paso   = 'correo';
    $error  = '';
    $info   = '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Ingresa un correo electrónico válido.';

    } elseif ($accion === 'enviar_codigo') {
        $cliente = loginClientePorCorreo($pdo, $email);
        if ($cliente) {
            $envio = verificacionCorreoEnviar($pdo, $email, (string) $cliente['nombre']);
            if ($envio['ok']) {
                $paso = 'codigo';
                $info = 'Te enviamos un código de 6 dígitos. Revisa también la carpeta de spam.';
            } else {
                $error = $envio['error'];
            }
        } else {
            // No revelamos si el correo tiene cuenta: mismo mensaje en ambos casos.
            $paso = 'codigo';
            $info = 'Si el correo está registrado, te enviamos un código de 6 dígitos.';
        }

    } elseif ($accion === 'confirmar_codigo') {
        $r = verificacionCorreoConfirmar($pdo, $email, trim((string) ($_POST['codigo'] ?? '')));
        $paso = 'codigo';
        if ($r['ok']) {
            $cliente = loginClientePorCorreo($pdo, $email);
            if ($cliente) {
                session_regenerate_id(true);
                loginCliente($cliente);
                header('Location: ' . redirectInterno($_GET['redirect'] ?? null));
                exit;
            }
            $error = 'No encontramos una cuenta con ese correo.';
        } else {
            $error = $r['error'];
        }
    }

    $_SESSION['login_flash'] = ['paso' => $paso, 'email' => $email, 'error' => $error, 'info' => $info];
    header('Location: ' . $_SERVER['REQUEST_URI']);
    exit;
}

$pageTitle   = 'Iniciar Sesión';
$currentPage = 'login';
require_once __DIR__ . '/../includes/header.php';
$enlaceRegistro = BASE_URL . '/cuenta/registro' . (isset($_GET['redirect']) ? '?redirect=' . urlencode($_GET['redirect']) : '');
?>

<div class="page-wrapper">
    <div class="container">
        <div class="auth-wrapper">
            <div class="auth-card">
                <div class="auth-title"><i class="fas fa-user-circle" style="color:var(--primary)"></i> Iniciar Sesión</div>
                <div class="auth-sub">Ingresa con tu correo: te enviaremos un código</div>

                <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>
                <?php if ($info): ?>
                <div class="alert" style="background:var(--primary-bg);color:var(--text);font-size:.85rem;border-left:4px solid var(--primary)"><?= htmlspecialchars($info) ?></div>
                <?php endif; ?>

                <form method="POST" autocomplete="off">
                    <?php if ($paso === 'codigo'): ?>
                    <div class="form-group">
                        <label class="form-label">Correo electrónico</label>
                        <div style="padding:10px 0;font-weight:600;word-break:break-all"><?= htmlspecialchars($email) ?></div>
                    </div>
                    <input type="hidden" name="email" value="<?= htmlspecialchars($email) ?>">
                    <div class="form-group" style="margin-top:8px">
                        <label class="form-label">Código de verificación <span style="color:var(--danger)">*</span></label>
                        <input type="text" name="codigo" class="form-control" maxlength="6" inputmode="numeric" placeholder="6 dígitos" required autofocus style="letter-spacing:.3em;font-size:1.2rem;text-align:center">
                    </div>
                    <button type="submit" name="accion" value="confirmar_codigo" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-sign-in-alt"></i> Ingresar
                    </button>
                    <div style="text-align:center;margin-top:12px;font-size:.88rem">
                        ¿No llegó? <button type="submit" name="accion" value="enviar_codigo" formnovalidate style="background:none;border:none;color:var(--primary);cursor:pointer;padding:0;font:inherit;text-decoration:underline">Reenviar código</button>
                        · <a href="<?= BASE_URL ?>/cuenta/login<?= isset($_GET['redirect']) ? '?redirect=' . urlencode($_GET['redirect']) : '' ?>" style="color:var(--primary)">Cambiar correo</a>
                    </div>

                    <?php else: ?>
                    <div class="form-group">
                        <label class="form-label">Correo electrónico</label>
                        <input type="email" name="email" class="form-control" placeholder="tu@correo.com" value="<?= htmlspecialchars($email) ?>" required autofocus>
                    </div>
                    <button type="submit" name="accion" value="enviar_codigo" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-envelope"></i> Enviar código
                    </button>
                    <?php endif; ?>
                </form>

                <div style="text-align:center;margin-top:20px;font-size:.9rem;color:var(--text-muted)">
                    ¿No tienes cuenta?
                    <a href="<?= htmlspecialchars($enlaceRegistro) ?>">Regístrate aquí</a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
