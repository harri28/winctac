<?php
// Las categorías viven ahora en la pestaña "Categorías" de Productos.
// Esta URL se conserva para los enlaces antiguos.
require_once __DIR__ . '/../config/app.php';
header('Location: ' . BASE_URL . '/admin/productos.php?tab=categorias');
exit;
