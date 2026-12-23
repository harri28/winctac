<?php
// Todo lo que pueda terminar en header('Location: ...') debe resolverse
// ANTES de includes/header.php: ese archivo ya imprime HTML, así que un
// redirect después fallaría en silencio (headers already sent).
//
// Registro en 3 pasos:
//   1) datos       → botón "Verificar": valida datos y envía un código al correo.
//   2) codigo      → el cliente escribe el código de 6 dígitos.
//   3) clave       → con el correo verificado: contraseña y "Crear cuenta" (ERP + cuenta local).
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth_cliente.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/puntos.php';
require_once __DIR__ . '/../includes/identidad.php';
require_once __DIR__ . '/../includes/crm.php';   // define crmVincularCliente(): el alta vincula el DNI con el padrón CRM
require_once __DIR__ . '/../includes/fidelizacion_api.php';
require_once __DIR__ . '/../includes/correo.php';
require_once __DIR__ . '/../includes/rate_limit.php';

if (clienteLogueado()) { header('Location: ' . BASE_URL . '/'); exit; }

// Valida los datos personales (sin contraseña). Devuelve null si están bien.
function registroValidarDatos(array $p): ?string {
    $nombre  = trim((string) ($p['nombre'] ?? ''));
    $paterno = trim((string) ($p['apellido_paterno'] ?? ''));
    $materno = trim((string) ($p['apellido_materno'] ?? ''));
    $fecha   = trim((string) ($p['fecha_nacimiento'] ?? ''));
    $email   = trim((string) ($p['email'] ?? ''));
    $dni     = normalizarDocumento($p['dni'] ?? '');
    $celular = preg_replace('/[\s.\-()]+/', '', (string) ($p['celular'] ?? ''));

    if ($nombre === '') return 'Completa tu nombre.';
    if ($paterno === '' || $materno === '') return 'Completa tus dos apellidos.';
    $fechaOk = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)
        && checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4))
        && $fecha <= date('Y-m-d');
    if (!$fechaOk) return 'Ingresa una fecha de nacimiento válida.';
    // Edad mínima para registrarse: 16 años cumplidos.
    if ($fecha > date('Y-m-d', strtotime('-16 years'))) return 'Debes tener al menos 16 años para registrarte.';
    if (!preg_match('/^\d{8}$/', $dni)) return 'El programa de puntos requiere un DNI de 8 dígitos.';
    if (!preg_match('/^9\d{8}$/', $celular)) return 'Ingresa un celular válido de 9 dígitos que empiece con 9.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return 'El correo electrónico no es válido.';
    return null;
}

// Revisa que el DNI y el correo no estén ya registrados (ERP y nuestra base).
function registroDuplicados(PDO $pdo, string $dni, string $email): ?string {
    // Solo nuestra base: correo o DNI ya usados en la tienda bloquean el registro.
    $dup = $pdo->prepare('SELECT 1 FROM clientes WHERE email = ? OR (dni <> \'\' AND UPPER(regexp_replace(dni, \'[\s.\-]\', \'\', \'g\')) = ?)');
    $dup->execute([$email, $dni]);
    if ($dup->fetch()) return 'Ya existe una cuenta con ese correo o DNI. Inicia sesión.';
    return null;
}

