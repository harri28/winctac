<?php
// ============================================================
// CONFIGURACIÓN GLOBAL DE LA APLICACIÓN
// ============================================================

// Polyfill para PHP 7.4 (prod corre 7.4; dev local corre 8+).
// Nativo en 8.0+, así que el function_exists lo salta.
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443'),
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfTokenValido(?string $token): bool {
    return is_string($token) && isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

require_once __DIR__ . '/database.php';

$scheme = 'http';
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    $scheme = 'https';
} elseif (!empty($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] === '443') {
    $scheme = 'https';
}
$host = strtolower($_SERVER['HTTP_HOST'] ?? 'localhost');
$host = preg_replace('/:\d+$/', '', $host); // quita el puerto, si viene (ej. localhost:8080)
if (in_array($host, ['127.0.0.1', '::1'], true)) {
    $host = 'localhost';
}
// Multi-tenant: cada tienda vive en su propio dominio en la raíz (sin
// subcarpeta), salvo el entorno local XAMPP que sigue sirviéndose bajo
// /ecomerce. No depende de una variable de entorno fija por proceso —
// eso rompería en un pool de PHP-FPM compartido entre varias tiendas
// (cada una necesita su propia URL base, resuelta de su propio Host).
$basePath = ($host === 'localhost') ? '/ecomerce' : '';
$baseUrl = getenv('ECOMMERCE_BASE_URL');
if ($baseUrl === false) {
    $baseUrl = $scheme . '://' . $host . $basePath;
}

define('BASE_URL', $baseUrl);
define('BASE_PATH', realpath(__DIR__ . '/..'));
define('UPLOADS_PATH', BASE_PATH . '/uploads');
define('UPLOADS_URL', BASE_URL . '/uploads');

// ── Multi-tenant: resuelve a qué tienda pertenece este hostname ──
// Si la tabla `tiendas` todavía no existe (antes de correr database/migrar.php
// en esta instalación), cae a la tienda 1 sin romper el sitio; una vez migrado,
// un hostname no registrado en `tiendas` falla cerrado (404) en vez de asumir
// la tienda 1, para no filtrar el storefront de un tenant real por error de DNS.
try {
    $tiendaStmt = getDB()->prepare('SELECT id FROM tiendas WHERE hostname = ? AND activo = TRUE');
    $tiendaStmt->execute([$host]);
    $tiendaId = $tiendaStmt->fetchColumn();
    if ($tiendaId === false) {
        http_response_code(404);
        exit('Tienda no encontrada.');
    }
    define('TIENDA_ID', (int) $tiendaId);
} catch (PDOException $e) {
    define('TIENDA_ID', 1);
}

