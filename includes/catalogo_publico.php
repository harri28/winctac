<?php
// Catálogo público: consulta paginada de productos y tarjeta HTML.
// Usado por api/index.php (JSON) y catalogo.php (render en servidor).

function obtenerCatalogoPaginado(PDO $pdo, array $filtros): array {
    $imgBase = BASE_URL . '/uploads/productos/';
    $page    = max(1, (int) ($filtros['page']     ?? 1));
    $perPage = min(200, max(1, (int) ($filtros['per_page'] ?? 48)));
    $catId   = (string) ($filtros['categoria_id'] ?? '');
    $q       = trim((string) ($filtros['q'] ?? ''));
    $sort    = (string) ($filtros['sort'] ?? 'nombre'); // nombre | nuevos | precio_asc | precio_desc

    $where  = ['p.activo = TRUE', 'p.tienda_id = ?'];
    $params = [TIENDA_ID];

    if ($catId !== '' && $catId !== 'all') {
        $where[] = 'p.categoria_id = ?';
        $params[] = (int) $catId;
    }

    $subId = (string) ($filtros['subcategoria_id'] ?? '');
    if ($subId !== '' && ctype_digit($subId)) {
        $where[] = 'p.subcategoria_id = ?';
        $params[] = (int) $subId;
    }

    if ($q !== '') {
        // Búsqueda insensible a mayúsculas sobre nombre, código y etiquetas (array JSON).
        // Las etiquetas se castean a texto para que ILIKE las encuentre sin desempacar el JSON.
        $where[] = '(p.nombre ILIKE ? OR p.codigo ILIKE ? OR p.etiquetas::text ILIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like);
    }

    $orderBy = match ($sort) {
        'nuevos'      => 'p.created_at DESC, p.id DESC',
        'precio_asc'  => 'p.precio ASC,  p.nombre ASC',
        'precio_desc' => 'p.precio DESC, p.nombre ASC',
        default       => 'p.nombre ASC',
    };

    $whereSql = implode(' AND ', $where);

    // Total: una query COUNT corta.
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM productos p WHERE $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $offset = ($page - 1) * $perPage;
    // LIMIT y OFFSET se interpolan como enteros (ya saneados arriba), no como
    // parámetros, porque algunos drivers PDO rechazan placeholders ahí.
    $sql = "
        SELECT p.id, p.nombre, p.codigo, p.descripcion, p.precio, p.stock,
               p.categoria_id, c.nombre AS categoria, p.etiquetas, p.created_at,
               CASE WHEN p.imagen_path <> '' THEN '$imgBase' || p.imagen_path ELSE NULL END AS imagen
        FROM productos p
        LEFT JOIN categorias c ON c.id = p.categoria_id
        WHERE $whereSql
        ORDER BY $orderBy
        LIMIT $perPage OFFSET $offset
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $productos = $stmt->fetchAll();
    foreach ($productos as &$p) {
        $tags = json_decode($p['etiquetas'] ?? '[]', true);
        $p['etiquetas'] = is_array($tags) ? $tags : [];
    }

    return [
        'data'        => $productos,
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => (int) ceil($total / $perPage),
    ];
}


