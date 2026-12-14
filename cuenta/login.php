<?php
// Todo lo que pueda terminar en header('Location: ...') debe resolverse
// ANTES de includes/header.php: ese archivo ya imprime HTML, así que un
// redirect después fallaría en silencio (headers already sent).
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth_cliente.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/rate_limit.php';

if (clienteLogueado()) {
    header('Location: ' . redirectInterno($_GET['redirect'] ?? null));
    exit;
}

require_once __DIR__ . '/../includes/fidelizacion_api.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $entrada = trim($_POST['email'] ?? '');   // correo o DNI
    $pass    = $_POST['password'] ?? '';
    $pdo     = getDB();
    $clave   = loginClave($entrada);
    $esDni   = (bool) preg_match('/^\d{8}$/', $entrada);

    $bloqueado = $entrada ? loginBloqueado($pdo, $clave) : null;
    if ($bloqueado) {
        $error = 'Demasiados intentos fallidos. Intenta de nuevo en ' . ceil($bloqueado / 60) . ' minuto(s).';
    } elseif ($entrada && $pass && $esDni) {
        // Ingreso con DNI: el ERP confirma que el DNI está registrado y valida la contraseña.
        $v = fidValidarDni($pdo, $entrada);
        if (!$v['ok']) {
            $error = 'No pudimos validar tu DNI en este momento. Intenta más tarde.';
        } else {
            // Sin registro en el ERP, o con una contraseña que no puede existir (más de 12 caracteres,
            // el máximo de la API), no se consulta el ERP: cuenta como credencial incorrecta.
            $l = ($v['registrado'] && $v['codigo'] !== '' && strlen($pass) <= 12)
                ? fidLoginErp($pdo, $v['codigo'], $pass)
                : ['estado' => 'credenciales'];
            if (($l['estado'] ?? '') === 'error') {
                // Falla de red, servidor o límite: no se cuenta como intento fallido.
                $error = 'No pudimos validar tu acceso en este momento. Intenta más tarde.';
            } elseif (($l['estado'] ?? '') === 'ok') {
                // Cuenta web vinculada al mismo código del ERP o al mismo DNI.
                $stmt = $pdo->prepare("SELECT * FROM clientes WHERE activo = TRUE AND (codigo_erp = ? OR UPPER(regexp_replace(dni, '[\s.\-]', '', 'g')) = ?) LIMIT 1");
                $stmt->execute([$v['codigo'], $entrada]);
                $c = $stmt->fetch();
                if ($c) {
                    limpiarIntentos($pdo, $clave);
                    session_regenerate_id(true);
                    loginCliente($c);
                    header('Location: ' . redirectInterno($_GET['redirect'] ?? null));
                    exit;
                }
                $error = 'Tu DNI está registrado, pero no encontramos una cuenta web asociada. Contáctanos para ayudarte.';
            } else {
                registrarIntentoFallido($pdo, $clave);
                $error = 'DNI o contraseña incorrectos.';
            }
        }
    } elseif ($entrada && $pass) {
        // Ingreso con correo: validado contra nuestra base.
        $stmt = $pdo->prepare('SELECT * FROM clientes WHERE email = ? AND activo = TRUE');
        $stmt->execute([$entrada]);
        $c = $stmt->fetch();
        if ($c && password_verify($pass, $c['password_hash'])) {
            limpiarIntentos($pdo, $clave);
            session_regenerate_id(true);
            loginCliente($c);
            header('Location: ' . redirectInterno($_GET['redirect'] ?? null));
            exit;
        } else {
            registrarIntentoFallido($pdo, $clave);
            $error = 'Correo o contraseña incorrectos.';
        }
    } else {
        $error = 'Por favor ingresa tu correo o DNI y tu contraseña.';
    }
}

$pageTitle  = 'Iniciar Sesión';
$currentPage = 'login';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-wrapper">
    <div class="container">
        <div class="auth-wrapper">
            <div class="auth-card">
                <div class="auth-title"><i class="fas fa-user-circle" style="color:var(--primary)"></i> Iniciar Sesión</div>
                <div class="auth-sub">Ingresa a tu cuenta para continuar</div>

                <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <form method="POST">
                    <div class="form-group">
                        <label class="form-label">Correo o DNI</label>
                        <input type="text" name="email" class="form-control" placeholder="correo o DNI de 8 dígitos"
                               value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required autofocus autocomplete="username">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Contraseña</label>
                        <div style="position:relative">
                            <input type="password" name="password" id="cli-pass" class="form-control" placeholder="••••••••" required autocomplete="current-password" style="padding-right:42px">
                            <button type="button" onclick="togglePass('cli-pass', this)" tabindex="-1"
                                    style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--text-muted);font-size:.9rem;padding:4px">
                                <i class="fas fa-eye"></i>
                            </button>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-sign-in-alt"></i> Ingresar
                    </button>
                </form>

                <div style="text-align:center;margin-top:20px;font-size:.9rem;color:var(--text-muted)">
                    ¿No tienes cuenta?
                    <a href="<?= BASE_URL ?>/cuenta/registro<?= isset($_GET['redirect']) ? '?redirect='.urlencode($_GET['redirect']) : '' ?>">
                        Regístrate aquí
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
<script>
function togglePass(id, btn) {
    const inp = document.getElementById(id);
    const show = inp.type === 'password';
    inp.type = show ? 'text' : 'password';
    btn.querySelector('i').className = show ? 'fas fa-eye-slash' : 'fas fa-eye';
}
</script>