$pdo    = getDB();
$error  = '';
$paso   = 'datos';   // datos → codigo → clave
$accion = $_POST['accion'] ?? '';
$email  = trim((string) ($_POST['email'] ?? ''));
$dni    = normalizarDocumento($_POST['dni'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $errDatos = registroValidarDatos($_POST);

    if ($errDatos !== null) {
        $error = $errDatos;

    } elseif ($accion === 'enviar_codigo') {
        // Si viene del paso del código (el campo "codigo" existe ahí), un error vuelve a ese paso.
        $paso = isset($_POST['codigo']) ? 'codigo' : 'datos';
        // Sin límite por IP (se quitó a pedido). Sigue el límite de un código por minuto por correo.
        if ($dupError = registroDuplicados($pdo, $dni, $email)) {
            $error = $dupError;
        } else {
            // El DNI debe consultarse en el ERP: si ya está afiliado, no se crea nada (ni en el ERP ni en la tienda).
            $vDni = fidValidarDni($pdo, $dni);
            if (!$vDni['ok']) {
                $error = 'No pudimos validar tu DNI en este momento. Intenta más tarde.';
            } elseif ($vDni['registrado']) {
                $error = 'Usuario registrado.';
            } else {
                $envio = verificacionCorreoEnviar($pdo, $email, trim((string) ($_POST['nombre'] ?? '')));
                if ($envio['ok']) {
                    $paso = 'codigo';
                } else {
                    $error = $envio['error'];
                }
            }
        }

    } elseif ($accion === 'confirmar_codigo') {
        $paso = 'codigo';
        $r = verificacionCorreoConfirmar($pdo, $email, trim((string) ($_POST['codigo'] ?? '')));
        if ($r['ok']) {
            $reg = $_SESSION['registro_erp'] ?? [];
            $_SESSION['correo_verificado'] = [
                'email'          => $email,
                'hasta'          => time() + 1800,
                'erp_registrado' => ($reg['dni'] ?? '') === $dni && !empty($reg['registrado']),
            ];
            $paso = 'clave';
        } else {
            $error = $r['error'];
        }

    } elseif ($accion === 'crear') {
        $paso = 'clave';
        $ver = $_SESSION['correo_verificado'] ?? null;
        if (!$ver || $ver['email'] !== $email || $ver['hasta'] < time()) {
            $paso  = 'datos';
            $error = 'Tu correo no está verificado o la verificación venció. Vuelve a verificarlo.';
        } else {
            $pass   = (string) ($_POST['password'] ?? '');
            $pass2  = (string) ($_POST['password2'] ?? '');
            $paterno = trim((string) ($_POST['apellido_paterno'] ?? ''));
            $materno = trim((string) ($_POST['apellido_materno'] ?? ''));
            $fecha   = trim((string) ($_POST['fecha_nacimiento'] ?? ''));

            if (!preg_match('/^(?=.*[A-Za-z])(?=.*\d)\S{8,12}$/', $pass)) {
                $error = 'La contraseña debe tener entre 8 y 12 caracteres, con al menos una letra y un número, y sin espacios.';
            } elseif ($pass !== $pass2) {
                $error = 'Las contraseñas no coinciden.';
            } elseif ($dupError = registroDuplicados($pdo, $dni, $email)) {
                $error = $dupError;
            } else {
                // 1) El ERP registra al cliente con una contraseña GENERADA (el cliente no la ve ni la usa).
                //    La contraseña de la tienda nunca se envía al ERP.
                $claveErp = 'Wt' . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT) . 'a';
                $erp = fidRegistrarCliente($pdo, [
                    'dni'              => $dni,
                    'nombre'           => trim((string) ($_POST['nombre'] ?? '')),
                    'apellido_paterno' => $paterno,
                    'apellido_materno' => $materno,
                    'fecha_nacimiento' => $fecha,
                    'email'            => $email,
                    'celular'          => preg_replace('/[\s.\-()]+/', '', (string) ($_POST['celular'] ?? '')),
                    'password'         => $claveErp,
                ]);
                if (!$erp['ok']) {
                    $error = $erp['error'];
                } else {
                    // 2) Cuenta de la tienda con la contraseña del cliente y el código que devuelve el ERP.
                    $r = clienteRegistrar($pdo, [
                        'nombre'           => $_POST['nombre'] ?? '',
                        'apellido_paterno' => $paterno,
                        'apellido_materno' => $materno,
                        'fecha_nacimiento' => $fecha,
                        'codigo_erp'       => $erp['codigo'],
                        'dni'              => $dni,
                        'email'            => $email,
                        'celular'          => $_POST['celular'] ?? '',
                        'password'         => $pass,
                        'password2'        => $pass2,
                    ]);
                    if ($r['ok']) {
                        unset($_SESSION['correo_verificado'], $_SESSION['registro_erp']);
                        loginCliente($r['cliente']);
                        // Tarjeta de bienvenida con el resultado que devuelve el ERP (sin cálculos propios).
                        $_SESSION['bienvenida_fid'] = ['codigo' => $erp['codigo'], 'puntos' => (int) $erp['puntos']];
                        if ($aviso = crmMensajeCliente($pdo, (int) $r['cliente']['id'])) setFlashToast($aviso, 'info');
                        header('Location: ' . redirectInterno($_GET['redirect'] ?? null));
                        exit;
                    }
                    // Caso raro: el ERP ya tiene al cliente y la tienda no pudo guardarlo.
                    error_log('[registro] ERP registró ' . $erp['codigo'] . ' pero la cuenta local falló: ' . $r['error']);
                    $error = $r['error'];
                }
            }
        }
    }
}