// Tarjeta de producto en HTML del servidor. Espeja cardHTML() de catalogo.php:
// el JavaScript la vuelve a dibujar al cargar, pero así el nombre ya es un
// enlace real (/producto/{id}/{slug}) que los buscadores pueden seguir.
function catalogoCardHTML(array $p, bool $mostrarStock, bool $carritoActivo): string {
    $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $id     = (int) $p['id'];
    $nombre = (string) $p['nombre'];
    $stock  = (int) ($p['stock'] ?? 0);
    $url    = urlProducto($id, $nombre);

    if ($stock <= 0)         $stockLabel = '<span class="product-stock out">Sin stock</span>';
    elseif (!$mostrarStock)  $stockLabel = '<span class="product-stock">Disponible</span>';
    elseif ($stock <= 5)     $stockLabel = '<span class="product-stock low">Últimas ' . $stock . ' unidades</span>';
    else                     $stockLabel = '<span class="product-stock">' . $stock . ' disponibles</span>';

    $img = !empty($p['imagen'])
        ? '<img class="product-img" src="' . $e($p['imagen']) . '" alt="' . $e($nombre) . '" loading="lazy" '
          . 'onerror="this.outerHTML=\'<div class=&quot;product-img-placeholder&quot;><i class=&quot;fas fa-box&quot;></i></div>\'">'
        : '<div class="product-img-placeholder"><i class="fas fa-box"></i></div>';

    if (!$carritoActivo) {
        $cfg = getShopConfig();
        $wa  = 'https://wa.me/' . preg_replace('/\D/', '', (string) ($cfg['whatsapp_numero'] ?? ''))
             . '?text=' . rawurlencode('Hola, me interesa consultar por el producto: ' . $nombre);
        $footer = '<a class="btn-add-wa" href="' . $e($wa) . '" target="_blank" rel="noopener" onclick="event.stopPropagation()">'
                . '<i class="fab fa-whatsapp"></i> Consultar</a>';
    } else {
        $footer = '<button class="btn-add-cart" onclick="agregarAlCarrito(' . $id . ')"' . ($stock <= 0 ? ' disabled' : '') . '>'
                . '<i class="fas fa-plus"></i> Agregar</button>';
    }

    return '<div class="product-card" style="cursor:pointer" onclick="irAProducto(event,' . $id . ')">'
         . $img
         . '<div class="product-body">'
         .   '<div class="product-category">' . $e($p['categoria'] ?? '') . '</div>'
         .   '<div class="product-name"><a href="' . $e($url) . '" style="color:inherit;text-decoration:none">' . $e($nombre) . '</a></div>'
         .   '<div class="product-price">S/ ' . number_format((float) $p['precio'], 2, '.', '') . '</div>'
         .   $stockLabel
         . '</div>'
         . '<div class="product-footer">' . $footer . '</div>'
         . '</div>';
}

// URL de una página del catálogo. Cada página tiene su propia URL (?categoria, ?q, ?page).
function catalogoUrlPagina(int $pagina, string $categoria = '', string $q = '', string $subcategoria = ''): string {
    $p = [];
    if ($categoria !== '' && $categoria !== 'all') $p['categoria'] = $categoria;
    if ($subcategoria !== '')                       $p['subcategoria'] = $subcategoria;
    if ($q !== '')                                  $p['q'] = $q;
    if ($pagina > 1)                                $p['page'] = $pagina;
    return BASE_URL . '/catalogo' . ($p ? '?' . http_build_query($p) : '');
}

// Paginación con enlaces reales (mismo rango que paginacionHTML() en catalogo.php).
function catalogoPaginacionHTML(int $actual, int $total, string $categoria = '', string $q = '', string $subcategoria = ''): string {
    if ($total <= 1) return '';
    $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

    $paginas = [];
    for ($i = 1; $i <= $total; $i++) {
        if ($i === 1 || $i === $total || abs($i - $actual) <= 1) $paginas[] = $i;
        elseif (end($paginas) !== '...') $paginas[] = '...';
    }

    $botones = '';
    foreach ($paginas as $n) {
        $botones .= $n === '...'
            ? '<span class="page-ellipsis">…</span>'
            : '<a class="page-btn' . ($n === $actual ? ' active' : '') . '" href="' . $e(catalogoUrlPagina($n, $categoria, $q, $subcategoria)) . '" onclick="irAPagina(' . $n . '); return false;">' . $n . '</a>';
    }
    $prev = $actual > 1
        ? '<a class="page-btn page-nav" href="' . $e(catalogoUrlPagina($actual - 1, $categoria, $q, $subcategoria)) . '" onclick="irAPagina(' . ($actual - 1) . '); return false;" rel="prev"><i class="fas fa-chevron-left"></i></a>'
        : '<span class="page-btn page-nav" aria-disabled="true"><i class="fas fa-chevron-left"></i></span>';
    $next = $actual < $total
        ? '<a class="page-btn page-nav" href="' . $e(catalogoUrlPagina($actual + 1, $categoria, $q, $subcategoria)) . '" onclick="irAPagina(' . ($actual + 1) . '); return false;" rel="next"><i class="fas fa-chevron-right"></i></a>'
        : '<span class="page-btn page-nav" aria-disabled="true"><i class="fas fa-chevron-right"></i></span>';

    return '<div class="pagination">' . $prev . $botones . $next . '</div>';
}
