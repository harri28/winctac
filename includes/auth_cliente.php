<?php
// ============================================================
// AUTH — Sesión de cliente
// ============================================================

// La cuenta existe y está activa (una anonimizada o desactivada queda inactiva).
// Se consulta una vez por petición; $refrescar fuerza la consulta (pruebas).
function clienteCuentaActiva(int $clienteId, bool $refrescar = false): bool {
    static $cache = [];
    if ($clienteId <= 0) return false;
    if ($refrescar || !array_key_exists($clienteId, $cache)) {
        $st = getDB()->prepare('SELECT activo FROM clientes WHERE id = ?');
        $st->execute([$clienteId]);
        $cache[$clienteId] = $st->fetchColumn() === true;
    }
    return $cache[$clienteId];
}

// Sesión de cliente vigente. Si la cuenta ya no existe o está inactiva, cierra la
// sesión: todo lo que consulta clienteLogueado() (cuenta/*, api, checkout) la
// trata como no logueada.
function clienteLogueado(bool $refrescar = false): bool {
    if (empty($_SESSION['cliente_id'])) return false;
    if (!clienteCuentaActiva((int) $_SESSION['cliente_id'], $refrescar)) {
        logoutCliente();
        return false;
    }
    // Presencia: última actividad del cliente, como máximo una escritura por minuto.
    if (time() - (int) ($_SESSION['ult_actividad'] ?? 0) > 60) {
        $_SESSION['ult_actividad'] = time();
        try {
            getDB()->prepare('UPDATE clientes SET ultimo_actividad = NOW() WHERE id = ?')->execute([(int) $_SESSION['cliente_id']]);
        } catch (PDOException $e) {
            error_log('[auth] no se pudo registrar la actividad: ' . $e->getMessage());
        }
    }
    return true;
}

function clienteId(): int {
    return (int)($_SESSION['cliente_id'] ?? 0);
}

function clienteNombre(): string {
    return $_SESSION['cliente_nombre'] ?? '';
}

function requireClienteAuth(): void {
    if (!clienteLogueado()) {
        $redirect = urlencode($_SERVER['REQUEST_URI']);
        header('Location: ' . BASE_URL . '/cuenta/login?redirect=' . $redirect);
        exit;
    }
}

// Destino seguro para ?redirect= tras login/registro: solo URLs de la propia
// tienda (absolutas bajo BASE_URL o rutas locales "/..."), nunca otro dominio.
function redirectInterno(?string $url): string {
    $url = (string) $url;
    if ($url !== '' && (strpos($url, BASE_URL . '/') === 0
        || ($url[0] === '/' && !preg_match('#^/[/\\\\]#', $url)))) {
        return $url;
    }
    // Sin destino explícito, después de ingresar o registrarse se va al catálogo.
    return BASE_URL . '/catalogo';
}

function loginCliente(array $cliente): void {
    $_SESSION['cliente_id']     = $cliente['id'];
    $_SESSION['cliente_nombre'] = $cliente['nombre'];
    $_SESSION['cliente_email']  = $cliente['email'];
    // Frecuencia de ingreso (para el detalle del cliente en el admin). Si falla, no impide entrar.
    try {
        getDB()->prepare('UPDATE clientes SET ingresos = ingresos + 1, ultimo_ingreso = NOW(), ultimo_actividad = NOW() WHERE id = ?')
            ->execute([$cliente['id']]);
        $_SESSION['ult_actividad'] = time();
    } catch (PDOException $e) {
        error_log('[auth] no se pudo registrar el ingreso: ' . $e->getMessage());
    }
}

function logoutCliente(): void {
    unset($_SESSION['cliente_id'], $_SESSION['cliente_nombre'], $_SESSION['cliente_email']);
}
