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
        <div style="max-width:640px;margin:0 auto">

            <!-- Formulario principal: registro y validación de DNI -->
            <div class="auth-card" style="max-width:none">
                <div class="auth-title"><i class="fas fa-star" style="color:var(--primary)"></i> Regístrate para recibir puntos</div>
                <div class="auth-sub">Acumula puntos con tus compras en nuestra tienda física, identificándote con tu DNI, y canjéalos en tienda.</div>

                <div style="text-align:center;margin:18px 0 24px">
                    <a href="<?= BASE_URL ?>/cuenta/registro" class="btn btn-primary btn-lg"><i class="fas fa-user-plus"></i> Crear cuenta</a>
                </div>

                <div style="border-top:1px solid var(--border);padding-top:20px">
                    <div style="font-weight:600;margin-bottom:8px">¿Ya estás registrado? Valida tu DNI</div>

                    <?php if ($error): ?>
                    <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
                    <?php endif; ?>

                    <?php if ($resultado === true): ?>
                    <div class="alert alert-success">
                        Ya estás registrado en el programa de puntos. Inicia sesión para ver tus puntos.
                    </div>
                    <?php elseif ($resultado === false): ?>
                    <div class="alert" style="background:var(--primary-bg);color:var(--text);border-left:4px solid var(--primary)">
                        Aún no estás registrado en el programa de puntos. Crea tu cuenta para afiliarte.
                    </div>
                    <?php endif; ?>

                    <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap"
                          onsubmit="const b=this.querySelector('button'); b.disabled=true; b.innerHTML='<i class=&quot;fas fa-spinner fa-spin&quot;></i> Validando…';">
                        <input type="text" name="dni" class="form-control" maxlength="8" inputmode="numeric" placeholder="DNI (8 dígitos)" required
                               value="<?= htmlspecialchars($_POST['dni'] ?? '') ?>" style="flex:1;min-width:180px">
                        <button type="submit" class="btn btn-secondary">
                            <i class="fas fa-check"></i> Validar
                        </button>
                    </form>
                </div>
            </div>

            <!-- Formulario pequeño: consulta de puntos con DNI y contraseña (usa el login existente) -->
            <div class="auth-card" style="max-width:none;margin-top:20px;padding:20px">
                <div style="font-weight:700;margin-bottom:4px"><i class="fas fa-search" style="color:var(--primary)"></i> Consulta tus puntos</div>
                <div style="font-size:.85rem;color:var(--text-muted);margin-bottom:12px">Ingresa tu DNI y tu contraseña para ver tus movimientos.</div>
                <form method="POST" action="<?= BASE_URL ?>/cuenta/login?redirect=<?= urlencode(BASE_URL . '/cuenta/puntos') ?>">
                    <div style="display:flex;gap:10px;flex-wrap:wrap">
                        <input type="text" name="email" class="form-control" maxlength="8" inputmode="numeric" placeholder="DNI" required style="flex:1;min-width:140px">
                        <input type="password" name="password" class="form-control" maxlength="12" placeholder="Contraseña" required autocomplete="current-password" style="flex:1;min-width:140px">
                        <button type="submit" class="btn btn-primary"><i class="fas fa-sign-in-alt"></i> Consultar</button>
                    </div>
                </form>
            </div>

        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
