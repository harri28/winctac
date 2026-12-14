<?php
// Consulta pública: indica solo si un DNI está afiliado al programa de puntos.
// No muestra código de cliente, nombre ni correo. Cada consulta cuenta como
// intento (mismo límite que el login) para frenar la búsqueda masiva de DNI.
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/fidelizacion_api.php';

$resultado = null;   // true = afiliado, false = no afiliado, null = sin consulta
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $dni   = preg_replace('/\D/', '', (string) ($_POST['dni'] ?? ''));
    $pdo   = getDB();
    $clave = loginClave('consulta-dni:' . ($_SERVER['REMOTE_ADDR'] ?? ''));

    if (!preg_match('/^\d{8}$/', $dni)) {
        $error = 'Ingresa un DNI de 8 dígitos.';
    } elseif ($bloqueado = loginBloqueado($pdo, $clave)) {
        $error = 'Demasiadas consultas. Intenta de nuevo en ' . ceil($bloqueado / 60) . ' minuto(s).';
    } else {
        registrarIntentoFallido($pdo, $clave);
        $v = fidValidarDni($pdo, $dni);
        if ($v['ok']) {
            $resultado = (bool) $v['registrado'];
        } else {
            $error = 'No pudimos consultar en este momento. Intenta más tarde.';
        }
    }
}

$pageTitle   = 'Programa de puntos';
$currentPage = 'puntos';
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-wrapper">
    <div class="container">
        <div class="auth-wrapper" style="max-width:560px">
            <div class="auth-card">
                <div class="auth-title"><i class="fas fa-star" style="color:var(--primary)"></i> Programa de puntos</div>
                <div class="auth-sub">Consulta si tu DNI está afiliado al programa de puntos</div>

                <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <?php if ($resultado === true): ?>
                <div class="alert alert-success">
                    Tu DNI está afiliado al programa de puntos. Inicia sesión para ver tus movimientos.
                </div>
                <div style="text-align:center;margin:16px 0">
                    <a href="<?= BASE_URL ?>/cuenta/login" class="btn btn-primary"><i class="fas fa-sign-in-alt"></i> Iniciar sesión</a>
                </div>
                <?php elseif ($resultado === false): ?>
                <div class="alert" style="background:var(--primary-bg);color:var(--text);border-left:4px solid var(--primary)">
                    Tu DNI no está afiliado al programa de puntos. Regístrate para afiliarte.
                </div>
                <div style="text-align:center;margin:16px 0">
                    <a href="<?= BASE_URL ?>/cuenta/registro" class="btn btn-primary"><i class="fas fa-user-plus"></i> Crear cuenta</a>
                </div>
                <?php endif; ?>

                <form method="POST" onsubmit="const b=this.querySelector('button'); b.disabled=true; b.innerHTML='<i class=&quot;fas fa-spinner fa-spin&quot;></i> Consultando… puede tardar unos segundos';">
                    <div class="form-group">
                        <label class="form-label">DNI</label>
                        <input type="text" name="dni" class="form-control" maxlength="8" inputmode="numeric" placeholder="8 dígitos" required
                               value="<?= htmlspecialchars($_POST['dni'] ?? '') ?>">
                    </div>
                    <button type="submit" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-search"></i> Consultar
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
