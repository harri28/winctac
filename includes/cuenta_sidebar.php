<?php
// Barra de módulos de la cuenta del cliente. $cuentaActiva indica la sección abierta:
// 'pedidos', 'puntos' o 'configuracion'. Solo para clientes con sesión.
$cuentaActiva = $cuentaActiva ?? '';
$modulosCuenta = [
    ['clave' => 'pedidos',       'href' => BASE_URL . '/cuenta/mis-pedidos', 'icono' => 'fa-list',     'texto' => 'Mis pedidos'],
    ['clave' => 'puntos',        'href' => BASE_URL . '/cuenta/puntos',      'icono' => 'fa-star',     'texto' => 'Mis puntos'],
    ['clave' => 'configuracion', 'href' => BASE_URL . '/cuenta/configuracion', 'icono' => 'fa-gear',   'texto' => 'Configuración'],
];
?>
<aside class="cuenta-sidebar" aria-label="Módulos de mi cuenta">
    <div class="cuenta-sidebar-titulo">Mi cuenta</div>
    <nav class="cuenta-sidebar-nav">
        <?php foreach ($modulosCuenta as $m): ?>
        <a href="<?= $m['href'] ?>" class="<?= $cuentaActiva === $m['clave'] ? 'active' : '' ?>"<?= $cuentaActiva === $m['clave'] ? ' aria-current="page"' : '' ?>>
            <i class="fas <?= $m['icono'] ?>"></i> <?= $m['texto'] ?>
        </a>
        <?php endforeach; ?>
        <a href="<?= BASE_URL ?>/cuenta/logout" class="cuenta-sidebar-salir">
            <i class="fas fa-right-from-bracket"></i> Salir
        </a>
    </nav>
</aside>
