<?php
// ============================================================
// HEADER PÚBLICO — Selvadigital Ecommerce
// ============================================================
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth_cliente.php';

$cfg      = getShopConfig();
$shopName = htmlspecialchars($cfg['nombre_tienda'] ?? 'Mi Tienda Online');
$currentPage = $currentPage ?? '';
$faviconOk = !empty($cfg['logo_path']) && file_exists(UPLOADS_PATH . '/' . $cfg['logo_path']);
$faviconTypes = ['svg' => 'image/svg+xml', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'];
$faviconType = $faviconOk ? ($faviconTypes[strtolower(pathinfo($cfg['logo_path'], PATHINFO_EXTENSION))] ?? 'image/jpeg') : '';

// ── SEO: título, descripción y URL canónica de cada página ──
// Cada página puede fijar $pageTitle, $metaDescription y $canonicalUrl antes
// de incluir este header; si no, se derivan de la config y de la URL limpia
// (sin ".php", sin "index", sin query string).
$shopNameRaw = $cfg['nombre_tienda'] ?? 'Mi Tienda Online';
$fullTitle = (!empty($pageTitle) && $currentPage !== 'home') ? $pageTitle . ' | ' . $shopNameRaw : $shopNameRaw;
$metaDescription = trim($metaDescription ?? '') ?: trim($cfg['descripcion'] ?? '')
    ?: $shopNameRaw . ': catálogo virtual de productos, programa de puntos y atención al cliente por WhatsApp.';
if (empty($canonicalUrl)) {
    $basePathUrl = rtrim(parse_url(BASE_URL, PHP_URL_PATH) ?? '', '/');
    $reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if ($basePathUrl !== '' && strpos($reqPath, $basePathUrl) === 0) $reqPath = substr($reqPath, strlen($basePathUrl));
    $reqPath = preg_replace('#(/index)?\.php$#', '', $reqPath);
    $canonicalUrl = BASE_URL . ($reqPath === '' ? '/' : $reqPath);
}
$ogData = array_merge([
    'title'       => $fullTitle,
    'description' => $metaDescription,
    'url'         => $canonicalUrl,
    'type'        => 'website',
    'image'       => $faviconOk ? UPLOADS_URL . '/' . $cfg['logo_path'] : '',
], $ogData ?? []);

$navItems = [
    ['home',                 BASE_URL . '/',                     'Inicio'],
    ['nosotros',             BASE_URL . '/nosotros',             'Nosotros'],
    ['catalogo',             BASE_URL . '/catalogo',             'Catálogo'],
];
// Sin sesión, la barra muestra el programa. Con sesión, no hay pestaña de puntos: están en "Mi cuenta".
if (!empty($cfg['puntos_activo']) && !clienteLogueado()) {
    $navItems[] = ['puntos', BASE_URL . '/programa-puntos', 'Programa de puntos'];
}
$navItems[] = ['trabaja-con-nosotros', BASE_URL . '/trabaja-con-nosotros', 'Trabaja con nosotros'];
$navItems[] = ['contacto',             BASE_URL . '/contacto',             'Contacto'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($fullTitle) ?></title>
    <link rel="canonical" href="<?= htmlspecialchars($canonicalUrl) ?>">
    <?php if (!empty($noindex)): ?>
    <meta name="robots" content="noindex, follow">
    <?php endif; ?>
    <?php if ($faviconOk): ?>
    <link rel="icon" type="<?= $faviconType ?>" href="<?= UPLOADS_URL ?>/<?= htmlspecialchars($cfg['logo_path']) ?>">
    <?php endif; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
    <?= brandColorStyleTag($cfg) ?>
    <script>
        window.BASE_URL = "<?= BASE_URL ?>";
        window.MOSTRAR_STOCK = <?= !empty($cfg['mostrar_stock']) ? 'true' : 'false' ?>;
        window.CARRITO_ACTIVO = <?= carritoActivo() ? 'true' : 'false' ?>;
        window.WA_NUMERO = "<?= htmlspecialchars(preg_replace('/\D/', '', $cfg['whatsapp_numero'] ?? ''), ENT_QUOTES) ?>";
    </script>
    <?php if ($ogData['description'] !== ''): ?>
    <meta name="description" content="<?= htmlspecialchars($ogData['description']) ?>">
    <?php endif; ?>
    <meta property="og:site_name"   content="<?= $shopName ?>">
    <meta property="og:locale"      content="es_PE">
    <meta property="og:title"       content="<?= htmlspecialchars($ogData['title']) ?>">
    <meta property="og:description" content="<?= htmlspecialchars($ogData['description']) ?>">
    <meta property="og:url"         content="<?= htmlspecialchars($ogData['url']) ?>">
    <meta property="og:type"        content="<?= htmlspecialchars($ogData['type']) ?>">
    <?php if (!empty($ogData['image'])): ?>
    <meta property="og:image"       content="<?= htmlspecialchars($ogData['image']) ?>">
    <?php endif; ?>
    <?php if ($currentPage === 'home'): ?>
    <script type="application/ld+json"><?= json_encode(array_filter([
        '@context'  => 'https://schema.org',
        '@type'     => 'Organization',
        'name'      => $shopNameRaw,
        'url'       => BASE_URL . '/',
        'logo'      => $ogData['image'] ?: null,
        'email'     => trim($cfg['contacto_email'] ?? '') ?: null,
        'telephone' => trim($cfg['contacto_celular'] ?? '') ?: null,
        'address'   => trim($cfg['portal_direccion'] ?? '') ?: null,
        'sameAs'    => array_column(redesSociales($cfg), 'url') ?: null,
    ]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
    <?php endif; ?>
    <?php $gaId = strtoupper(trim((string) ($cfg['google_analytics_id'] ?? ''))); if (preg_match('/^G-[A-Z0-9]{4,20}$/', $gaId)): ?>
    <!-- Google Analytics 4 (ID en Configuración → Google Analytics) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=<?= htmlspecialchars($gaId) ?>"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag(){ dataLayer.push(arguments); }
        gtag('js', new Date());
        gtag('config', '<?= htmlspecialchars($gaId, ENT_QUOTES) ?>');
    </script>
    <?php endif; ?>
</head>
<body>

<?php if (!empty($cfg['anuncio_activo']) && !empty($cfg['anuncio_texto'])): ?>
<div class="top-announcement-bar"><?= htmlspecialchars($cfg['anuncio_texto']) ?></div>
<?php endif; ?>

<?php if (!empty($_SESSION['flash_toast'])):
    $flash = $_SESSION['flash_toast'];
    unset($_SESSION['flash_toast']); ?>
<script>
window.addEventListener('DOMContentLoaded', () => {
    if (typeof showToast === 'function') {
        showToast(<?= json_encode($flash['msg']) ?>, <?= json_encode($flash['tipo'] ?? '') ?>);
    }
});
</script>
<?php endif; ?>

<header class="site-header">
    <!-- Navegación institucional (arriba): en celulares se desplaza horizontalmente -->
    <nav class="site-subnav" aria-label="Secciones">
        <div class="site-subnav-inner">
            <?php foreach ($navItems as [$page, $href, $label]): ?>
            <a href="<?= $href ?>" class="<?= $currentPage === $page ? 'active' : '' ?>"<?= $currentPage === $page ? ' aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach; ?>
        </div>
    </nav>

    <div class="header-inner">
        <!-- Logo -->
        <a href="<?= BASE_URL ?>/" class="header-logo" aria-label="<?= $shopName ?>">
            <?php if (!empty($cfg['logo_path']) && file_exists(UPLOADS_PATH . '/' . $cfg['logo_path'])): ?>
                <img src="<?= UPLOADS_URL ?>/<?= htmlspecialchars($cfg['logo_path']) ?>" alt="<?= $shopName ?>">
            <?php else: ?>
                <div class="header-logo-icon"><i class="fas fa-store"></i></div>
            <?php endif; ?>
        </a>

        <!-- Categorías -->
        <div class="cat-menu-wrap" id="cat-menu-wrap">
            <button type="button" class="cat-menu-btn" id="cat-toggle" aria-label="Ver categorías">
                <i class="fas fa-bars"></i>
            </button>
            <div class="cat-menu-dropdown" id="cat-dropdown">
                <div class="cat-drawer-head"><span>Todas nuestras categorías</span><button type="button" class="cat-drawer-close" id="cat-close" aria-label="Cerrar">&times;</button></div>
                <div class="cat-drawer-body">
                    <div class="cat-col-cats" id="cat-col-cats">
                        <div class="cat-menu-item" data-cat="all">
                            <i class="fas fa-th"></i> Todos los productos
                        </div>
                    </div>
                    <div class="cat-col-subs" id="cat-col-subs"></div>
                </div>
            </div>
        <div class="cat-menu-overlay" id="cat-overlay"></div>
        </div>

        <!-- Buscador: en la misma fila del logo y los botones -->
        <div class="header-search-wrap">
            <i class="fas fa-search"></i>
            <input type="text" id="header-search-input" placeholder="Buscar producto...">
        </div>

        <!-- Acciones -->
        <div class="header-actions">
            <?php if (clienteLogueado()): ?>
                <?php
                    // Avatar con las iniciales y el primer nombre (sin nombre completo).
                    $partesNombre = preg_split('/\s+/', trim(clienteNombre()), -1, PREG_SPLIT_NO_EMPTY);
                    $iniciales    = strtoupper(mb_substr($partesNombre[0] ?? '', 0, 1, 'UTF-8') . mb_substr($partesNombre[1] ?? '', 0, 1, 'UTF-8'));
                    $primerNombre = mb_convert_case($partesNombre[0] ?? '', MB_CASE_TITLE, 'UTF-8');
                ?>
                <a href="<?= BASE_URL ?>/cuenta/mis-pedidos" class="user-btn">
                    <span class="user-avatar" aria-hidden="true"><?= htmlspecialchars($iniciales !== '' ? $iniciales : 'U') ?></span>
                    <span class="user-btn-label"><?= htmlspecialchars($primerNombre) ?></span>
                </a>
                <a href="<?= BASE_URL ?>/cuenta/puntos" class="user-btn" title="Mis puntos">
                    <i class="fas fa-star"></i>
                </a>
                <a href="<?= BASE_URL ?>/cuenta/logout" class="user-btn" title="Cerrar sesión">
                    <i class="fas fa-sign-out-alt"></i>
                </a>
            <?php else: ?>
                <a href="<?= BASE_URL ?>/cuenta/login" class="user-btn">
                    <i class="fas fa-user"></i> <span class="user-btn-label">Ingresar</span>
                </a>
            <?php endif; ?>

            <?php if (carritoActivo()): ?>
            <a href="<?= BASE_URL ?>/carrito" class="cart-btn" title="Carrito" aria-label="Carrito">
                <i class="fas fa-shopping-cart"></i>
                <span class="cart-badge" id="cart-badge">0</span>
            </a>
            <?php endif; ?>
        </div>
    </div>

</header>

<?php if (!empty($_SESSION['bienvenida_fid'])):
    $bf = $_SESSION['bienvenida_fid'];
    unset($_SESSION['bienvenida_fid']); ?>
<div class="bienvenida-fid" role="status">
    <div class="bienvenida-fid-txt">
        <?php if ($bf['puntos'] > 0): ?>
        <strong>¡Bienvenido al Club WIN TAC!</strong>
        Tu código de cliente es <strong><?= htmlspecialchars($bf['codigo']) ?></strong>
        y ganaste <strong><?= number_format($bf['puntos']) ?> puntos</strong> de bienvenida.
        <?php else: ?>
        <strong>Respuesta vacía del programa:</strong>
        no se asignaron puntos de bienvenida. Tu código de cliente es <strong><?= htmlspecialchars($bf['codigo']) ?></strong>.
        <?php endif; ?>
    </div>
    <button type="button" class="bienvenida-fid-cerrar" aria-label="Cerrar" onclick="this.parentElement.remove()">&times;</button>
</div>
<?php endif; ?>

<script>
(function() {
    // ── Menú de categorías (compartido en todas las páginas) ──
    const catWrap     = document.getElementById('cat-menu-wrap');
    const catToggle   = document.getElementById('cat-toggle');
    const catDropdown = document.getElementById('cat-dropdown');

    // El botón se abre y cierra con el clic (no con el cursor).
    catToggle.addEventListener('click', (e) => {
        e.stopPropagation();
        catWrap.classList.toggle('open');
    });
    // En computadora (con mouse) las subcategorías se ven al pasar el cursor.
    const hoverOk = window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    document.addEventListener('click', (e) => {
        if (!catWrap.contains(e.target)) catWrap.classList.remove('open');
    });
    // Cerrar el panel: con la X, tocando el fondo oscuro o con la tecla Escape.
    document.getElementById('cat-close').addEventListener('click', (e) => {
        e.stopPropagation();
        catWrap.classList.remove('open');
    });
    document.getElementById('cat-overlay').addEventListener('click', () => catWrap.classList.remove('open'));
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') catWrap.classList.remove('open');
    });

    function irACategoria(id, nombre, el) {
        // Si estamos en catalogo.php, filtrarCategoriaInicio() ya está definida y filtra sin recargar.
        if (typeof window.filtrarCategoriaInicio === 'function') {
            window.filtrarCategoriaInicio(id, nombre, el);
        } else {
            window.location.href = window.BASE_URL + '/catalogo?categoria=' + encodeURIComponent(id);
        }
        catWrap.classList.remove('open');
    }

    const catCols = document.getElementById('cat-col-cats');
    const catSubs = document.getElementById('cat-col-subs');
    let categoriasData = [];
    const escapar = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const esMovil = () => window.matchMedia('(max-width: 640px)').matches;

    // Enlaces de una categoría: "Ver todo" y uno por cada subcategoría con productos.
    function subcategoriasHTML(cat) {
        const base = window.BASE_URL + '/catalogo?categoria=' + encodeURIComponent(cat.id);
        const enlaces = cat.subcategorias.map(s =>
            `<a class="cat-sub-link" href="${base}&subcategoria=${encodeURIComponent(s.id)}">${escapar(s.nombre)}</a>`).join('');
        return `<a class="cat-sub-link cat-sub-todo" href="${base}"><i class="fas fa-arrow-right"></i> Ver todo</a>${enlaces}`;
    }

    // Escritorio: columna de la derecha. Móvil: lista debajo de la categoría elegida.
    function mostrarSubcategorias(item, cat) {
        catCols.querySelectorAll('.cat-menu-item').forEach(i => i.classList.remove('active'));
        catCols.querySelectorAll('.cat-sub-inline').forEach(n => n.remove());
        item.classList.add('active');
        if (esMovil()) {
            const bloque = document.createElement('div');
            bloque.className = 'cat-sub-inline';
            bloque.innerHTML = subcategoriasHTML(cat);
            item.after(bloque);
        } else {
            catSubs.innerHTML = `<div class="cat-sub-titulo">${escapar(cat.nombre)}</div>` + subcategoriasHTML(cat);
            catSubs.classList.add('visible');
            catDropdown.classList.add('con-subs');
        }
    }

    // Ocultar la columna de subcategorías (categoría sin subcategorías al pasar el cursor).
    function ocultarSubcategorias() {
        catCols.querySelectorAll('.cat-menu-item').forEach(i => i.classList.remove('active'));
        catSubs.classList.remove('visible');
        catSubs.innerHTML = '';
        catDropdown.classList.remove('con-subs');
    }

    // Computadora: al pasar el cursor por una categoría se muestran sus subcategorías.
    catCols.addEventListener('mouseover', (e) => {
        if (!hoverOk) return;
        const item = e.target.closest('.cat-menu-item');
        if (!item || item.classList.contains('active')) return;
        const cat = categoriasData.find(c => String(c.id) === item.dataset.cat);
        if (cat && cat.subcategorias.length) mostrarSubcategorias(item, cat);
        else ocultarSubcategorias();
    });

    // Clic: en computadora lleva a la categoría; en móvil despliega sus subcategorías debajo.
    catCols.addEventListener('click', (e) => {
        const item = e.target.closest('.cat-menu-item');
        if (!item) return;
        const cat = categoriasData.find(c => String(c.id) === item.dataset.cat);
        if (!cat || !cat.subcategorias.length || hoverOk) {
            irACategoria(item.dataset.cat, item.textContent.trim(), item);
            return;
        }
        mostrarSubcategorias(item, cat);
    });

    fetch(window.BASE_URL + '/api/index.php?action=categorias')
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;
            categoriasData = data.data;
            categoriasData.forEach(cat => {
                const item = document.createElement('div');
                item.className = 'cat-menu-item';
                item.dataset.cat = cat.id;
                const flecha = cat.subcategorias.length ? '<i class="fas fa-chevron-right cat-chevron"></i>' : '';
                item.innerHTML = `<i class="fas fa-tag"></i> <span class="cat-nombre">${escapar(cat.nombre)}</span> ${flecha}`;
                catCols.appendChild(item);
            });
            document.dispatchEvent(new CustomEvent('categoriasListas'));
        })
        .catch(() => {});

    // ── Buscador (compartido en todas las páginas) ──
    const searchInput = document.getElementById('header-search-input');
    let searchTimeout;

    searchInput.addEventListener('input', () => {
        if (typeof window.filtrarBusquedaInicio !== 'function') return;
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(() => window.filtrarBusquedaInicio(searchInput.value), 250);
    });
    searchInput.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        if (typeof window.filtrarBusquedaInicio !== 'function') {
            window.location.href = window.BASE_URL + '/catalogo?q=' + encodeURIComponent(searchInput.value);
        }
    });
})();
</script>
<script src="<?= BASE_URL ?>/assets/js/carrito.js?v=<?= filemtime(__DIR__ . '/../assets/js/carrito.js') ?>"></script>