// Post/Redirect/Get: el resultado de un POST se guarda en sesión y se muestra en un GET.
// Así recargar la página no reenvía el formulario y los datos aparecen una sola vez.
$flash = $_SESSION['reg_flash'] ?? null;
unset($_SESSION['reg_flash']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['reg_flash'] = [
        'error'   => $error,
        'paso'    => $paso,
        'valores' => array_diff_key($_POST, ['password' => 1, 'password2' => 1]),
    ];
    header('Location: ' . $_SERVER['REQUEST_URI']);
    exit;
}
if ($flash) {
    $error   = (string) $flash['error'];
    $paso    = (string) $flash['paso'];
    $valores = (array) $flash['valores'];
} else {
    $valores = [];
}

// En los pasos 2 y 3 los datos personales quedan bloqueados (ya verificados).
$bloquear = $paso !== 'datos' ? ' readonly' : '';
$v = fn (string $k) => htmlspecialchars((string) ($valores[$k] ?? ''));

$pageTitle  = 'Crear Cuenta';
$currentPage = 'registro';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-wrapper">
    <div class="container">
        <div class="auth-wrapper" style="max-width:540px">
            <div class="auth-card">
                <div class="auth-title"><i class="fas fa-user-plus" style="color:var(--primary)"></i> Crear Cuenta</div>
                <div class="auth-sub">Crea tu cuenta para realizar pedidos<?= !empty($cfg['puntos_activo']) ? ' y afiliarte al programa de puntos' : '' ?></div>

                <?php if (!empty($cfg['puntos_activo'])): ?>
                <div class="alert" style="background:var(--primary-bg);color:var(--text);font-size:.85rem;border-left:4px solid var(--primary)">
                    <i class="fas fa-star" style="color:var(--primary)"></i>
                    Al registrarte quedas afiliado al <strong>programa de puntos</strong>: acumulas puntos con tus compras en nuestra
                    tienda física, identificándote con tu DNI, y los canjeas en tienda.
                </div>
                <?php endif; ?>

                <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <?php if ($paso === 'codigo'): ?>
                <div class="alert" style="background:var(--primary-bg);color:var(--text);font-size:.85rem;border-left:4px solid var(--primary)">
                    Enviamos un código de 6 dígitos a <strong><?= $v('email') ?></strong>. Revisa también la carpeta de spam.
                </div>
                <?php endif; ?>

                <form method="POST" id="form-registro" autocomplete="off">
                    <?php if ($paso === 'clave'): ?>
                    <?php /* Paso de contraseña: solo se muestra el correo. Los datos personales
                             viajan en campos ocultos para que el servidor los vuelva a validar. */ ?>
                    <div class="form-group">
                        <label class="form-label">Correo electrónico</label>
                        <div style="padding:10px 0;font-weight:600;word-break:break-all"><?= $v('email') ?></div>
                    </div>
                    <?php foreach (['dni', 'nombre', 'apellido_paterno', 'apellido_materno', 'fecha_nacimiento', 'email', 'celular'] as $campo): ?>
                    <input type="hidden" name="<?= $campo ?>" value="<?= $v($campo) ?>">
                    <?php endforeach; ?>
                    <?php else: ?>
                    <div class="form-group">
                        <label class="form-label">DNI <span style="color:var(--danger)">*</span></label>
                        <input type="text" id="reg-dni" name="dni" class="form-control" maxlength="8" pattern="\d{8}" title="El DNI debe tener 8 dígitos" inputmode="numeric" placeholder="8 dígitos" oninput="this.value = this.value.replace(/\D/g, '').slice(0, 8)" value="<?= $v('dni') ?>" required<?= $bloquear ?> <?= $paso === 'datos' ? 'autofocus' : '' ?>>
                        <div id="reg-dni-msg" class="form-hint" style="margin-top:6px"></div>
                        <div id="reg-dni-erp" class="form-hint" style="margin-top:6px"></div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                        <div class="form-group">
                            <label class="form-label">Nombre <span style="color:var(--danger)">*</span></label>
                            <input type="text" name="nombre" class="form-control" value="<?= $v('nombre') ?>" required<?= $bloquear ?>>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Apellido paterno <span style="color:var(--danger)">*</span></label>
                            <input type="text" name="apellido_paterno" class="form-control" maxlength="50" value="<?= $v('apellido_paterno') ?>" required<?= $bloquear ?>>
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                        <div class="form-group">
                            <label class="form-label">Apellido materno <span style="color:var(--danger)">*</span></label>
                            <input type="text" name="apellido_materno" class="form-control" maxlength="50" value="<?= $v('apellido_materno') ?>" required<?= $bloquear ?>>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Fecha de nacimiento <span style="color:var(--danger)">*</span></label>
                            <input type="date" name="fecha_nacimiento" class="form-control" max="<?= date('Y-m-d', strtotime('-16 years')) ?>" value="<?= $v('fecha_nacimiento') ?>" required<?= $bloquear ?>>
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                        <div class="form-group">
                            <label class="form-label">Celular <span style="color:var(--danger)">*</span></label>
                            <input type="tel" name="celular" class="form-control" placeholder="" inputmode="numeric" maxlength="9" pattern="9[0-9]{8}" title="Celular de 9 dígitos que empiece con 9" oninput="this.value = this.value.replace(/\D/g, '').slice(0, 9)" value="<?= $v('celular') ?>" required<?= $bloquear ?>>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Correo electrónico <span style="color:var(--danger)">*</span></label>
                            <input type="email" id="reg-email" name="email" class="form-control" value="<?= $v('email') ?>" required<?= $bloquear ?>>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if ($paso === 'datos'): ?>
                    <button type="submit" id="btn-verificar" name="accion" value="enviar_codigo" class="btn btn-primary btn-full btn-lg" style="margin-top:8px"<?= $v('email') === '' ? ' disabled' : '' ?>>
                        <i class="fas fa-envelope"></i> Verificar por correo
                    </button>

                    <?php elseif ($paso === 'codigo'): ?>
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

                    <?php else: ?>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                        <div class="form-group">
                            <label class="form-label">Contraseña <span style="color:var(--danger)">*</span></label>
                            <div style="position:relative">
                                <input type="password" name="password" id="reg-clave" class="form-control" minlength="8" maxlength="12" placeholder="8 a 12 caracteres" required style="padding-right:42px">
                                <button type="button" onclick="togglePass('reg-clave', this)" tabindex="-1" aria-label="Mostrar u ocultar contraseña"
                                        style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--text-muted);font-size:.9rem;padding:4px">
                                    <i class="fas fa-eye"></i>
                                </button>
                            </div>
                            <div class="form-hint">Entre 8 y 12 caracteres, con al menos una letra y un número, sin espacios.</div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Confirmar contraseña <span style="color:var(--danger)">*</span></label>
                            <div style="position:relative">
                                <input type="password" name="password2" id="reg-clave2" class="form-control" required style="padding-right:42px">
                                <button type="button" onclick="togglePass('reg-clave2', this)" tabindex="-1" aria-label="Mostrar u ocultar contraseña"
                                        style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--text-muted);font-size:.9rem;padding:4px">
                                    <i class="fas fa-eye"></i>
                                </button>
                            </div>
                            <div id="reg-coincidencia" class="form-hint" style="margin-top:6px"></div>
                        </div>
                    </div>
                    <button type="submit" name="accion" value="crear" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-user-plus"></i> Crear cuenta
                    </button>
                    <?php endif; ?>
                </form>

                <?php if ($paso === 'datos'): ?>
                <script>
                // Al entrar a Nombre o a un apellido, se consulta el DNI en RENIEC (una vez por DNI)
                // y se completan los campos vacíos. La consulta la hace el servidor.
                let dniConsultado = '';
                async function consultarDniReniec() {
                    const dniInput = document.getElementById('reg-dni');
                    const dni = dniInput.value.replace(/\D/g, '');
                    const msg = document.getElementById('reg-dni-msg');
                    if (!/^\d{8}$/.test(dni) || dni === dniConsultado) return;
                    dniConsultado = dni;
                    msg.style.color = 'var(--text-muted)';
                    msg.textContent = 'Buscando en RENIEC…';
                    try {
                        const r = await fetch(window.BASE_URL + '/api/index.php?action=buscar_dni&dni=' + dni);
                        const j = await r.json();
                        if (!j.success) {
                            dniConsultado = '';
                            msg.style.color = 'var(--danger)';
                            msg.textContent = j.error;
                            return;
                        }
                        const d = j.data;
                        const form = dniInput.form;
                        if (d.nombres && !form.nombre.value) form.nombre.value = d.nombres;
                        if (d.apellido_paterno && !form.apellido_paterno.value) form.apellido_paterno.value = d.apellido_paterno;
                        if (d.apellido_materno && !form.apellido_materno.value) form.apellido_materno.value = d.apellido_materno;
                        if (d.fecha_nacimiento && /^\d{4}-\d{2}-\d{2}$/.test(d.fecha_nacimiento) && !form.fecha_nacimiento.value) form.fecha_nacimiento.value = d.fecha_nacimiento;
                        msg.textContent = '';
                    } catch (e) {
                        dniConsultado = '';
                        msg.style.color = 'var(--danger)';
                        msg.textContent = 'No pudimos consultar el DNI. Completa tus datos a mano.';
                    }
                }
                ['nombre', 'apellido_paterno', 'apellido_materno'].forEach(function (n) {
                    const el = document.querySelector('input[name="' + n + '"]');
                    if (el) el.addEventListener('focus', consultarDniReniec);
                });
                </script>
                <?php endif; ?>

                <div style="text-align:center;margin-top:20px;font-size:.9rem;color:var(--text-muted)">
                    ¿Ya tienes cuenta? <a href="<?= BASE_URL ?>/cuenta/login">Inicia sesión</a>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// Al recargar (F5), el navegador rellena los campos con lo último escrito. Solo en ese
