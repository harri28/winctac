<?php
// Programa de puntos (público): información y accesos. No hay consultas por DNI
// en esta página: los puntos solo se ven con una cuenta iniciada.
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth_cliente.php';

$pageTitle   = 'Programa de puntos';
$currentPage = 'puntos';
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-wrapper">
    <div class="container">
        <div style="max-width:640px;margin:0 auto">
            <div class="auth-card" style="max-width:none;text-align:center">
                <?php if (clienteLogueado()): ?>
                <div class="auth-title"><i class="fas fa-star" style="color:var(--primary)"></i> Programa de puntos</div>
                <div class="auth-sub" style="margin-bottom:22px">
                    Ya estás afiliado. Revisa tus puntos y tus movimientos.
                </div>
                <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
                    <a href="<?= BASE_URL ?>/cuenta/puntos" class="btn btn-primary btn-lg"><i class="fas fa-star"></i> Ver mis puntos</a>
                </div>
                <?php else: ?>
                <div class="auth-title"><i class="fas fa-star" style="color:var(--primary)"></i> Regístrate para recibir puntos</div>
                <div class="auth-sub" style="margin-bottom:22px">
                    Acumula puntos con tus compras en nuestra tienda física, identificándote con tu DNI, y canjéalos en tienda.
                </div>

                <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
                    <a href="<?= BASE_URL ?>/cuenta/registro" class="btn btn-primary btn-lg"><i class="fas fa-user-plus"></i> Crear cuenta</a>
                    <a href="<?= BASE_URL ?>/cuenta/login?redirect=<?= urlencode(BASE_URL . '/cuenta/puntos') ?>" class="btn btn-secondary btn-lg"><i class="fas fa-sign-in-alt"></i> Ya tengo cuenta</a>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
