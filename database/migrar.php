<?php
// ============================================================
// MIGRACIÓN — Ejecutar en: http://localhost/ecomerce/database/migrar.php
// ============================================================
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';

echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8">
<title>Migración</title>
<style>
body{font-family:system-ui,sans-serif;max-width:700px;margin:40px auto;padding:20px;background:#f8fafc}
h1{color:#dc2626}
.ok{background:#dcfce7;border-left:4px solid #16a34a;padding:10px 14px;margin:8px 0;border-radius:4px}
.err{background:#fee2e2;border-left:4px solid #dc2626;padding:10px 14px;margin:8px 0;border-radius:4px}
.skip{background:#f1f5f9;border-left:4px solid #94a3b8;padding:10px 14px;margin:8px 0;border-radius:4px}
a{color:#dc2626}
</style></head><body>
<h1>Migraciones — Selvadigital</h1>';

$pdo = getDB();

// ── Multi-tenant: crear la tabla de tiendas y sembrar la tienda de ESTE
// hostname con id=1, antes de que las demás migraciones (que asumen que
// tiendas.id=1 ya existe) intenten referenciarla. Va aparte del array de
// abajo porque necesita un parámetro ($host), no solo SQL fijo.
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS tiendas (
        id SERIAL PRIMARY KEY,
        slug VARCHAR(100) UNIQUE NOT NULL,
        hostname VARCHAR(255) UNIQUE NOT NULL,
        activo BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT NOW()
    )");
    $seed = $pdo->prepare("INSERT INTO tiendas (id, slug, hostname) VALUES (1, 'default', ?) ON CONFLICT (id) DO NOTHING");
    $seed->execute([$host]);
    $pdo->exec("SELECT setval(pg_get_serial_sequence('tiendas','id'), (SELECT COALESCE(MAX(id), 1) FROM tiendas))");
    echo '<div class="ok">✓ <strong>tiendas_table</strong> aplicada correctamente</div>';
} catch (PDOException $e) {
    echo '<div class="err">✗ <strong>tiendas_table</strong>: ' . htmlspecialchars($e->getMessage()) . '</div>';
}

// ── DNI único en clientes: normaliza, detecta duplicados y recién entonces
// crea el índice único (parcial: varias cuentas sin DNI pueden convivir).
try {
    $pdo->exec("UPDATE clientes SET dni = UPPER(regexp_replace(dni, '[\s.\-]', '', 'g')) WHERE dni <> UPPER(regexp_replace(dni, '[\s.\-]', '', 'g'))");
    $dups = $pdo->query("SELECT dni, COUNT(*) AS n FROM clientes WHERE dni <> '' GROUP BY dni HAVING COUNT(*) > 1")->fetchAll();
    if ($dups) {
        $lista = array_map(fn($r) => $r['dni'] . ' (' . $r['n'] . ' cuentas)', $dups);
        echo '<div class="err">✗ <strong>clientes_dni_unico</strong>: hay DNI duplicados, resuélvelos y vuelve a migrar: ' . htmlspecialchars(implode(', ', $lista)) . '</div>';
    } else {
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS clientes_dni_unico ON clientes (dni) WHERE dni <> ''");
        echo '<div class="ok">✓ <strong>clientes_dni_unico</strong> aplicada correctamente</div>';
    }
} catch (PDOException $e) {
    echo '<div class="err">✗ <strong>clientes_dni_unico</strong>: ' . htmlspecialchars($e->getMessage()) . '</div>';
}

$migraciones = [
    'admin_usuarios_tienda_id'          => "ALTER TABLE admin_usuarios ADD COLUMN IF NOT EXISTS tienda_id INTEGER",
    'admin_usuarios_tienda_id_backfill' => "UPDATE admin_usuarios SET tienda_id = 1 WHERE tienda_id IS NULL",
    'admin_usuarios_tienda_id_notnull'  => "ALTER TABLE admin_usuarios ALTER COLUMN tienda_id SET NOT NULL",
    'admin_usuarios_tienda_fk'          => "ALTER TABLE admin_usuarios ADD CONSTRAINT admin_usuarios_tienda_id_fkey FOREIGN KEY (tienda_id) REFERENCES tiendas(id)",
    'admin_usuarios_drop_email_unique'  => "ALTER TABLE admin_usuarios DROP CONSTRAINT IF EXISTS admin_usuarios_email_key",
    'admin_usuarios_tienda_email_unique' => "ALTER TABLE admin_usuarios ADD CONSTRAINT admin_usuarios_tienda_id_email_key UNIQUE (tienda_id, email)",
    'config_tienda_fk'                  => "ALTER TABLE config ADD CONSTRAINT config_id_fkey FOREIGN KEY (id) REFERENCES tiendas(id)",
    'config_id_drop_default'            => "ALTER TABLE config ALTER COLUMN id DROP DEFAULT",

    'banners_table' => "CREATE TABLE IF NOT EXISTS banners (
        id SERIAL PRIMARY KEY,
        imagen_path TEXT NOT NULL,
        titulo VARCHAR(200) DEFAULT '',
        subtitulo VARCHAR(300) DEFAULT '',
        enlace VARCHAR(500) DEFAULT '',
        orden INTEGER DEFAULT 0,
        activo BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT NOW()
    )",
    'pedidos_cliente_nombre' => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS cliente_nombre VARCHAR(150) DEFAULT ''",
    'pedidos_cliente_celular' => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS cliente_celular VARCHAR(20) DEFAULT ''",
    'pedidos_tipo_entrega' => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS tipo_entrega VARCHAR(20) DEFAULT 'delivery'",
    'banners_imagen_url'   => "ALTER TABLE banners ADD COLUMN IF NOT EXISTS imagen_url TEXT DEFAULT ''",
    'banners_producto_id'  => "ALTER TABLE banners ADD COLUMN IF NOT EXISTS producto_id INTEGER DEFAULT NULL",
    'banners_imagen_path_nullable' => "ALTER TABLE banners ALTER COLUMN imagen_path DROP NOT NULL",
    'config_facturacion_activo'      => "ALTER TABLE config ADD COLUMN IF NOT EXISTS facturacion_activo BOOLEAN DEFAULT FALSE",
    'config_facturacion_proveedor'   => "ALTER TABLE config ADD COLUMN IF NOT EXISTS facturacion_proveedor VARCHAR(100) DEFAULT ''",
    'config_facturacion_api_url'     => "ALTER TABLE config ADD COLUMN IF NOT EXISTS facturacion_api_url TEXT DEFAULT ''",
    'config_facturacion_api_token'   => "ALTER TABLE config ADD COLUMN IF NOT EXISTS facturacion_api_token TEXT DEFAULT ''",
    'config_facturacion_ruc_emisor'  => "ALTER TABLE config ADD COLUMN IF NOT EXISTS facturacion_ruc_emisor VARCHAR(20) DEFAULT ''",
    'pedidos_comprobante_tipo'       => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS comprobante_tipo VARCHAR(20) DEFAULT ''",
    'pedidos_comprobante_numero'     => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS comprobante_numero VARCHAR(50) DEFAULT ''",
    'pedidos_comprobante_url'        => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS comprobante_url TEXT DEFAULT ''",
    'pedidos_comprobante_estado'     => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS comprobante_estado VARCHAR(20) DEFAULT ''",
    'pedidos_comprobante_error'      => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS comprobante_error TEXT DEFAULT ''",
    'pedidos_cliente_dni' => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS cliente_dni VARCHAR(15) DEFAULT ''",
    'config_billetera_qr_path' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS billetera_qr_path TEXT DEFAULT ''",
    'config_anuncio_texto'  => "ALTER TABLE config ADD COLUMN IF NOT EXISTS anuncio_texto TEXT DEFAULT ''",
    'config_anuncio_activo' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS anuncio_activo BOOLEAN DEFAULT FALSE",
    'categorias_table' => "CREATE TABLE IF NOT EXISTS categorias (
        id SERIAL PRIMARY KEY,
        nombre VARCHAR(150) UNIQUE NOT NULL,
        activo BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT NOW()
    )",
    'productos_table' => "CREATE TABLE IF NOT EXISTS productos (
        id SERIAL PRIMARY KEY,
        nombre VARCHAR(200) NOT NULL,
        codigo VARCHAR(50) DEFAULT '',
        descripcion TEXT DEFAULT '',
        precio DECIMAL(10,2) NOT NULL DEFAULT 0,
        stock INTEGER NOT NULL DEFAULT 0,
        categoria_id INTEGER REFERENCES categorias(id) ON DELETE SET NULL,
        imagen_path TEXT DEFAULT '',
        activo BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT NOW(),
        updated_at TIMESTAMP DEFAULT NOW()
    )",
    'login_intentos_table' => "CREATE TABLE IF NOT EXISTS login_intentos (
        id SERIAL PRIMARY KEY,
        clave VARCHAR(255) UNIQUE NOT NULL,
        intentos INTEGER NOT NULL DEFAULT 0,
        bloqueado_hasta TIMESTAMP DEFAULT NULL,
        updated_at TIMESTAMP DEFAULT NOW()
    )",

    // ── Programa de puntos ──
    'config_puntos_activo'   => "ALTER TABLE config ADD COLUMN IF NOT EXISTS puntos_activo BOOLEAN DEFAULT FALSE",
    'config_puntos_por_sol'  => "ALTER TABLE config ADD COLUMN IF NOT EXISTS puntos_por_sol DECIMAL(10,2) DEFAULT 1.00",
    'clientes_puntos_saldo'  => "ALTER TABLE clientes ADD COLUMN IF NOT EXISTS puntos_saldo INTEGER NOT NULL DEFAULT 0",
    'pedidos_puntos_ganados' => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS puntos_ganados INTEGER DEFAULT 0",
    'pedidos_puntos_estado'  => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS puntos_estado VARCHAR(20) DEFAULT ''",
    'pedidos_cupon_codigo'   => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS cupon_codigo VARCHAR(30) DEFAULT ''",
    'pedidos_cupon_descuento' => "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS cupon_descuento DECIMAL(10,2) DEFAULT 0",
    'puntos_movimientos_table' => "CREATE TABLE IF NOT EXISTS puntos_movimientos (
        id SERIAL PRIMARY KEY,
        cliente_id INTEGER NOT NULL REFERENCES clientes(id),
        tipo VARCHAR(20) NOT NULL,
        puntos INTEGER NOT NULL,
        pedido_id INTEGER REFERENCES pedidos(id),
        recompensa_id INTEGER,
        nota TEXT DEFAULT '',
        admin_id INTEGER REFERENCES admin_usuarios(id),
        created_at TIMESTAMP DEFAULT NOW()
    )",
    'puntos_recompensas_table' => "CREATE TABLE IF NOT EXISTS puntos_recompensas (
        id SERIAL PRIMARY KEY,
        nombre VARCHAR(150) NOT NULL,
        tipo VARCHAR(20) NOT NULL,
        valor DECIMAL(10,2) NOT NULL,
        costo_puntos INTEGER NOT NULL,
        compra_minima DECIMAL(10,2) DEFAULT 0,
        vigencia_dias INTEGER DEFAULT 0,
        activo BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT NOW()
    )",
    'puntos_cupones_table' => "CREATE TABLE IF NOT EXISTS puntos_cupones (
        id SERIAL PRIMARY KEY,
        codigo VARCHAR(30) UNIQUE NOT NULL,
        cliente_id INTEGER NOT NULL REFERENCES clientes(id),
        recompensa_id INTEGER,
        recompensa_nombre VARCHAR(150) NOT NULL,
        tipo VARCHAR(20) NOT NULL,
        valor DECIMAL(10,2) NOT NULL,
        compra_minima DECIMAL(10,2) DEFAULT 0,
        puntos_gastados INTEGER NOT NULL,
        estado VARCHAR(20) DEFAULT 'activo',
        pedido_id INTEGER REFERENCES pedidos(id),
        expira_at TIMESTAMP,
        created_at TIMESTAMP DEFAULT NOW(),
        used_at TIMESTAMP
    )",

    // ── Etiquetas de búsqueda en productos ──
    'productos_etiquetas' => "ALTER TABLE productos ADD COLUMN IF NOT EXISTS etiquetas TEXT DEFAULT '[]'",

    // ── Datos de contacto (footer: botón "Contáctanos") ──
    'config_contacto_email'   => "ALTER TABLE config ADD COLUMN IF NOT EXISTS contacto_email VARCHAR(150) DEFAULT ''",
    'config_contacto_celular' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS contacto_celular VARCHAR(20) DEFAULT ''",

    // ── Portal Web: imagen de portada de la página "Nosotros" ──
    'config_portal_hero_path' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS portal_hero_path TEXT DEFAULT ''",

    // ── Portal Web: Visión/Misión/Historia editables (antes fijas en nosotros.php) ──
    'config_portal_vision'   => "ALTER TABLE config ADD COLUMN IF NOT EXISTS portal_vision TEXT DEFAULT 'Ser la tienda online de referencia para nuestros clientes, reconocida por su confiabilidad, variedad y la calidad de su servicio.'",
    'config_portal_mision'   => "ALTER TABLE config ADD COLUMN IF NOT EXISTS portal_mision TEXT DEFAULT 'Brindar a cada cliente una experiencia de compra simple, segura y satisfactoria, todos los días.'",
    'config_portal_historia' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS portal_historia TEXT DEFAULT 'Nacimos con el objetivo de ofrecer una forma simple y confiable de comprar en línea. Desde entonces, hemos crecido junto a nuestros clientes, ampliando nuestro catálogo y mejorando cada día nuestro servicio para seguir siendo su primera opción.'",

    // ── Portal Web: cifras de "Nosotros" editables (vacío = se usa el conteo real) ──
    'config_portal_stat_productos'  => "ALTER TABLE config ADD COLUMN IF NOT EXISTS portal_stat_productos VARCHAR(20) DEFAULT ''",
    'config_portal_stat_categorias' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS portal_stat_categorias VARCHAR(20) DEFAULT ''",

    // ── Portal Web: dirección para el mapa de "Encuéntranos" (vacío = se oculta la sección) ──
    'config_portal_direccion' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS portal_direccion VARCHAR(300) DEFAULT ''",

    // ── Color de marca por tienda ──
    'config_color_primary' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS color_primary VARCHAR(7) DEFAULT '#dc2626'",

    // ── Multi-tenant Fase 1: catálogo (productos/categorías/banners) por tienda ──
    'categorias_tienda_id'          => "ALTER TABLE categorias ADD COLUMN IF NOT EXISTS tienda_id INTEGER",
    'categorias_tienda_id_backfill' => "UPDATE categorias SET tienda_id = 1 WHERE tienda_id IS NULL",
    'categorias_tienda_id_notnull'  => "ALTER TABLE categorias ALTER COLUMN tienda_id SET NOT NULL",
    'categorias_tienda_fk'          => "ALTER TABLE categorias ADD CONSTRAINT categorias_tienda_id_fkey FOREIGN KEY (tienda_id) REFERENCES tiendas(id)",
    'categorias_drop_nombre_unique' => "ALTER TABLE categorias DROP CONSTRAINT IF EXISTS categorias_nombre_key",
    'categorias_tienda_nombre_unique' => "ALTER TABLE categorias ADD CONSTRAINT categorias_tienda_id_nombre_key UNIQUE (tienda_id, nombre)",

    'productos_tienda_id'          => "ALTER TABLE productos ADD COLUMN IF NOT EXISTS tienda_id INTEGER",
    'productos_tienda_id_backfill' => "UPDATE productos SET tienda_id = 1 WHERE tienda_id IS NULL",
    'productos_tienda_id_notnull'  => "ALTER TABLE productos ALTER COLUMN tienda_id SET NOT NULL",
    'productos_tienda_fk'          => "ALTER TABLE productos ADD CONSTRAINT productos_tienda_id_fkey FOREIGN KEY (tienda_id) REFERENCES tiendas(id)",

    'banners_tienda_id'          => "ALTER TABLE banners ADD COLUMN IF NOT EXISTS tienda_id INTEGER",
    'banners_tienda_id_backfill' => "UPDATE banners SET tienda_id = 1 WHERE tienda_id IS NULL",
    'banners_tienda_id_notnull'  => "ALTER TABLE banners ALTER COLUMN tienda_id SET NOT NULL",
    'banners_tienda_fk'          => "ALTER TABLE banners ADD CONSTRAINT banners_tienda_id_fkey FOREIGN KEY (tienda_id) REFERENCES tiendas(id)",

    // ── Imágenes adicionales de producto (hasta 4 extra + la principal = 5) ──
    'producto_imagenes_table' => "CREATE TABLE IF NOT EXISTS producto_imagenes (
        id SERIAL PRIMARY KEY,
        producto_id INTEGER NOT NULL REFERENCES productos(id) ON DELETE CASCADE,
        imagen_path TEXT NOT NULL,
        orden INTEGER DEFAULT 0,
        created_at TIMESTAMP DEFAULT NOW()
    )",

    // ── Promociones (Inicio: fila/carrusel de productos destacados) ──
    'promociones_table' => "CREATE TABLE IF NOT EXISTS promociones (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        nombre VARCHAR(150) NOT NULL,
        activo BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT NOW()
    )",
    'promocion_productos_table' => "CREATE TABLE IF NOT EXISTS promocion_productos (
        id SERIAL PRIMARY KEY,
        promocion_id INTEGER NOT NULL REFERENCES promociones(id) ON DELETE CASCADE,
        producto_id INTEGER NOT NULL REFERENCES productos(id) ON DELETE CASCADE,
        orden INTEGER DEFAULT 0,
        UNIQUE(promocion_id, producto_id)
    )",

    // ── Ficha técnica: filas libres nombre/valor por producto ──
    'producto_ficha_tecnica_table' => "CREATE TABLE IF NOT EXISTS producto_ficha_tecnica (
        id SERIAL PRIMARY KEY,
        producto_id INTEGER NOT NULL REFERENCES productos(id) ON DELETE CASCADE,
        nombre_campo VARCHAR(100) NOT NULL,
        valor VARCHAR(500) NOT NULL DEFAULT '',
        orden INTEGER DEFAULT 0
    )",

    // ── Trabaja con nosotros: postulaciones (nombre, DNI, teléfono, CV) por tienda ──
    'postulaciones_table' => "CREATE TABLE IF NOT EXISTS postulaciones (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        nombre VARCHAR(150) NOT NULL,
        dni VARCHAR(15) NOT NULL,
        telefono VARCHAR(20) NOT NULL,
        cv_path TEXT NOT NULL,
        estado VARCHAR(20) NOT NULL DEFAULT 'nueva',
        created_at TIMESTAMP DEFAULT NOW()
    )",

    // ── Costeo interno de producto (Marca/UM/Costo/% Mínimo/% Lista) ──
    'productos_marca'             => "ALTER TABLE productos ADD COLUMN IF NOT EXISTS marca VARCHAR(100) DEFAULT ''",
    'productos_um'                => "ALTER TABLE productos ADD COLUMN IF NOT EXISTS um VARCHAR(20) DEFAULT ''",
    'productos_costo_anterior'    => "ALTER TABLE productos ADD COLUMN IF NOT EXISTS costo_anterior DECIMAL(10,4) NOT NULL DEFAULT 0",
    'productos_costo_actual'      => "ALTER TABLE productos ADD COLUMN IF NOT EXISTS costo_actual DECIMAL(10,4) NOT NULL DEFAULT 0",
    'productos_minimo_porcentaje' => "ALTER TABLE productos ADD COLUMN IF NOT EXISTS minimo_porcentaje DECIMAL(6,2) NOT NULL DEFAULT 0",
    'productos_lista_porcentaje'  => "ALTER TABLE productos ADD COLUMN IF NOT EXISTS lista_porcentaje DECIMAL(6,2) NOT NULL DEFAULT 0",

    // ── Mostrar/ocultar cantidades exactas de stock en la tienda pública ──
    'config_mostrar_stock' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS mostrar_stock BOOLEAN DEFAULT TRUE",

    // ── Modo tienda: TRUE = e-commerce (carrito activo); FALSE = catálogo electrónico (sin compra, botón "Consultar por WhatsApp") ──
    'config_carrito_activo' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS carrito_activo BOOLEAN DEFAULT TRUE",

    // ── Ampliar % de costeo: con costo casi cero el margen puede dispararse a millones ──
    'productos_minimo_porcentaje_widen' => "ALTER TABLE productos ALTER COLUMN minimo_porcentaje TYPE DECIMAL(12,2)",
    'productos_lista_porcentaje_widen'  => "ALTER TABLE productos ALTER COLUMN lista_porcentaje TYPE DECIMAL(12,2)",

    // ── Campañas: códigos de descuento públicos con fecha (a diferencia de los
    // cupones de puntos, no requieren login ni cliente asociado) ──
    'campanas_table' => "CREATE TABLE IF NOT EXISTS campanas (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        nombre VARCHAR(150) NOT NULL,
        codigo VARCHAR(30) NOT NULL,
        tipo VARCHAR(10) NOT NULL DEFAULT 'porcentaje',
        valor DECIMAL(10,2) NOT NULL,
        compra_minima DECIMAL(10,2) DEFAULT 0,
        limite_usos INTEGER DEFAULT NULL,
        usos_actuales INTEGER NOT NULL DEFAULT 0,
        fecha_inicio TIMESTAMP NOT NULL,
        fecha_fin TIMESTAMP NOT NULL,
        activo BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT NOW(),
        UNIQUE(tienda_id, codigo)
    )",

    // ── Redes sociales de la tienda (header/footer/contacto) ──
    'config_red_facebook'  => "ALTER TABLE config ADD COLUMN IF NOT EXISTS red_facebook VARCHAR(300) DEFAULT ''",
    'config_red_instagram' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS red_instagram VARCHAR(300) DEFAULT ''",
    'config_red_tiktok'    => "ALTER TABLE config ADD COLUMN IF NOT EXISTS red_tiktok VARCHAR(300) DEFAULT ''",
    'config_red_youtube'   => "ALTER TABLE config ADD COLUMN IF NOT EXISTS red_youtube VARCHAR(300) DEFAULT ''",
    'config_red_linkedin'  => "ALTER TABLE config ADD COLUMN IF NOT EXISTS red_linkedin VARCHAR(300) DEFAULT ''",

    // ── Mensajes del formulario público de Contacto ──
    'mensajes_contacto_table' => "CREATE TABLE IF NOT EXISTS mensajes_contacto (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        nombre VARCHAR(150) NOT NULL,
        email VARCHAR(150) NOT NULL,
        telefono VARCHAR(20) DEFAULT '',
        asunto VARCHAR(150) DEFAULT '',
        mensaje TEXT NOT NULL,
        estado VARCHAR(20) NOT NULL DEFAULT 'nuevo',
        created_at TIMESTAMP DEFAULT NOW()
    )",

    // ── Integración ERP: token de la API y bitácora de sincronizaciones ──
    'config_erp_api_token' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS erp_api_token VARCHAR(64) DEFAULT ''",
    'erp_sincronizaciones_table' => "CREATE TABLE IF NOT EXISTS erp_sincronizaciones (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        origen VARCHAR(20) NOT NULL,
        referencia VARCHAR(200) DEFAULT '',
        total INTEGER NOT NULL DEFAULT 0,
        actualizados INTEGER NOT NULL DEFAULT 0,
        creados INTEGER NOT NULL DEFAULT 0,
        sin_cambios INTEGER NOT NULL DEFAULT 0,
        no_encontrados INTEGER NOT NULL DEFAULT 0,
        errores INTEGER NOT NULL DEFAULT 0,
        detalle TEXT DEFAULT '{}',
        created_at TIMESTAMP DEFAULT NOW()
    )",
    'productos_tienda_codigo_idx' => "CREATE INDEX IF NOT EXISTS productos_tienda_codigo_idx ON productos (tienda_id, codigo)",

    // ── Banners pop-up: modal al ingresar a la web (distinto del slider del
    // home, que vive en la tabla `banners`). Pensado para 1 banner activo por
    // tienda; se cierra con la X y se recuerda cerrado en el navegador por
    // banner.id, así que al publicar uno nuevo vuelve a aparecer.
    'banners_popup_table' => "CREATE TABLE IF NOT EXISTS banners_popup (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        imagen_path TEXT NOT NULL,
        enlace_url TEXT DEFAULT '',
        enlace_label VARCHAR(50) DEFAULT '',
        activo BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT NOW()
    )",

    // ── Banners flotantes: modal con imagen + formulario de captura de leads.
    // El visitante llena sus datos y a cambio recibe el código de un cupón
    // (una fila de `campanas` previamente creada por el admin). Se muestra
    // una sola vez por banner.id vía localStorage. Si hay un banner flotante
    // activo y un pop-up activo a la vez, el flotante tiene prioridad.
    'banners_flotantes_table' => "CREATE TABLE IF NOT EXISTS banners_flotantes (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        titulo VARCHAR(200) NOT NULL,
        subtitulo VARCHAR(300) DEFAULT '',
        imagen_path TEXT DEFAULT '',
        color_fondo VARCHAR(7) DEFAULT '#fcd34d',
        color_texto VARCHAR(7) DEFAULT '#1e293b',
        -- Campaña opcional cuyo código se entrega al suscriptor. Si es NULL,
        -- el modal solo muestra 'Gracias por suscribirte' sin código.
        campana_id INTEGER REFERENCES campanas(id) ON DELETE SET NULL,
        boton_texto VARCHAR(50) DEFAULT 'Enviar',
        mensaje_exito VARCHAR(300) DEFAULT '¡Gracias por suscribirte! Usa este código en tu primera compra:',
        -- Campos opcionales (email siempre va, es la clave anti-duplicados)
        mostrar_nombre BOOLEAN DEFAULT TRUE,
        mostrar_apellido BOOLEAN DEFAULT TRUE,
        mostrar_celular BOOLEAN DEFAULT FALSE,
        mostrar_genero BOOLEAN DEFAULT FALSE,
        mostrar_cumpleanos BOOLEAN DEFAULT FALSE,
        activo BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT NOW()
    )",

    // ── Leads capturados por banner flotante. Un email solo puede
    // suscribirse una vez por tienda (si lo intenta otra vez le devolvemos
    // el código original, no un error, para no frustrar al visitante).
    'banners_flotantes_leads_table' => "CREATE TABLE IF NOT EXISTS banners_flotantes_leads (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        banner_id INTEGER REFERENCES banners_flotantes(id) ON DELETE SET NULL,
        nombre VARCHAR(100) DEFAULT '',
        apellido VARCHAR(100) DEFAULT '',
        email VARCHAR(150) NOT NULL,
        celular VARCHAR(20) DEFAULT '',
        genero VARCHAR(20) DEFAULT '',
        cumpleanos DATE DEFAULT NULL,
        codigo_entregado VARCHAR(30) DEFAULT '',
        ip VARCHAR(45) DEFAULT '',
        created_at TIMESTAMP DEFAULT NOW(),
        UNIQUE(tienda_id, email)
    )",

    // Índices para paginación/filtrado del catálogo público (api/index.php action=productos):
    //  - lista por tienda ordenada por nombre
    //  - filtro por categoría dentro de una tienda
    'productos_tienda_activo_nombre_idx'   => "CREATE INDEX IF NOT EXISTS productos_tienda_activo_nombre_idx   ON productos (tienda_id, activo, nombre)",
    'productos_tienda_categoria_idx'       => "CREATE INDEX IF NOT EXISTS productos_tienda_categoria_idx       ON productos (tienda_id, categoria_id) WHERE activo = TRUE",
    'productos_tienda_created_at_idx'      => "CREATE INDEX IF NOT EXISTS productos_tienda_created_at_idx      ON productos (tienda_id, created_at DESC) WHERE activo = TRUE",

    // ── Fidelización: compras de la tienda física / ERP que acumulan puntos ──
    // estado: 'otorgado' (puntos acreditados), 'pendiente' (el DNI aún no está
    // afiliado; se acredita al registrarse) o 'anulado'.
    'compras_tienda_table' => "CREATE TABLE IF NOT EXISTS compras_tienda (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        cliente_id INTEGER REFERENCES clientes(id),
        dni VARCHAR(15) NOT NULL,
        comprobante VARCHAR(40) NOT NULL,
        fecha DATE NOT NULL,
        monto DECIMAL(10,2) NOT NULL,
        puntos INTEGER NOT NULL DEFAULT 0,
        estado VARCHAR(20) NOT NULL DEFAULT 'pendiente',
        origen VARCHAR(20) NOT NULL DEFAULT 'manual',
        admin_id INTEGER REFERENCES admin_usuarios(id),
        created_at TIMESTAMP DEFAULT NOW(),
        UNIQUE(tienda_id, comprobante)
    )",
    'compras_tienda_dni_idx'          => "CREATE INDEX IF NOT EXISTS compras_tienda_dni_idx ON compras_tienda (tienda_id, dni, estado)",
    'puntos_movimientos_compra_tienda' => "ALTER TABLE puntos_movimientos ADD COLUMN IF NOT EXISTS compra_tienda_id INTEGER REFERENCES compras_tienda(id)",
    'clientes_dni_idx'                => "CREATE INDEX IF NOT EXISTS clientes_dni_idx ON clientes (dni)",

    // ── Roles del panel y bitácora de acciones sensibles
    'admin_usuarios_rol'              => "ALTER TABLE admin_usuarios ADD COLUMN IF NOT EXISTS rol VARCHAR(20) NOT NULL DEFAULT 'admin' CHECK (rol IN ('admin','cajero'))",
    'auditoria_eventos'               => "CREATE TABLE IF NOT EXISTS auditoria_eventos (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        admin_id INTEGER REFERENCES admin_usuarios(id),
        accion VARCHAR(40) NOT NULL,
        entidad VARCHAR(40) NOT NULL,
        entidad_id INTEGER,
        detalle TEXT DEFAULT '',
        created_at TIMESTAMP DEFAULT NOW()
    )",

    // ── Importar productos (Excel "Listado de precios"): columnas que el
    // listado trae y el catálogo no guardaba. codigo_barras ← "Catálogo"
    // (EAN), precio_minimo ← "MINIMO Precio S/" = costo × (1 + % mínimo).
    'productos_codigo_barras'     => "ALTER TABLE productos ADD COLUMN IF NOT EXISTS codigo_barras VARCHAR(50) NOT NULL DEFAULT ''",
    'productos_precio_minimo'     => "ALTER TABLE productos ADD COLUMN IF NOT EXISTS precio_minimo DECIMAL(10,2) NOT NULL DEFAULT 0",
    'productos_precio_minimo_backfill' => "UPDATE productos SET precio_minimo = ROUND(costo_actual * (1 + minimo_porcentaje / 100), 2) WHERE precio_minimo = 0 AND costo_actual > 0 AND minimo_porcentaje > 0",
    'productos_tienda_codigo_barras_idx' => "CREATE INDEX IF NOT EXISTS productos_tienda_codigo_barras_idx ON productos (tienda_id, codigo_barras) WHERE codigo_barras <> ''",

    // ── Padrón del CRM y saldo inicial de puntos por DNI (spec clientes-crm-puntos §5).
    // Orden: crm_cargas → crm_clientes → crm_saldos → puntos_movimientos.crm_saldo_id.
    'crm_cargas_table' => "CREATE TABLE IF NOT EXISTS crm_cargas (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        origen VARCHAR(10) NOT NULL DEFAULT 'archivo' CHECK (origen IN ('archivo','api')),
        referencia VARCHAR(200) NOT NULL DEFAULT '',
        sha256 CHAR(64) NOT NULL,
        fecha_corte DATE NOT NULL,
        puntos_por_sol DECIMAL(10,2) NOT NULL,
        filas_leidas INTEGER NOT NULL DEFAULT 0,
        filas_validas INTEGER NOT NULL DEFAULT 0,
        nuevos INTEGER NOT NULL DEFAULT 0,
        aumentos INTEGER NOT NULL DEFAULT 0,
        sin_cambios INTEGER NOT NULL DEFAULT 0,
        disminuciones INTEGER NOT NULL DEFAULT 0,
        errores INTEGER NOT NULL DEFAULT 0,
        importe_total DECIMAL(12,2) NOT NULL DEFAULT 0,
        puntos_generados INTEGER NOT NULL DEFAULT 0,
        admin_id INTEGER REFERENCES admin_usuarios(id),
        detalle TEXT NOT NULL DEFAULT '',
        created_at TIMESTAMP DEFAULT NOW(),
        UNIQUE (tienda_id, sha256)
    )",
    'crm_clientes_table' => "CREATE TABLE IF NOT EXISTS crm_clientes (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        dni VARCHAR(15) NOT NULL,
        crm_codigo VARCHAR(50) NOT NULL DEFAULT '',
        nombre_crm VARCHAR(200) NOT NULL DEFAULT '',
        importe_acumulado DECIMAL(12,2) NOT NULL DEFAULT 0,
        ultima_carga_id INTEGER REFERENCES crm_cargas(id),
        cliente_id INTEGER REFERENCES clientes(id),
        estado VARCHAR(20) NOT NULL DEFAULT 'sin_cuenta' CHECK (estado IN ('sin_cuenta','por_validar','en_revision','validado','rechazado')),
        coincidencia_nombre INTEGER CHECK (coincidencia_nombre BETWEEN 0 AND 100),
        validado_por INTEGER REFERENCES admin_usuarios(id),
        validado_at TIMESTAMP,
        nota_validacion TEXT NOT NULL DEFAULT '',
        alerta TEXT NOT NULL DEFAULT '',
        created_at TIMESTAMP DEFAULT NOW(),
        updated_at TIMESTAMP DEFAULT NOW(),
        UNIQUE (tienda_id, dni)
    )",
    'crm_clientes_estado_idx'  => "CREATE INDEX IF NOT EXISTS crm_clientes_estado_idx ON crm_clientes (tienda_id, estado)",
    'crm_clientes_cliente_idx' => "CREATE INDEX IF NOT EXISTS crm_clientes_cliente_idx ON crm_clientes (cliente_id) WHERE cliente_id IS NOT NULL",
    'crm_saldos_table' => "CREATE TABLE IF NOT EXISTS crm_saldos (
        id SERIAL PRIMARY KEY,
        crm_cliente_id INTEGER NOT NULL REFERENCES crm_clientes(id),
        carga_id INTEGER NOT NULL REFERENCES crm_cargas(id),
        importe_delta DECIMAL(12,2) NOT NULL CHECK (importe_delta > 0),
        puntos INTEGER NOT NULL CHECK (puntos >= 0),
        estado VARCHAR(20) NOT NULL DEFAULT 'retenido' CHECK (estado IN ('retenido','acreditado','anulado')),
        movimiento_id INTEGER UNIQUE REFERENCES puntos_movimientos(id),
        created_at TIMESTAMP DEFAULT NOW(),
        UNIQUE (crm_cliente_id, carga_id),
        CHECK (estado <> 'acreditado' OR movimiento_id IS NOT NULL)
    )",
    'crm_saldos_carga_idx' => "CREATE INDEX IF NOT EXISTS crm_saldos_carga_idx ON crm_saldos (carga_id)",
    'puntos_movimientos_crm_saldo' => "ALTER TABLE puntos_movimientos ADD COLUMN IF NOT EXISTS crm_saldo_id INTEGER REFERENCES crm_saldos(id)",
    // Un tramo del CRM se acredita una sola vez, garantizado por la BD
    'puntos_movimientos_crm_saldo_unico' => "CREATE UNIQUE INDEX IF NOT EXISTS puntos_movimientos_crm_saldo_unico ON puntos_movimientos (crm_saldo_id) WHERE tipo = 'saldo_crm'",
    'config_fuente_compras_tienda' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS fuente_compras_tienda VARCHAR(10) NOT NULL DEFAULT 'manual' CHECK (fuente_compras_tienda IN ('manual','crm'))",

    // ── Sincronización automática desde API externa del ERP (outbound/polling)
    // La tienda llama periódicamente al ERP (via cron) para traer stock/precio.
    // Distinto del token de config.erp_api_token, que autentica el flujo
    // INBOUND (el ERP → nuestra tienda).
    'config_erp_sync_url'          => "ALTER TABLE config ADD COLUMN IF NOT EXISTS erp_sync_url TEXT NOT NULL DEFAULT ''",
    'config_erp_sync_token'        => "ALTER TABLE config ADD COLUMN IF NOT EXISTS erp_sync_token TEXT NOT NULL DEFAULT ''",
    'config_erp_sync_almacen'      => "ALTER TABLE config ADD COLUMN IF NOT EXISTS erp_sync_almacen VARCHAR(50) NOT NULL DEFAULT ''",
    'config_erp_sync_intervalo'    => "ALTER TABLE config ADD COLUMN IF NOT EXISTS erp_sync_intervalo_min INTEGER NOT NULL DEFAULT 60",
    'config_erp_sync_activo'       => "ALTER TABLE config ADD COLUMN IF NOT EXISTS erp_sync_activo BOOLEAN NOT NULL DEFAULT FALSE",
    'config_erp_sync_ultimo_at'    => "ALTER TABLE config ADD COLUMN IF NOT EXISTS erp_sync_ultimo_at TIMESTAMP DEFAULT NULL",
    'config_erp_sync_resultado'    => "ALTER TABLE config ADD COLUMN IF NOT EXISTS erp_sync_ultimo_resultado TEXT NOT NULL DEFAULT ''",
    'config_erp_sync_cursor'       => "ALTER TABLE config ADD COLUMN IF NOT EXISTS erp_sync_cursor INTEGER NOT NULL DEFAULT 0",

    // Clasificación desde el ERP: categorías y subcategorías con su código del ERP.
    'categorias_codigo_erp'        => "ALTER TABLE categorias ADD COLUMN IF NOT EXISTS codigo_erp VARCHAR(50) DEFAULT NULL",
    'categorias_codigo_erp_idx'    => "CREATE UNIQUE INDEX IF NOT EXISTS categorias_tienda_codigo_erp_idx ON categorias (tienda_id, codigo_erp) WHERE codigo_erp IS NOT NULL",
    'subcategorias_table'          => "CREATE TABLE IF NOT EXISTS subcategorias (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        categoria_id INTEGER NOT NULL REFERENCES categorias(id) ON DELETE CASCADE,
        nombre VARCHAR(150) NOT NULL,
        codigo_erp VARCHAR(50) DEFAULT NULL,
        activo BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT NOW()
    )",
    'subcategorias_codigo_erp_idx' => "CREATE UNIQUE INDEX IF NOT EXISTS subcategorias_tienda_codigo_erp_idx ON subcategorias (tienda_id, codigo_erp) WHERE codigo_erp IS NOT NULL",
    'productos_subcategoria_id'    => "ALTER TABLE productos ADD COLUMN IF NOT EXISTS subcategoria_id INTEGER DEFAULT NULL REFERENCES subcategorias(id) ON DELETE SET NULL",

    // API de fidelización (ERP FOXSOFT): URL base y token de la conexión.
    'config_fidelizacion_api_url'   => "ALTER TABLE config ADD COLUMN IF NOT EXISTS fidelizacion_api_url TEXT NOT NULL DEFAULT ''",
    'config_fidelizacion_api_token' => "ALTER TABLE config ADD COLUMN IF NOT EXISTS fidelizacion_api_token TEXT NOT NULL DEFAULT ''",

    // Google Analytics 4: ID de medición (G-XXXXXXXXXX). Vacío = sin analítica.
    'config_google_analytics_id'    => "ALTER TABLE config ADD COLUMN IF NOT EXISTS google_analytics_id VARCHAR(30) NOT NULL DEFAULT ''",
    'config_factiliza_token'        => "ALTER TABLE config ADD COLUMN IF NOT EXISTS factiliza_token TEXT NOT NULL DEFAULT ''",
    'config_smtp_host'              => "ALTER TABLE config ADD COLUMN IF NOT EXISTS smtp_host VARCHAR(120) NOT NULL DEFAULT ''",
    'config_smtp_port'              => "ALTER TABLE config ADD COLUMN IF NOT EXISTS smtp_port VARCHAR(5) NOT NULL DEFAULT '587'",
    'config_smtp_user'              => "ALTER TABLE config ADD COLUMN IF NOT EXISTS smtp_user VARCHAR(150) NOT NULL DEFAULT ''",
    'config_smtp_pass'              => "ALTER TABLE config ADD COLUMN IF NOT EXISTS smtp_pass TEXT NOT NULL DEFAULT ''",
    'config_smtp_from'              => "ALTER TABLE config ADD COLUMN IF NOT EXISTS smtp_from VARCHAR(150) NOT NULL DEFAULT ''",
    'config_smtp_from_nombre'       => "ALTER TABLE config ADD COLUMN IF NOT EXISTS smtp_from_nombre VARCHAR(120) NOT NULL DEFAULT ''",
    'config_portal_foto_1'          => "ALTER TABLE config ADD COLUMN IF NOT EXISTS portal_foto_1_path VARCHAR(255) NOT NULL DEFAULT ''",
    'config_portal_foto_2'          => "ALTER TABLE config ADD COLUMN IF NOT EXISTS portal_foto_2_path VARCHAR(255) NOT NULL DEFAULT ''",
    'config_politica_datos'         => "ALTER TABLE config ADD COLUMN IF NOT EXISTS portal_politica_datos TEXT NOT NULL DEFAULT ''",
    'clientes_ultimo_ingreso'       => "ALTER TABLE clientes ADD COLUMN IF NOT EXISTS ultimo_ingreso TIMESTAMP NULL DEFAULT NULL",
    'clientes_ingresos'             => "ALTER TABLE clientes ADD COLUMN IF NOT EXISTS ingresos INTEGER NOT NULL DEFAULT 0",
    'clientes_ultima_actividad'     => "ALTER TABLE clientes ADD COLUMN IF NOT EXISTS ultimo_actividad TIMESTAMP NULL DEFAULT NULL",

    // Verificación del correo en el registro: código de 6 dígitos guardado cifrado.
    'verificaciones_correo_table'   => "CREATE TABLE IF NOT EXISTS verificaciones_correo (
        id SERIAL PRIMARY KEY,
        tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
        email VARCHAR(150) NOT NULL,
        codigo_hash VARCHAR(255) NOT NULL,
        intentos INTEGER NOT NULL DEFAULT 0,
        expira_at TIMESTAMP NOT NULL,
        usado_at TIMESTAMP DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT NOW()
    )",
    'verificaciones_correo_idx'     => "CREATE INDEX IF NOT EXISTS verificaciones_correo_email_idx ON verificaciones_correo (tienda_id, email, created_at)",

    // Cliente: apellidos separados, fecha de nacimiento (como la API de fidelización) y código del ERP.
    'clientes_apellido_paterno'     => "ALTER TABLE clientes ADD COLUMN IF NOT EXISTS apellido_paterno VARCHAR(50) DEFAULT NULL",
    'clientes_apellido_materno'     => "ALTER TABLE clientes ADD COLUMN IF NOT EXISTS apellido_materno VARCHAR(50) DEFAULT NULL",
    'clientes_fecha_nacimiento'     => "ALTER TABLE clientes ADD COLUMN IF NOT EXISTS fecha_nacimiento DATE DEFAULT NULL",
    'clientes_codigo_erp'           => "ALTER TABLE clientes ADD COLUMN IF NOT EXISTS codigo_erp CHAR(10) DEFAULT NULL",
    'clientes_codigo_erp_idx'       => "CREATE UNIQUE INDEX IF NOT EXISTS clientes_codigo_erp_unico ON clientes (codigo_erp) WHERE codigo_erp IS NOT NULL",
];

foreach ($migraciones as $nombre => $sql) {
    try {
        $pdo->exec($sql);
        echo "<div class=\"ok\">✓ <strong>$nombre</strong> aplicada correctamente</div>";
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'already exists')) {
            echo "<div class=\"skip\">— <strong>$nombre</strong> ya existe, omitida</div>";
        } else {
            echo "<div class=\"err\">✗ <strong>$nombre</strong>: " . htmlspecialchars($e->getMessage()) . "</div>";
        }
    }
}

echo '<p><a href="' . BASE_URL . '/">→ Ir a la tienda</a> &nbsp;|&nbsp; <a href="' . BASE_URL . '/admin/">→ Panel admin</a></p>';
echo '</body></html>';
