<?php
// Todo lo que pueda terminar en header('Location: ...') debe resolverse
// ANTES de includes/header.php: ese archivo ya imprime HTML, así que un
// redirect después fallaría en silencio (headers already sent).
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth_cliente.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/puntos.php';
require_once __DIR__ . '/../includes/identidad.php';
require_once __DIR__ . '/../includes/crm.php';   // define crmVincularCliente(): el alta vincula el DNI con el padrón CRM
require_once __DIR__ . '/../includes/fidelizacion_api.php';

if (clienteLogueado()) { header('Location: ' . BASE_URL . '/'); exit; }

$error = '';
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $paterno = trim((string) ($_POST['apellido_paterno'] ?? ''));
    $materno = trim((string) ($_POST['apellido_materno'] ?? ''));
    $fecha   = trim((string) ($_POST['fecha_nacimiento'] ?? ''));
    $pass    = (string) ($_POST['password'] ?? '');
    $dni     = normalizarDocumento($_POST['dni'] ?? '');
    $email   = trim((string) ($_POST['email'] ?? ''));

    // Reglas de la cuenta (la API de fidelización exige 8 a 12 caracteres).
    $fechaOk = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)
        && checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4))
        && $fecha <= date('Y-m-d');
    $passOk  = (bool) preg_match('/^(?=.*[A-Za-z])(?=.*\d)\S{8,12}$/', $pass);

    if ($paterno === '' || $materno === '') {
        $error = 'Completa tus dos apellidos.';
    } elseif (!$fechaOk) {
        $error = 'Ingresa una fecha de nacimiento válida.';
    } elseif (!$passOk) {
        $error = 'La contraseña debe tener entre 8 y 12 caracteres, con al menos una letra y un número, y sin espacios.';
    } elseif (($errDatos = clienteValidarDatos([
        'nombre'    => $_POST['nombre'] ?? '',
        'dni'       => $_POST['dni'] ?? '',
        'email'     => $email,
        'celular'   => $_POST['celular'] ?? '',
        'password'  => $pass,
        'password2' => $_POST['password2'] ?? '',
    ])) !== null) {
        // Mismas reglas que la cuenta local: si fallan, el ERP no se toca.
        $error = $errDatos;
    } elseif (!preg_match('/^\d{8}$/', $dni)) {
        // La API de puntos solo acepta DNI de 8 dígitos (CE no se registra allí).
        $error = 'El programa de puntos requiere un DNI de 8 dígitos.';
    } elseif (($vDni = fidValidarDni($pdo, $dni)) && (!$vDni['ok'] || $vDni['registrado'])) {
        // El DNI ya está en el programa de puntos (o el ERP no responde): no se vuelve a registrar.
        $error = $vDni['ok']
            ? 'Tu DNI ya está registrado en el programa de puntos. Inicia sesión con tu DNI y tu contraseña.'
            : 'No pudimos validar tu DNI en este momento. Intenta más tarde.';
    } else {
        // Antes de hablar con el ERP: si el correo o el DNI ya existen en nuestra base, no se registra.
        $dup = $pdo->prepare('SELECT 1 FROM clientes WHERE email = ? OR (dni <> \'\' AND UPPER(regexp_replace(dni, \'[\s.\-]\', \'\', \'g\')) = ?)');
        $dup->execute([$email, $dni]);
        if ($dup->fetch()) {
            $error = 'Ya existe una cuenta con ese correo o DNI. Inicia sesión.';
        } else {
            // 1) El ERP registra al cliente. Si no acepta, no se crea nada en nuestra base.
            $erp = fidRegistrarCliente($pdo, [
                'dni'             => $dni,
                'nombre'          => trim((string) ($_POST['nombre'] ?? '')),
                'apellido_paterno' => $paterno,
                'apellido_materno' => $materno,
                'fecha_nacimiento' => $fecha,
                'email'           => $email,
                'password'        => $pass,
            ]);
            if (!$erp['ok']) {
                $error = $erp['error'];
            } else {
                // 2) Cuenta local con todos los datos del formulario y el código del ERP.
                $r = clienteRegistrar($pdo, [
                    'nombre'           => $_POST['nombre'] ?? '',
                    'apellido_paterno' => $paterno,
                    'apellido_materno' => $materno,
                    'fecha_nacimiento' => $fecha,
                    'codigo_erp'       => $erp['codigo'],
                    'dni'              => $_POST['dni'] ?? '',
                    'email'            => $email,
                    'celular'          => $_POST['celular'] ?? '',
                    'direccion'        => $_POST['direccion'] ?? '',
                    'distrito'         => $_POST['distrito'] ?? '',
                    'ciudad'           => $_POST['ciudad'] ?? 'Lima',
                    'password'         => $pass,
                    'password2'        => $_POST['password2'] ?? '',
                ]);
                if ($r['ok']) {
                    loginCliente($r['cliente']);
                    // Tarjeta de bienvenida con el resultado que devuelve el ERP (sin cálculos propios).
                    // Va aparte del aviso del CRM para que uno no reemplace al otro.
                    $_SESSION['bienvenida_fid'] = ['codigo' => $erp['codigo'], 'puntos' => (int) $erp['puntos']];
                    // Solo el aviso: ningún monto ni punto del CRM hasta validar la identidad
                    if ($aviso = crmMensajeCliente($pdo, (int) $r['cliente']['id'])) setFlashToast($aviso, 'info');
                    header('Location: ' . redirectInterno($_GET['redirect'] ?? null));
                    exit;
                }
                // Caso raro: el ERP ya tiene al cliente y nuestra base no pudo guardarlo.
                error_log('[registro] ERP registró ' . $erp['codigo'] . ' pero la cuenta local falló: ' . $r['error']);
                $error = $r['error'];
            }
        }
    }
}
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

                <form method="POST">
                    <div class="form-group">
                        <label class="form-label">DNI / CE <span style="color:var(--danger)">*</span></label>
                        <input type="text" id="reg-dni" name="dni" class="form-control" maxlength="15" inputmode="numeric" placeholder="Ingresa tu DNI (8 dígitos) para completar tus datos" value="<?= htmlspecialchars($_POST['dni'] ?? '') ?>" required autofocus>
                        <div id="reg-dni-msg" class="form-hint" style="margin-top:6px"></div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                        <div class="form-group">
                            <label class="form-label">Nombre <span style="color:var(--danger)">*</span></label>
                            <input type="text" name="nombre" class="form-control" value="<?= htmlspecialchars($_POST['nombre'] ?? '') ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Apellido paterno <span style="color:var(--danger)">*</span></label>
                            <input type="text" name="apellido_paterno" class="form-control" maxlength="50" value="<?= htmlspecialchars($_POST['apellido_paterno'] ?? '') ?>" required>
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                        <div class="form-group">
                            <label class="form-label">Apellido materno <span style="color:var(--danger)">*</span></label>
                            <input type="text" name="apellido_materno" class="form-control" maxlength="50" value="<?= htmlspecialchars($_POST['apellido_materno'] ?? '') ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Fecha de nacimiento <span style="color:var(--danger)">*</span></label>
                            <input type="date" name="fecha_nacimiento" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($_POST['fecha_nacimiento'] ?? '') ?>" required>
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                        <div class="form-group">
                            <label class="form-label">Correo electrónico <span style="color:var(--danger)">*</span></label>
                            <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Celular <span style="color:var(--danger)">*</span></label>
                            <input type="tel" name="celular" class="form-control" placeholder="999 999 999" value="<?= htmlspecialchars($_POST['celular'] ?? '') ?>" required>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Dirección</label>
                        <input type="text" name="direccion" class="form-control" placeholder="Av. Los Pinos 123" value="<?= htmlspecialchars($_POST['direccion'] ?? '') ?>">
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                        <div class="form-group">
                            <label class="form-label">Distrito</label>
                            <input type="text" name="distrito" class="form-control" value="<?= htmlspecialchars($_POST['distrito'] ?? '') ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Ciudad</label>
                            <input type="text" name="ciudad" class="form-control" value="<?= htmlspecialchars($_POST['ciudad'] ?? 'Lima') ?>">
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                        <div class="form-group">
                            <label class="form-label">Contraseña <span style="color:var(--danger)">*</span></label>
                            <input type="password" name="password" class="form-control" minlength="8" maxlength="12" placeholder="8 a 12 caracteres" required>
                            <div class="form-hint">Entre 8 y 12 caracteres, con al menos una letra y un número, sin espacios.</div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Confirmar contraseña <span style="color:var(--danger)">*</span></label>
                            <input type="password" name="password2" class="form-control" required>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-user-plus"></i> Crear cuenta
                    </button>
                </form>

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

                <div style="text-align:center;margin-top:20px;font-size:.9rem;color:var(--text-muted)">
                    ¿Ya tienes cuenta? <a href="<?= BASE_URL ?>/cuenta/login">Inicia sesión</a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