// caso, y fuera del paso del código, se vacía el formulario. Un error de validación
// (navegación normal tras enviar) conserva los datos.
window.addEventListener('pageshow', function () {
    var nav = performance.getEntriesByType('navigation')[0];
    var recargada = nav && nav.type === 'reload';
    var f = document.getElementById('form-registro');
    if (f && recargada && !f.querySelector('[name="codigo"]')) f.reset();
    activarBotonVerificar();
});

// "Verificar por correo" solo se activa con un correo con formato válido.
var dniYaRegistrado = false;
function activarBotonVerificar() {
    var email = document.getElementById('reg-email');
    var boton = document.getElementById('btn-verificar');
    if (!email || !boton) return;
    boton.disabled = dniYaRegistrado || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim());
}

// Al completar los 8 dígitos, se consulta en el ERP si el DNI ya tiene cuenta.
// (La consulta a RENIEC sigue igual, al entrar a Nombre o apellidos.)
var dniConsultadoERP = '';
async function verificarDniRegistrado() {
    var dniInput = document.getElementById('reg-dni');
    var msg = document.getElementById('reg-dni-erp');
    if (!dniInput || !msg) return;
    var dni = dniInput.value.replace(/\D/g, '');
    if (!/^\d{8}$/.test(dni)) {
        // DNI incompleto: se limpia el estado anterior para no bloquear el botón por un DNI que ya no está.
        dniYaRegistrado = false;
        dniConsultadoERP = '';
        msg.textContent = '';
        activarBotonVerificar();
        return;
    }
    if (dni === dniConsultadoERP) return;
    dniConsultadoERP = dni;
    dniYaRegistrado = false;
    activarBotonVerificar();
    try {
        var r = await fetch(window.BASE_URL + '/api/index.php?action=validar_dni_registro&dni=' + dni);
        var j = await r.json();
        if (dni !== dniInput.value.replace(/\D/g, '')) return;   // cambió mientras consultaba
        if (!j.success) {
            dniYaRegistrado = false;
            msg.style.color = 'var(--danger)';
            msg.textContent = j.error;
        } else if (j.registrado) {
            // Ya afiliado en el ERP: no se permite crear una cuenta nueva.
            dniYaRegistrado = true;
            msg.style.color = 'var(--danger)';
            msg.textContent = 'Usuario registrado.';
        } else {
            dniYaRegistrado = false;
            msg.textContent = '';
        }
    } catch (e) {
        dniYaRegistrado = false;
        dniConsultadoERP = '';
    }
    activarBotonVerificar();
}

