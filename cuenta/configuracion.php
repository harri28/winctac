<?php
// Configuración de la cuenta: información personal, correo y acceso a cambiar la contraseña.
// Solo lectura por ahora: los datos del programa de puntos los administra el ERP.
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth_cliente.php';
require_once __DIR__ . '/../config/database.php';

requireClienteAuth();

$pdo = getDB();
$st = $pdo->prepare('SELECT nombre, apellidos, apellido_paterno, apellido_materno, dni, email, celular, direccion, distrito, ciudad, codigo_erp FROM clientes WHERE id = ?');
$st->execute([clienteId()]);
$c = $st->fetch() ?: [];

$apellidos = trim(($c['apellido_paterno'] ?? '') . ' ' . ($c['apellido_materno'] ?? ''));
if ($apellidos === '') $apellidos = (string) ($c['apellidos'] ?? '');

$filas = [
    'Nombre'            => $c['nombre'] ?? '',
    'Apellidos'         => $apellidos,
    'DNI'               => $c['dni'] ?? '',
    'Código de cliente' => $c['codigo_erp'] ?? '',
    'Correo'            => $c['email'] ?? '',
    'Celular'           => $c['celular'] ?? '',
    'Dirección'         => $c['direccion'] ?? '',
    'Distrito'          => $c['distrito'] ?? '',
    'Ciudad'            => $c['ciudad'] ?? '',
];

$pageTitle   = 'Configuración';
$currentPage = 'cuenta';
$cuentaActiva = 'configuracion';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-wrapper">
    <div class="container">
        <div class="cuenta-layout">
            <?php require __DIR__ . '/../includes/cuenta_sidebar.php'; ?>
            <div class="cuenta-main">
                <h2 class="section-title" style="margin-bottom:20px"><i class="fas fa-gear"></i> Configuración</h2>

                <div class="card" style="margin-bottom:20px">
                    <div class="card-title"><i class="fas fa-id-card"></i> Información personal</div>
                    <div class="cuenta-datos">
                        <?php foreach ($filas as $etiqueta => $valor): ?>
                        <div class="cuenta-dato">
                            <div class="cuenta-dato-etiqueta"><?= htmlspecialchars($etiqueta) ?></div>
                            <div class="cuenta-dato-valor"><?= $valor !== '' ? htmlspecialchars((string) $valor) : '—' ?></div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="card">
                    <div class="card-title"><i class="fas fa-key"></i> Seguridad</div>
                    <p style="font-size:.9rem;color:var(--text-muted);margin-bottom:14px">
                        Para cambiar tu contraseña necesitas tu contraseña actual.
                    </p>
                    <a href="<?= BASE_URL ?>/cuenta/cambiar-contrasena" class="btn btn-primary"><i class="fas fa-key"></i> Cambiar contraseña</a>
                    <a href="<?= BASE_URL ?>/cuenta/cambiar-correo" class="btn btn-secondary" style="margin-left:8px"><i class="fas fa-envelope"></i> Cambiar correo</a>
                    <a href="<?= BASE_URL ?>/cuenta/cambiar-celular" class="btn btn-secondary" style="margin-left:8px"><i class="fas fa-mobile-screen"></i> Cambiar celular</a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
