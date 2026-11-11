<?php
// ============================================================
// Roles del panel (admin / cajero). Se carga desde header.php y desde las
// páginas que validan la sesión por su cuenta (api.php, reportes.php, …).
// ============================================================

// Páginas ($adminPage) que puede abrir un cajero. Cualquier otra lo redirige.
const CAJERO_PAGINAS = ['validar_cliente'];

// Rol del admin de la sesión (cacheado en la sesión). Sin sesión → ''.
function adminRol(): string {
    if (empty($_SESSION['admin_id'])) return '';
    static $cache = [];
    $id = (int) $_SESSION['admin_id'];
    if (!isset($cache[$id])) {
        $st = getDB()->prepare('SELECT rol FROM admin_usuarios WHERE id = ? AND tienda_id = ? AND activo = TRUE');
        $st->execute([$id, TIENDA_ID]);
        $cache[$id] = (string) ($st->fetchColumn() ?: '');
    }
    return $cache[$id];
}

// 403 si el rol de la sesión no está en $roles.
function requireRol(array $roles): void {
    if (in_array(adminRol(), $roles, true)) return;
    http_response_code(403);
    exit('No tienes permiso para acceder a esta sección.');
}

// Un cajero solo puede abrir las páginas de CAJERO_PAGINAS: redirige al resto.
function restringirCajero(string $adminPage): void {
    if (adminRol() !== 'cajero' || in_array($adminPage, CAJERO_PAGINAS, true)) return;
    header('Location: ' . BASE_URL . '/admin/validar-cliente.php');
    exit;
}

// Para endpoints/páginas sin header.php: exige sesión de un admin con rol 'admin'.
// $json = true responde en JSON; si no, texto plano.
function requireAdminSoloRol(bool $json = false): void {
    if (adminRol() === 'admin') return;
    http_response_code(403);
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'No tienes permiso para esta acción.']);
        exit;
    }
    exit('No tienes permiso para acceder a esta sección.');
}
