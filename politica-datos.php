<?php
// Política de datos personales: el texto lo edita el administrador en Configuración.
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/database.php';

$pageTitle   = 'Política de datos';
$currentPage = 'politica-datos';
require_once __DIR__ . '/includes/header.php';

$politica = trim((string) ($cfg['portal_politica_datos'] ?? ''));
?>

<div class="page-wrapper">
    <div class="container">
        <div style="max-width:820px;margin:0 auto;padding:32px 0">
            <h1 class="section-title" style="margin-bottom:20px"><i class="fas fa-shield-halved"></i> Política de datos personales</h1>
            <div class="card" style="font-size:.95rem;line-height:1.75;color:var(--text)">
                <?php if ($politica !== ''): ?>
                <?= renderRichText($politica) ?>
                <?php else: ?>
                <p style="color:var(--text-muted)">La política de datos todavía no está publicada.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