// ── URLs amigables (SEO) ──
// Las páginas públicas se enlazan sin ".php" (/nosotros, /catalogo) y los
// productos como /producto/{id}/{slug}; el .htaccess (Apache local) y el
// server block de nginx (producción) las reescriben al .php real.
function slugify(string $texto): string {
    $texto = mb_strtolower(trim($texto), 'UTF-8');
    $texto = strtr($texto, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
    $texto = preg_replace('/[^a-z0-9]+/', '-', $texto);
    return trim($texto, '-');
}

function urlProducto(int $id, string $nombre = ''): string {
    $slug = slugify($nombre);
    return BASE_URL . '/producto/' . $id . ($slug !== '' ? '/' . $slug : '');
}

// Enlace wa.me con el número de Configuración → WhatsApp ('' si no hay número).
// El número se guarda sin +51, así que se antepone el código de Perú cuando
// tiene 9 dígitos.
function whatsappUrl(array $cfg, string $mensaje = ''): string {
    $num = preg_replace('/\D/', '', $cfg['whatsapp_numero'] ?? '');
    if ($num === '') return '';
    if (strlen($num) === 9) $num = '51' . $num;
    return 'https://wa.me/' . $num . ($mensaje !== '' ? '?text=' . rawurlencode($mensaje) : '');
}

// Redes sociales configuradas en Configuración → Redes sociales, en el orden
// en que se muestran (solo las que tienen URL).
function redesSociales(array $cfg): array {
    $redes = [
        'facebook'  => ['Facebook',  'fa-facebook-f'],
        'instagram' => ['Instagram', 'fa-instagram'],
        'tiktok'    => ['TikTok',    'fa-tiktok'],
        'youtube'   => ['YouTube',   'fa-youtube'],
        'linkedin'  => ['LinkedIn',  'fa-linkedin-in'],
    ];
    $out = [];
    foreach ($redes as $key => [$label, $icon]) {
        $url = trim($cfg['red_' . $key] ?? '');
        if ($url !== '' && preg_match('#^https?://#i', $url)) {
            $out[] = ['label' => $label, 'icon' => $icon, 'url' => $url];
        }
    }
    return $out;
}

// Helpers de formato
function formatMoney(float $amount): string {
    return 'S/ ' . number_format($amount, 2);
}

// ── Texto enriquecido simple (Portal Web: Visión/Misión/¿Quiénes somos?) ──
// El editor solo ofrece negrita/cursiva/alineación, así que el HTML que puede
// llegar está muy acotado — se sanea a una lista blanca de etiquetas y solo
// se conserva un style de alineación de texto; todo lo demás se descarta.
function sanitizarRichText(string $html): string {
    $html = strip_tags($html, '<b><strong><i><em><div><span><br><p>');
    $html = preg_replace_callback('/<(b|strong|i|em|div|span|p)\b([^>]*)>/i', function ($m) {
        $style = '';
        if (preg_match('/style\s*=\s*"([^"]*)"/i', $m[2], $sm)
            && preg_match('/text-align\s*:\s*(left|right|center|justify)/i', $sm[1], $am)) {
            $style = ' style="text-align:' . strtolower($am[1]) . '"';
        }
        return '<' . strtolower($m[1]) . $style . '>';
    }, $html);
    // El HTML que produce el editor nunca trae saltos de línea crudos (usa
    // <div>/<br>) — si aparece alguno (p.ej. al pegar texto), se limpia aquí
    // para que renderRichText() pueda seguir usando "\n" como señal 100%
    // confiable de "esto es texto heredado, no pasó por el editor".
    return str_replace(["\r\n", "\r", "\n"], '', $html);
}

// Contenido guardado antes de este editor es texto plano con saltos de línea
// crudos ("\n") — sanitizarRichText() garantiza que lo nuevo jamás los deja,
// así que ese es el indicador confiable de "texto heredado" y no la sola
// ausencia de etiquetas (un texto nuevo sin saltos de línea tampoco tiene
// ninguna). Lo heredado se escapa y sus saltos de línea se convierten en
// <br> sin dejar el "\n" original (para que, si se vuelve a guardar sin
// cambios, ya se detecte como HTML y no se re-escape); lo nuevo ya viene
// saneado por sanitizarRichText() y se imprime tal cual.
function renderRichText(?string $val): string {
    $val = $val ?? '';
    if (strpos($val, "\n") === false) return $val;
    return str_replace(["\r\n", "\r", "\n"], '<br>', htmlspecialchars($val));
}

function generarCodigoPedido(): string {
    return 'SD-' . date('Ymd') . '-' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
}

function generarCodigoPedidoUnico(PDO $pdo): string {
    do {
        $codigo = 'SD-' . date('Ymd') . '-' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
        $exists = $pdo->prepare('SELECT 1 FROM pedidos WHERE codigo = ?');
        $exists->execute([$codigo]);
    } while ($exists->fetch());
    return $codigo;
}

// Aclara (percent > 0) u oscurece (percent < 0) un color hex, mezclándolo
// hacia blanco/negro — usado para derivar --primary-dark/-light/-bg del
// color de marca que cada tienda elige en Configuración.
function shadeColor(string $hex, float $percent): string {
    $hex = ltrim($hex, '#');
    if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) return '#dc2626';
    $rgb = [];
    for ($i = 0; $i < 3; $i++) {
        $c = hexdec(substr($hex, $i * 2, 2));
        $c = $percent >= 0 ? $c + (255 - $c) * $percent : $c + $c * $percent;
        $rgb[] = str_pad(dechex((int) round(max(0, min(255, $c)))), 2, '0', STR_PAD_LEFT);
    }
    return '#' . implode('', $rgb);
}

// Bloque <style> que sobreescribe el color de marca de style.css para esta
// tienda — se imprime después del <link> a style.css en cada <head>.
function brandColorStyleTag(array $cfg): string {
    $base = $cfg['color_primary'] ?? '#dc2626';
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $base)) $base = '#dc2626';
    $dark  = shadeColor($base, -0.2);
    $light = shadeColor($base, 0.15);
    $bg    = shadeColor($base, 0.94);
    return "<style>:root{--primary:$base;--primary-dark:$dark;--primary-light:$light;--primary-bg:$bg;}</style>";
}

// Modo tienda: cuando carrito_activo = FALSE, es sitio catálogo (sin compra online),
// cada producto muestra botón "Consultar por WhatsApp" en vez de "Agregar al carrito";
// carrito/checkout/confirmación redirigen al home; api/crear_pedido responde 403.
function carritoActivo(): bool {
    $cfg = getShopConfig();
    return !array_key_exists('carrito_activo', $cfg) || !empty($cfg['carrito_activo']);
}

// URL de WhatsApp con mensaje precargado consultando por un producto.
// Si no hay número configurado, se abre wa.me sin destino (prompt del contacto).
function waLinkProducto(string $nombre, ?string $url = null): string {
    $cfg   = getShopConfig();
    $num   = preg_replace('/\D/', '', $cfg['whatsapp_numero'] ?? '');
    $texto = 'Hola, me interesa consultar por el producto: ' . $nombre;
    if ($url) $texto .= "\n" . $url;
    return 'https://wa.me/' . $num . '?text=' . rawurlencode($texto);
}

// Flash toast: mensaje efímero que se muestra una sola vez en la próxima página
// (lo lee includes/header.php y lo pinta como toast). Útil para redirects.
function setFlashToast(string $mensaje, string $tipo = ''): void {
    $_SESSION['flash_toast'] = ['msg' => $mensaje, 'tipo' => $tipo];
}

// Config de la tienda cacheada
function getShopConfig(): array {
    static $cfg = null;
    if ($cfg === null) {
        try {
            $stmt = getDB()->prepare('SELECT * FROM config WHERE id = ?');
            $stmt->execute([TIENDA_ID]);
            $cfg = $stmt->fetch() ?: [];
        } catch (Exception $e) {
            $cfg = [];
        }
    }
    return $cfg;
}
