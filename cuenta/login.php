<?php
// Todo lo que pueda terminar en header('Location: ...') debe resolverse
// ANTES de includes/header.php: ese archivo ya imprime HTML, así que un
// redirect después fallaría en silencio (headers already sent).
//
// Ingreso con correo y contraseña de la TIENDA. Si la olvidó, se recupera por código
// enviado al correo. La contraseña de la tienda nunca se envía al ERP.
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth_cliente.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/correo.php';

if (clienteLogueado()) {
    header('Location: ' . redirectInterno($_GET['redirect'] ?? null));
    exit;
}

$pdo = getDB();

// Post/Redirect/Get: el resultado de un POST se guarda en sesión y se muestra en un GET.
$flash = $_SESSION['login_flash'] ?? null;
unset($_SESSION['login_flash']);

$paso  = 'ingresar';   // ingresar → recuperar_correo → recuperar_codigo → recuperar_clave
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

function loginDestino(): string {
    return redirectInterno($_GET['redirect'] ?? null);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = (string) ($_POST['accion'] ?? '');
    $email  = strtolower(trim((string) ($_POST['email'] ?? '')));
    $paso   = 'ingresar';
    $error  = '';
    $info   = '';
    $clave  = loginClave($email);

    if ($accion === 'ir_recuperar') {
        $paso = 'recuperar_correo';

    } elseif ($accion === 'ingresar') {
        $pass = (string) ($_POST['password'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $pass === '') {
            $error = 'Ingresa tu correo y tu contraseña.';
        } elseif ($bloqueado = loginBloqueado($pdo, $clave)) {
            $error = 'Demasiados intentos fallidos. Intenta de nuevo en ' . ceil($bloqueado / 60) . ' minuto(s).';
        } else {
            $cliente = loginClientePorCorreo($pdo, $email);
            if ($cliente && password_verify($pass, (string) $cliente['password_hash'])) {
                limpiarIntentos($pdo, $clave);
                session_regenerate_id(true);
                loginCliente($cliente);
                header('Location: ' . loginDestino());
                exit;
            }
            registrarIntentoFallido($pdo, $clave);
            $error = 'Correo o contraseña incorrectos.';
        }

    } elseif ($accion === 'enviar_codigo') {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $paso  = 'recuperar_correo';
            $error = 'Ingresa un correo electrónico válido.';
        } else {
            $paso   = 'recuperar_codigo';
            $cliente = loginClientePorCorreo($pdo, $email);
            if ($cliente) {
                $envio = verificacionCorreoEnviar($pdo, $email, (string) $cliente['nombre']);
                if (!$envio['ok']) {
                    $paso  = 'recuperar_correo';
                    $error = $envio['error'];
                } else {
                    $info = 'Te enviamos un código de 6 dígitos. Revisa también la carpeta de spam.';
                }
            } else {
                // No revelamos si el correo tiene cuenta: mismo mensaje en ambos casos.
                $info = 'Si el correo está registrado, te enviamos un código de 6 dígitos.';
            }
        }

    } elseif ($accion === 'confirmar_codigo') {
        $paso = 'recuperar_codigo';
        $r = verificacionCorreoConfirmar($pdo, $email, trim((string) ($_POST['codigo'] ?? '')));
        if ($r['ok'] && loginClientePorCorreo($pdo, $email)) {
            $_SESSION['recuperar_verificado'] = ['email' => $email, 'hasta' => time() + 900];
            $paso = 'recuperar_clave';
        } elseif ($r['ok']) {
            $error = 'No encontramos una cuenta con ese correo.';
        } else {
            $error = $r['error'];
        }

    } elseif ($accion === 'guardar_clave') {
        $ver      = $_SESSION['recuperar_verificado'] ?? null;
        $nueva    = (string) ($_POST['nueva'] ?? '');
        $confirma = (string) ($_POST['confirma'] ?? '');
        $paso     = 'recuperar_clave';
        if (!$ver || $ver['email'] !== $email || $ver['hasta'] < time()) {
            $paso  = 'recuperar_correo';
            $error = 'La verificación venció. Pide un código nuevo.';
        } elseif (!preg_match('/^(?=.*[A-Za-z])(?=.*\d)\S{8,12}$/', $nueva)) {
            $error = 'La contraseña debe tener entre 8 y 12 caracteres, con al menos una letra y un número, y sin espacios.';
        } elseif ($nueva !== $confirma) {
            $error = 'Las contraseñas no coinciden.';
        } else {
            $cliente = loginClientePorCorreo($pdo, $email);
            if (!$cliente) {
                $paso  = 'recuperar_correo';
                $error = 'No encontramos una cuenta con ese correo.';
            } else {
                $pdo->prepare('UPDATE clientes SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($nueva, PASSWORD_DEFAULT), $cliente['id']]);
                unset($_SESSION['recuperar_verificado']);
                limpiarIntentos($pdo, $clave);
                session_regenerate_id(true);
                loginCliente($cliente);
                setFlashToast('Tu contraseña se cambió. Ya puedes usarla para ingresar.', 'info');
                header('Location: ' . loginDestino());
                exit;
            }
        }
    }

    $_SESSION['login_flash'] = ['paso' => $paso, 'email' => $email, 'error' => $error, 'info' => $info];
    header('Location: ' . $_SERVER['REQUEST_URI']);
    exit;
}

$pageTitle   = 'Iniciar Sesión';
$currentPage = 'login';
require_once __DIR__ . '/../includes/header.php';
$sufijoRedirect = isset($_GET['redirect']) ? '?redirect=' . urlencode($_GET['redirect']) : '';
$enlaceRegistro = BASE_URL . '/cuenta/registro' . $sufijoRedirect;
$enlaceLogin    = BASE_URL . '/cuenta/login' . $sufijoRedirect;
?>

<div class="page-wrapper">
    <div class="container">
        <div class="auth-wrapper">
            <div class="auth-card">
                <?php if ($paso === 'ingresar'): ?>
                <div class="auth-title"><i class="fas fa-user-circle" style="color:var(--primary)"></i> Iniciar Sesión</div>
                <div class="auth-sub">Ingresa a tu cuenta para continuar</div>
                <?php elseif ($paso === 'recuperar_clave'): ?>
                <div class="auth-title"><i class="fas fa-key" style="color:var(--primary)"></i> Nueva contraseña</div>
                <div class="auth-sub">Elige tu nueva contraseña de la tienda</div>
                <?php else: ?>
                <div class="auth-title"><i class="fas fa-key" style="color:var(--primary)"></i> Recuperar contraseña</div>
                <div class="auth-sub">Te enviaremos un código a tu correo</div>
                <?php endif; ?>

                <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>
                <?php if ($info): ?>
                <div class="alert" style="background:var(--primary-bg);color:var(--text);font-size:.85rem;border-left:4px solid var(--primary)"><?= htmlspecialchars($info) ?></div>
                <?php endif; ?>

                <?php if ($paso === 'ingresar'): ?>
                <form method="POST" action="<?= htmlspecialchars($enlaceLogin) ?>" autocomplete="off">
                    <div class="form-group">
                        <label class="form-label">Correo electrónico</label>
                        <input type="email" name="email" class="form-control" placeholder="tu@correo.com" value="<?= htmlspecialchars($email) ?>" required autofocus autocomplete="username">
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
                    <button type="submit" name="accion" value="ingresar" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-sign-in-alt"></i> Ingresar
                    </button>
                    <div style="text-align:center;margin-top:12px;font-size:.88rem">
                        ¿No recuerdas tu contraseña?
                        <button type="submit" name="accion" value="ir_recuperar" formnovalidate style="background:none;border:none;color:var(--primary);cursor:pointer;padding:0;font:inherit;text-decoration:underline">Haz clic aquí</button>
                    </div>
                </form>

                <?php elseif ($paso === 'recuperar_correo'): ?>
                <form method="POST" action="<?= htmlspecialchars($enlaceLogin) ?>" autocomplete="off">
                    <div class="form-group">
                        <label class="form-label">Correo electrónico</label>
                        <input type="email" name="email" class="form-control" placeholder="tu@correo.com" value="<?= htmlspecialchars($email) ?>" required autofocus>
                    </div>
                    <button type="submit" name="accion" value="enviar_codigo" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-envelope"></i> Enviar código
                    </button>
                </form>

                <?php elseif ($paso === 'recuperar_codigo'): ?>
                <form method="POST" action="<?= htmlspecialchars($enlaceLogin) ?>" autocomplete="off">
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
                        <i class="fas fa-check"></i> Confirmar código
                    </button>
                    <div style="text-align:center;margin-top:12px;font-size:.88rem">
                        ¿No llegó? <button type="submit" name="accion" value="enviar_codigo" formnovalidate style="background:none;border:none;color:var(--primary);cursor:pointer;padding:0;font:inherit;text-decoration:underline">Reenviar código</button>
                    </div>
                </form>

                <?php else: ?>
                <form method="POST" action="<?= htmlspecialchars($enlaceLogin) ?>" autocomplete="off">
                    <div class="form-group">
                        <label class="form-label">Correo electrónico</label>
                        <div style="padding:10px 0;font-weight:600;word-break:break-all"><?= htmlspecialchars($email) ?></div>
                    </div>
                    <input type="hidden" name="email" value="<?= htmlspecialchars($email) ?>">
                    <div class="form-group">
                        <label class="form-label">Nueva contraseña <span style="color:var(--danger)">*</span></label>
                        <div style="position:relative">
                            <input type="password" name="nueva" id="clave-nueva" class="form-control" minlength="8" maxlength="12" placeholder="8 a 12 caracteres" required autocomplete="new-password" style="padding-right:42px">
                            <button type="button" onclick="togglePass('clave-nueva', this)" tabindex="-1" aria-label="Mostrar u ocultar contraseña"
                                    style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--text-muted);font-size:.9rem;padding:4px">
                                <i class="fas fa-eye"></i>
                            </button>
                        </div>
                        <div class="form-hint">Entre 8 y 12 caracteres, con al menos una letra y un número, sin espacios.</div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Confirmar contraseña <span style="color:var(--danger)">*</span></label>
                        <div style="position:relative">
                            <input type="password" name="confirma" id="clave-confirma" class="form-control" required autocomplete="new-password" style="padding-right:42px">
                            <button type="button" onclick="togglePass('clave-confirma', this)" tabindex="-1" aria-label="Mostrar u ocultar contraseña"
                                    style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--text-muted);font-size:.9rem;padding:4px">
                                <i class="fas fa-eye"></i>
                            </button>
                        </div>
                        <div id="clave-coincidencia" class="form-hint" style="margin-top:6px"></div>
                    </div>
                    <button type="submit" name="accion" value="guardar_clave" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-check"></i> Confirmar
                    </button>
                </form>
                <?php endif; ?>

                <?php if ($paso !== 'ingresar'): ?>
                <div style="text-align:center;margin-top:16px;font-size:.9rem">
                    <a href="<?= htmlspecialchars($enlaceLogin) ?>" style="color:var(--primary)">Volver a iniciar sesión</a>
                </div>
                <?php endif; ?>

                <div style="text-align:center;margin-top:20px;font-size:.9rem;color:var(--text-muted)">
                    ¿No tienes cuenta?
                    <a href="<?= htmlspecialchars($enlaceRegistro) ?>">Regístrate aquí</a>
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

// Comparación en tiempo real de la nueva contraseña y su confirmación (solo al recuperar).
function compararClaves() {
    const nueva = document.getElementById('clave-nueva');
    const confirma = document.getElementById('clave-confirma');
    const msg = document.getElementById('clave-coincidencia');
    if (!nueva || !confirma || !msg) return;
    if (confirma.value === '') { msg.textContent = ''; return; }
    if (nueva.value === confirma.value) {
        msg.style.color = '#16a34a';
        msg.textContent = 'Las contraseñas coinciden.';
    } else {
        msg.style.color = 'var(--danger)';
        msg.textContent = 'La contraseña no coincide.';
    }
}
['clave-nueva', 'clave-confirma'].forEach(function (id) {
    const el = document.getElementById(id);
    if (el) el.addEventListener('input', compararClaves);
});
</script>
