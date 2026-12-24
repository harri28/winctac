<?php
// Cambio del número de celular de la cuenta de la TIENDA. No se llama al ERP.
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth_cliente.php';
require_once __DIR__ . '/../config/database.php';

requireClienteAuth();

$pdo   = getDB();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nuevo = preg_replace('/[\s.\-()]+/', '', (string) ($_POST['celular'] ?? ''));

    if (!csrfTokenValido($_POST['csrf_token'] ?? null)) {
        $error = 'La solicitud no es válida. Recarga la página e intenta de nuevo.';
    } elseif (!preg_match('/^9\d{8}$/', $nuevo)) {
        $error = 'Ingresa un celular válido de 9 dígitos que empiece con 9.';
    } else {
        $pdo->prepare('UPDATE clientes SET celular = ? WHERE id = ?')->execute([$nuevo, clienteId()]);
        setFlashToast('Tu número de celular se cambió correctamente.', 'info');
        header('Location: ' . BASE_URL . '/cuenta/configuracion');
        exit;
    }
}

// Celular actual, para mostrarlo como referencia
$stCel = $pdo->prepare('SELECT celular FROM clientes WHERE id = ?');
$stCel->execute([clienteId()]);
$celularActual = (string) ($stCel->fetchColumn() ?: '');

$pageTitle    = 'Cambiar celular';
$currentPage  = 'cuenta';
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
                <div class="auth-title"><i class="fas fa-mobile-screen" style="color:var(--primary)"></i> Cambiar celular</div>
                <div class="auth-sub">Ingresa tu nuevo número de celular</div>

                <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <form method="POST" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <div class="form-group">
                        <label class="form-label">Celular actual</label>
                        <div style="padding:10px 0;font-weight:600"><?= $celularActual !== '' ? htmlspecialchars($celularActual) : '—' ?></div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Nuevo celular <span style="color:var(--danger)">*</span></label>
                        <input type="text" name="celular" class="form-control" inputmode="numeric" maxlength="9" pattern="9[0-9]{8}"
                               title="Celular de 9 dígitos que empiece con 9" placeholder="" required
                               oninput="this.value = this.value.replace(/\D/g, '').slice(0, 9)">
                        <div class="form-hint">9 dígitos, empieza con 9.</div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-full btn-lg" style="margin-top:8px">
                        <i class="fas fa-save"></i> Guardar celular
                    </button>
                </form>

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