// Ojito: mostrar u ocultar un campo de contraseña.
function togglePass(id, btn) {
    var inp = document.getElementById(id);
    var mostrar = inp.type === 'password';
    inp.type = mostrar ? 'text' : 'password';
    btn.querySelector('i').className = mostrar ? 'fas fa-eye-slash' : 'fas fa-eye';
}

// Coincidencia en tiempo real de la contraseña y su confirmación.
function compararClavesRegistro() {
    var clave = document.getElementById('reg-clave');
    var confirma = document.getElementById('reg-clave2');
    var msg = document.getElementById('reg-coincidencia');
    if (!clave || !confirma || !msg) return;
    if (confirma.value === '') { msg.textContent = ''; return; }
    if (clave.value === confirma.value) {
        msg.style.color = '#16a34a';
        msg.textContent = 'Las contraseñas coinciden.';
    } else {
        msg.style.color = 'var(--danger)';
        msg.textContent = 'La contraseña no coincide.';
    }
}

document.addEventListener('DOMContentLoaded', function () {
    ['reg-clave', 'reg-clave2'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) el.addEventListener('input', compararClavesRegistro);
    });
    var email = document.getElementById('reg-email');
    if (email) email.addEventListener('input', activarBotonVerificar);
    var dni = document.getElementById('reg-dni');
    if (dni) dni.addEventListener('input', verificarDniRegistrado);
    activarBotonVerificar();
});
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
