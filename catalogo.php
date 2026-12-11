<?php
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/catalogo_publico.php';

// SEO por categoría: cada categoría tiene su propio título, descripción y URL canónica.
// Las búsquedas (?q=) no se indexan.
$shopNombre = getShopConfig()['nombre_tienda'] ?? 'Mi Tienda Online';
$catSel     = (string) ($_GET['categoria'] ?? '');
$catNombre  = '';
if ($catSel !== '' && $catSel !== 'all' && ctype_digit($catSel)) {
    $cs = getDB()->prepare('SELECT nombre FROM categorias WHERE id = ? AND tienda_id = ? AND activo = TRUE');
    $cs->execute([(int) $catSel, TIENDA_ID]);
    $catNombre = (string) $cs->fetchColumn();
}
$pageTitle = $catNombre !== '' ? 'Productos de ' . $catNombre : 'Catálogo';
$metaDescription = $catNombre !== ''
    ? 'Productos de ' . $catNombre . ' en ' . $shopNombre . ': precios y disponibilidad.'
    : 'Catálogo virtual de ' . $shopNombre . ': productos organizados por categoría, con precios y fotografías.';
$pagina   = max(1, (int) ($_GET['page'] ?? 1));
$busqueda = trim((string) ($_GET['q'] ?? ''));
$catUrl   = $catNombre !== '' ? (string) (int) $catSel : '';

// Subcategoría (solo si pertenece a la categoría elegida y está activa).
$subUrl    = '';
$subNombre = '';
$subSel    = (string) ($_GET['subcategoria'] ?? '');
if ($subSel !== '' && ctype_digit($subSel) && $catUrl !== '') {
    $ss = getDB()->prepare('SELECT nombre FROM subcategorias WHERE id = ? AND categoria_id = ? AND tienda_id = ? AND activo = TRUE');
    $ss->execute([(int) $subSel, (int) $catUrl, TIENDA_ID]);
    $subNombre = (string) $ss->fetchColumn();
    if ($subNombre !== '') {
        $subUrl = (string) (int) $subSel;
        $pageTitle = $subNombre . ' | ' . $catNombre;
        $metaDescription = 'Productos de ' . $subNombre . ' (' . $catNombre . ') en ' . $shopNombre . ': precios y disponibilidad.';
    }
}
// Cada página tiene su propia canónica (categoría y página); las búsquedas no se indexan.
$canonicalUrl = catalogoUrlPagina($pagina, $catUrl, '', $subUrl);
$noindex      = $busqueda !== '';

// Página del catálogo renderizada en el servidor (los buscadores ven productos,
// enlaces y paginación sin ejecutar JavaScript). El JavaScript la vuelve a dibujar al cargar.
$consultarPagina = function (int $pag) use ($catUrl, $subUrl, $busqueda): array {
    $r = obtenerCatalogoPaginado(getDB(), [
        'page' => $pag, 'per_page' => 48, 'sort' => 'nombre', 'categoria_id' => $catUrl,
        'subcategoria_id' => $subUrl, 'q' => $busqueda,
    ]);
    return [
        'page'        => $r['page'],
        'total'       => $r['total'],
        'total_pages' => $r['total_pages'],
        'data'        => array_map(fn ($p) => [
            'id' => (int) $p['id'], 'nombre' => $p['nombre'], 'precio' => $p['precio'],
            'stock' => (int) $p['stock'], 'imagen' => $p['imagen'], 'categoria' => $p['categoria'],
        ], $r['data']),
    ];
};
$ssr = $consultarPagina($pagina);

// Página fuera de rango: no se indexa y apunta a la primera página.
if ($pagina > max(1, (int) $ssr['total_pages'])) {
    $pagina = 1;
    $canonicalUrl = catalogoUrlPagina(1, $catUrl, '');
    $noindex = true;
    $ssr = $consultarPagina(1);
}
if ($pagina > 1) $pageTitle .= ' - Página ' . $pagina;
$currentPage = 'catalogo';
require_once __DIR__ . '/includes/header.php';
$ssrMostrarStock = !empty(getShopConfig()['mostrar_stock']);
$ssrCarrito      = carritoActivo();
?>

<?php require __DIR__ . '/includes/banner_slider.php'; ?>

