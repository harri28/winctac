<?php
// Banco de pruebas: crea la BD selvadigital_test desde cero. NUNCA toca selvadigital.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo CLI'); }

$raiz = dirname(__DIR__);
chdir($raiz);

// env.local.php primero: el require_once de database.php pasa a ser no-op,
// así getDB() ve DB_NAME=selvadigital_test.
if (file_exists($raiz . '/config/env.local.php')) require_once $raiz . '/config/env.local.php';
putenv('DB_NAME=selvadigital_test');

$h = getenv('DB_HOST'); $p = getenv('DB_PORT'); $u = getenv('DB_USER'); $w = getenv('DB_PASS');
$admin = new PDO("pgsql:host=$h;port=$p;dbname=postgres", $u, $w, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec('DROP DATABASE IF EXISTS selvadigital_test WITH (FORCE)');
$admin->exec('CREATE DATABASE selvadigital_test');
$admin = null;

$_SERVER['HTTP_HOST'] = 'localhost';
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
require_once $raiz . '/config/app.php';

// Salvaguarda: nunca ejecutar operaciones destructivas fuera de la BD de pruebas.
if (getDB()->query('SELECT current_database()')->fetchColumn() !== 'selvadigital_test') {
    fwrite(STDERR, "ABORTADO: las pruebas no estan conectadas a selvadigital_test" . PHP_EOL);
    exit(1);
}

getDB()->exec(file_get_contents($raiz . '/database/schema.sql'));
ob_start();
include $raiz . '/database/migrar.php';
ob_end_clean();

foreach (['puntos', 'erp_sync', 'identidad', 'crm'] as $inc) {
    if (file_exists("$raiz/includes/$inc.php")) require_once "$raiz/includes/$inc.php";
}

$GLOBALS['__tests'] = [];

function test(string $nombre, callable $fn): void {
    $GLOBALS['__tests'][] = [$nombre, $fn];
}
function assertSame($esperado, $actual, string $msg = ''): void {
    if ($esperado !== $actual) {
        throw new RuntimeException(($msg !== '' ? "$msg: " : '') . 'esperado ' . var_export($esperado, true) . ', obtenido ' . var_export($actual, true));
    }
}
function assertTrue(bool $c, string $msg = ''): void {
    if (!$c) throw new RuntimeException($msg !== '' ? $msg : 'se esperaba true');
}
// Pasa si fn lanza una excepción cuyo SQLSTATE o mensaje contiene $sqlstateOMensaje.
function assertThrows(callable $fn, string $sqlstateOMensaje): void {
    try {
        $fn();
    } catch (Throwable $e) {
        $texto = $e->getMessage() . ' ' . ($e instanceof PDOException ? (string) $e->getCode() : '');
        if (stripos($texto, $sqlstateOMensaje) !== false) return;
        throw new RuntimeException("se lanzó otra excepción: {$e->getMessage()} (esperaba '$sqlstateOMensaje')");
    }
    throw new RuntimeException("no se lanzó excepción (esperaba '$sqlstateOMensaje')");
}
function limpiarBD(): void {
    $pdo = getDB();
    if ($pdo->query('SELECT current_database()')->fetchColumn() !== 'selvadigital_test') {
        throw new RuntimeException('limpiarBD: la conexion no es selvadigital_test, abortado');
    }
    $existentes = [];
    foreach (['clientes', 'puntos_movimientos', 'puntos_cupones', 'compras_tienda', 'crm_cargas', 'crm_clientes', 'crm_saldos', 'auditoria_eventos'] as $t) {
        if ($pdo->query("SELECT to_regclass('public.$t')")->fetchColumn()) $existentes[] = $t;
    }
    if ($existentes) $pdo->exec('TRUNCATE ' . implode(', ', $existentes) . ' RESTART IDENTITY CASCADE');
    $pdo->exec('UPDATE config SET puntos_activo = TRUE, puntos_por_sol = 1 WHERE id = 1');
    if ($pdo->query("SELECT 1 FROM information_schema.columns WHERE table_name='config' AND column_name='fuente_compras_tienda'")->fetchColumn()) {
        $pdo->exec("UPDATE config SET fuente_compras_tienda = 'manual' WHERE id = 1");
    }
}
function crearAdmin(string $rol = 'admin'): int {
    $pdo = getDB();
    $tieneRol = (bool) $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_name='admin_usuarios' AND column_name='rol'")->fetchColumn();
    $email = 'admin' . bin2hex(random_bytes(4)) . '@test.local';
    $hash = password_hash('x', PASSWORD_DEFAULT);
    if ($tieneRol) {
        $st = $pdo->prepare("INSERT INTO admin_usuarios (tienda_id, nombre, email, password_hash, rol) VALUES (1, 'Admin Test', ?, ?, ?) RETURNING id");
        $st->execute([$email, $hash, $rol]);
    } else {
        $st = $pdo->prepare("INSERT INTO admin_usuarios (tienda_id, nombre, email, password_hash) VALUES (1, 'Admin Test', ?, ?) RETURNING id");
        $st->execute([$email, $hash]);
    }
    return (int) $st->fetchColumn();
}