<!-- PRODUCTOS -->
<div class="page-wrapper">

    <div class="container">
        <div class="section-header">
            <h1 class="section-title" id="section-title">Todos los productos</h1>
        </div>

        <div id="products-container">
            <?php if ($ssr !== null): ?>
                <?php if ($ssr['data']): ?>
                <script type="application/ld+json"><?= json_encode([
                    '@context'        => 'https://schema.org',
                    '@type'           => 'ItemList',
                    'itemListElement' => array_map(fn ($p, $i) => [
                        '@type' => 'ListItem', 'position' => $i + 1,
                        'url'   => urlProducto($p['id'], $p['nombre']), 'name' => $p['nombre'],
                    ], $ssr['data'], array_keys($ssr['data'])),
                ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
                <div class="products-grid">
                    <?php foreach ($ssr['data'] as $sp): echo catalogoCardHTML($sp, $ssrMostrarStock, $ssrCarrito); endforeach; ?>
                </div>
                <?= catalogoPaginacionHTML($ssr['page'], $ssr['total_pages'], $catUrl, $busqueda, $subUrl) ?>
                <?php else: ?>
                <div class="empty-state"><i class="fas fa-box-open"></i><h3>Sin productos</h3><p>No se encontraron productos con los filtros seleccionados.</p></div>
                <?php endif; ?>
            <?php else: ?>
            <div class="loading-overlay">
                <div class="spinner"></div> Cargando productos...
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<script>
// Primera página ya renderizada en el servidor (null si la URL trae ?page=).
window.PRODUCTOS_SSR = <?= json_encode($ssr, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

// Paginación server-side: solo guardamos la página actual, nunca el catálogo
// completo. Cada cambio de filtro/página hace un nuevo fetch con los params
// correspondientes. productosPagina queda a mano para que agregarAlCarrito()
// pueda tomar los datos del producto sin re-fetchearlos.
let productosPagina = [];
let categoriaActiva = 'all';
let subcategoriaActiva = '';
let paginaActual    = 1;
let totalPaginas    = 1;
let busquedaActual  = '';
const PRODUCTOS_POR_PAGINA = 48;

// Si llegamos desde otra página con ?categoria= o ?q=, aplicarlo de entrada
const _params = new URLSearchParams(window.location.search);
if (_params.get('categoria')) categoriaActiva = _params.get('categoria');
if (_params.get('subcategoria')) subcategoriaActiva = _params.get('subcategoria');
if (_params.get('q')) {
    document.getElementById('header-search-input').value = _params.get('q');
    busquedaActual = _params.get('q');
}

// Resalta el ítem correcto en el dropdown de categorías (del header compartido)
function marcarCategoriaActiva() {
    document.querySelectorAll('.cat-menu-item').forEach(item => {
        const activo = item.dataset.cat === categoriaActiva;
        item.classList.toggle('active', activo);
        if (activo) {
            document.getElementById('section-title').textContent =
                categoriaActiva === 'all' ? 'Todos los productos' : item.textContent.trim();
        }
    });
}
marcarCategoriaActiva();
document.addEventListener('categoriasListas', marcarCategoriaActiva);

// Hooks que el header (compartido en todas las páginas) llama cuando estamos
// aquí, para filtrar sin recargar la página — ahora refetchea al server.
window.filtrarCategoriaInicio = function(id, nombre, el) {
    categoriaActiva = id;
    subcategoriaActiva = '';
    document.querySelectorAll('.cat-menu-item').forEach(i => i.classList.remove('active'));
    if (el) el.classList.add('active');
    document.getElementById('section-title').textContent = id === 'all' ? 'Todos los productos' : nombre;
    paginaActual = 1;
    cargarProductos();
};

window.filtrarBusquedaInicio = function(q) {
    busquedaActual = (q || '').trim();
    paginaActual = 1;
    cargarProductos();
};

// Fetch de una sola página. Con retry (3 intentos, backoff 0/1.5/4s) y timeout
// de 60s. En vez de descargar los 8000+ productos de golpe, pide solo los que
// se van a mostrar.
let fetchActivo = null;
async function cargarProductos(intento = 1) {
    const container = document.getElementById('products-container');
    container.innerHTML = '<div class="loading-overlay"><div class="spinner"></div> Cargando productos'
        + (intento > 1 ? ` (reintento ${intento} de 3)` : '') + '...</div>';

    // Si ya hay otro fetch en curso (cambiar de categoría rápido mientras llega
    // la respuesta anterior), lo abortamos para que no sobreescriba al nuevo.
    if (fetchActivo) fetchActivo.abort();
    const ctrl = new AbortController();
    fetchActivo = ctrl;
    const timeoutId = setTimeout(() => ctrl.abort(), 60000);

    const params = new URLSearchParams({
        action:   'productos',
        page:     paginaActual,
        per_page: PRODUCTOS_POR_PAGINA,
    });
    if (categoriaActiva && categoriaActiva !== 'all') params.set('categoria', categoriaActiva);
    if (subcategoriaActiva) params.set('subcategoria', subcategoriaActiva);
    if (busquedaActual) params.set('q', busquedaActual);

    try {
        const res = await fetch(window.BASE_URL + '/api/index.php?' + params.toString(), { signal: ctrl.signal });
        clearTimeout(timeoutId);
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'respuesta sin success');
        productosPagina = data.data;
        totalPaginas    = Math.max(1, data.total_pages || 1);
        if (paginaActual > totalPaginas) { paginaActual = totalPaginas; return cargarProductos(); }
        renderProductos(data.total);
    } catch (e) {
        clearTimeout(timeoutId);
        if (e.name === 'AbortError' && fetchActivo !== ctrl) return; // abort normal (nuevo fetch disparado)
        console.error('[catalogo] intento', intento, '-', e);
        if (intento < 3) {
            const espera = intento === 1 ? 1500 : 4000;
            setTimeout(() => cargarProductos(intento + 1), espera);
            return;
        }
        const motivo = e.name === 'AbortError'  ? 'La solicitud tardó demasiado (timeout de 60s).'
                     : e.message.startsWith('HTTP') ? 'El servidor respondió con error (' + e.message + ').'
                     : 'No se pudo procesar la respuesta del servidor: ' + (e.message || e.name || 'error desconocido');
        container.innerHTML = `
            <div class="empty-state">
                <i class="fas fa-exclamation-circle"></i>
                <h3>No pudimos cargar los productos</h3>
                <p>${motivo}</p>
                <button class="btn btn-primary" onclick="cargarProductos(1)" style="margin-top:12px">
                    <i class="fas fa-redo"></i> Reintentar
                </button>
            </div>`;
    }
}

function renderProductos(total) {
    const container = document.getElementById('products-container');
    if (!productosPagina.length) {
        container.innerHTML = '<div class="empty-state"><i class="fas fa-box-open"></i><h3>Sin productos</h3><p>No se encontraron productos con los filtros seleccionados.</p></div>';
        return;
    }

    const resumen = total != null
        ? `<div class="catalogo-total" style="color:var(--text-muted);font-size:.82rem;margin-bottom:10px">
             Mostrando ${productosPagina.length} de ${total} producto${total !== 1 ? 's' : ''}
           </div>`
        : '';

    container.innerHTML = resumen
        + `<div class="products-grid">${productosPagina.map(p => cardHTML(p)).join('')}</div>`
        + paginacionHTML(totalPaginas);
}

// Genera "‹ 1 2 3 ... 10 ›" con el rango alrededor de la página actual,
// para no listar cientos de botones cuando hay catálogos grandes.
function paginacionHTML(totalPaginas) {
    if (totalPaginas <= 1) return '';

    const paginas = [];
    const rango = 1;
    for (let i = 1; i <= totalPaginas; i++) {
        if (i === 1 || i === totalPaginas || (i >= paginaActual - rango && i <= paginaActual + rango)) {
            paginas.push(i);
        } else if (paginas[paginas.length - 1] !== '...') {
            paginas.push('...');
        }
    }

    // Enlaces reales (href) a cada página; el clic se maneja con JavaScript.
    const botones = paginas.map(p => p === '...'
        ? `<span class="page-ellipsis">…</span>`
        : `<a class="page-btn ${p === paginaActual ? 'active' : ''}" href="${urlPagina(p)}" onclick="irAPagina(${p}); return false;">${p}</a>`
    ).join('');

    const prev = paginaActual > 1
        ? `<a class="page-btn page-nav" href="${urlPagina(paginaActual - 1)}" rel="prev" onclick="irAPagina(${paginaActual - 1}); return false;"><i class="fas fa-chevron-left"></i></a>`
        : `<span class="page-btn page-nav" aria-disabled="true"><i class="fas fa-chevron-left"></i></span>`;
    const next = paginaActual < totalPaginas
        ? `<a class="page-btn page-nav" href="${urlPagina(paginaActual + 1)}" rel="next" onclick="irAPagina(${paginaActual + 1}); return false;"><i class="fas fa-chevron-right"></i></a>`
        : `<span class="page-btn page-nav" aria-disabled="true"><i class="fas fa-chevron-right"></i></span>`;

    return `<div class="pagination">${prev}${botones}${next}</div>`;
}

// URL de una página del catálogo, con la misma forma que catalogoUrlPagina() en PHP.
function urlPagina(n) {
    const p = new URLSearchParams();
    if (categoriaActiva && categoriaActiva !== 'all') p.set('categoria', categoriaActiva);
    if (subcategoriaActiva) p.set('subcategoria', subcategoriaActiva);
    if (busquedaActual) p.set('q', busquedaActual);
    if (n > 1) p.set('page', n);
    const qs = p.toString();
    return window.BASE_URL + '/catalogo' + (qs ? '?' + qs : '');
}

function irAPagina(n) {
    paginaActual = n;
    history.pushState({ pagina: n }, '', urlPagina(n));
    cargarProductos();
    document.getElementById('section-title').scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function escHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function cardHTML(p) {
    const stock = parseInt(p.stock || 0);
    const stockLabel = stock <= 0 ? '<span class="product-stock out">Sin stock</span>'
        : !window.MOSTRAR_STOCK ? '<span class="product-stock">Disponible</span>'
        : stock <= 5 ? `<span class="product-stock low">Últimas ${stock} unidades</span>`
        : `<span class="product-stock">${stock} disponibles</span>`;

    const imgHTML = p.imagen
        ? `<img class="product-img" src="${escHtml(p.imagen)}" alt="${escHtml(p.nombre)}" loading="lazy" onerror="this.parentElement.innerHTML='<div class=\'product-img-placeholder\'><i class=\'fas fa-box\'></i></div>'">`
        : `<div class="product-img-placeholder"><i class="fas fa-box"></i></div>`;

    // Si carrito.js llegó desactualizado (sin waLinkProducto), armamos el link
    // aquí para que no se caiga todo el catálogo por una tarjeta.
    const waHref = typeof waLinkProducto === 'function'
        ? waLinkProducto(p.nombre, p.id)
        : 'https://wa.me/' + (window.WA_NUMERO || '') + '?text='
            + encodeURIComponent('Hola, me interesa consultar por el producto: ' + p.nombre);
    const footerHTML = window.CARRITO_ACTIVO === false
        ? `<a class="btn-add-wa" href="${waHref}" target="_blank" rel="noopener" onclick="event.stopPropagation()">
               <i class="fab fa-whatsapp"></i> Consultar
           </a>`
        : `<button class="btn-add-cart" onclick="agregarAlCarrito(${p.id})"
                   ${stock <= 0 ? 'disabled' : ''}>
               <i class="fas fa-plus"></i> Agregar
           </button>`;

    return `
    <div class="product-card" style="cursor:pointer" onclick="irAProducto(event,${p.id})">
        ${imgHTML}
        <div class="product-body">
            <div class="product-category">${escHtml(p.categoria || '')}</div>
            <div class="product-name"><a href="${urlProducto(p.id, p.nombre)}" style="color:inherit;text-decoration:none">${escHtml(p.nombre)}</a></div>
            <div class="product-price">S/ ${parseFloat(p.precio).toFixed(2)}</div>
            ${stockLabel}
        </div>
        <div class="product-footer">
            ${footerHTML}
        </div>
    </div>`;
}

function irAProducto(e, id) {
    if (e.target.closest('.btn-add-cart') || e.target.closest('.btn-add-wa')) return;
    const p = productosPagina.find(x => x.id === id);
    if (p) window.location.href = urlProducto(id, p.nombre);
}

function agregarAlCarrito(id) {
    const p = productosPagina.find(x => x.id === id);
    if (!p) return;
    Carrito.agregar({
        id:     p.id,
        nombre: p.nombre,
        precio: parseFloat(p.precio),
        imagen: p.imagen || '',
        stock:  parseInt(p.stock || 0)
    });
}

if (window.PRODUCTOS_SSR) {
    productosPagina = window.PRODUCTOS_SSR.data;
    totalPaginas    = Math.max(1, window.PRODUCTOS_SSR.total_pages || 1);
    paginaActual    = window.PRODUCTOS_SSR.page || 1;
    renderProductos(window.PRODUCTOS_SSR.total);
} else {
    cargarProductos();
}
</script>
