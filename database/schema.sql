-- ============================================================
-- SELVADIGITAL ECOMMERCE — Schema PostgreSQL
-- Base de datos: selvadigital
-- ============================================================

-- Tiendas (multi-tenant): cada negocio alojado en esta instalación,
-- identificado por el hostname con el que llega la petición (dominio
-- propio o subdominio, ambos caben en la misma columna).
CREATE TABLE IF NOT EXISTS tiendas (
    id SERIAL PRIMARY KEY,
    slug VARCHAR(100) UNIQUE NOT NULL,
    hostname VARCHAR(255) UNIQUE NOT NULL,
    activo BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT NOW()
);

-- Admin del sistema
CREATE TABLE IF NOT EXISTS admin_usuarios (
    id SERIAL PRIMARY KEY,
    tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
    nombre VARCHAR(100) NOT NULL,
    email VARCHAR(150) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    activo BOOLEAN DEFAULT TRUE,
    rol VARCHAR(20) NOT NULL DEFAULT 'admin' CHECK (rol IN ('admin','cajero')),
    created_at TIMESTAMP DEFAULT NOW(),
    UNIQUE(tienda_id, email)
);

-- Bitácora de acciones sensibles (solo inserción)
CREATE TABLE IF NOT EXISTS auditoria_eventos (
    id SERIAL PRIMARY KEY,
    tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
    admin_id INTEGER REFERENCES admin_usuarios(id),
    accion VARCHAR(40) NOT NULL,
    entidad VARCHAR(40) NOT NULL,
    entidad_id INTEGER,
    detalle TEXT DEFAULT '',
    created_at TIMESTAMP DEFAULT NOW()
);

-- Clientes registrados
CREATE TABLE IF NOT EXISTS clientes (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    apellidos VARCHAR(100) DEFAULT '',
    dni VARCHAR(15) DEFAULT '',
    email VARCHAR(150) UNIQUE NOT NULL,
    celular VARCHAR(20) DEFAULT '',
    direccion TEXT DEFAULT '',
    distrito VARCHAR(100) DEFAULT '',
    ciudad VARCHAR(100) DEFAULT 'Lima',
    password_hash VARCHAR(255) NOT NULL,
    activo BOOLEAN DEFAULT TRUE,
    puntos_saldo INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT NOW()
);

CREATE UNIQUE INDEX IF NOT EXISTS clientes_dni_unico ON clientes (dni) WHERE dni <> '';

-- Empresas de envío
CREATE TABLE IF NOT EXISTS empresas_envio (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    descripcion TEXT DEFAULT '',
    precio DECIMAL(10,2) NOT NULL DEFAULT 0,
    activo BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT NOW()
);

-- Pedidos
CREATE TABLE IF NOT EXISTS pedidos (
    id SERIAL PRIMARY KEY,
    codigo VARCHAR(30) UNIQUE NOT NULL,
    cliente_id INTEGER REFERENCES clientes(id),
    empresa_envio_id INTEGER REFERENCES empresas_envio(id),
    empresa_envio_nombre VARCHAR(100) DEFAULT '',
    costo_envio DECIMAL(10,2) DEFAULT 0,
    subtotal DECIMAL(10,2) NOT NULL DEFAULT 0,
    total DECIMAL(10,2) NOT NULL DEFAULT 0,
    metodo_pago VARCHAR(50) DEFAULT '',
    cliente_dni VARCHAR(15) DEFAULT '',
    estado VARCHAR(30) DEFAULT 'pendiente',
    direccion_entrega TEXT DEFAULT '',
    notas TEXT DEFAULT '',
    whatsapp_notificado BOOLEAN DEFAULT FALSE,
    -- Comprobante emitido por el proveedor de facturación
    comprobante_tipo VARCHAR(20) DEFAULT '',
    comprobante_numero VARCHAR(50) DEFAULT '',
    comprobante_url TEXT DEFAULT '',
    comprobante_estado VARCHAR(20) DEFAULT '',
    comprobante_error TEXT DEFAULT '',
    -- Programa de puntos
    puntos_ganados INTEGER DEFAULT 0,
    puntos_estado VARCHAR(20) DEFAULT '',
    cupon_codigo VARCHAR(30) DEFAULT '',
    cupon_descuento DECIMAL(10,2) DEFAULT 0,
    created_at TIMESTAMP DEFAULT NOW(),
    updated_at TIMESTAMP DEFAULT NOW()
);

-- Detalle de pedidos (snapshot al momento de la compra)
CREATE TABLE IF NOT EXISTS pedido_detalles (
    id SERIAL PRIMARY KEY,
    pedido_id INTEGER REFERENCES pedidos(id) ON DELETE CASCADE,
    producto_id INTEGER NOT NULL,
    producto_nombre VARCHAR(200) NOT NULL,
    producto_codigo VARCHAR(50) DEFAULT '',
    precio_unitario DECIMAL(10,2) NOT NULL,
    cantidad INTEGER NOT NULL DEFAULT 1,
    subtotal DECIMAL(10,2) NOT NULL,
    imagen_url TEXT DEFAULT ''
);

-- Overrides de productos (imagen, visibilidad, precio personalizado, nombre)
-- Obsoleta desde que el catálogo es local (ver `productos` más abajo), se
-- deja para no perder datos históricos pero ya no la usa ningún código.
CREATE TABLE IF NOT EXISTS productos_override (
    producto_id INTEGER PRIMARY KEY,
    publicado BOOLEAN DEFAULT TRUE,
    imagen_path TEXT DEFAULT '',
    precio_override DECIMAL(10,2),
    nombre_override VARCHAR(200) DEFAULT '',
    updated_at TIMESTAMP DEFAULT NOW()
);

-- Categorías locales del catálogo propio (por tienda)
CREATE TABLE IF NOT EXISTS categorias (
    id SERIAL PRIMARY KEY,
    tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
    nombre VARCHAR(150) NOT NULL,
    activo BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT NOW(),
    UNIQUE(tienda_id, nombre)
);

-- Catálogo propio de productos (independiente de sistemas externos, por tienda)
CREATE TABLE IF NOT EXISTS productos (
    id SERIAL PRIMARY KEY,
    tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
    nombre VARCHAR(200) NOT NULL,
    codigo VARCHAR(50) DEFAULT '',
    -- Descripción TÉCNICA del producto (distinta del "nombre", que es la
    -- descripción/título comercial que se ve en catálogo y listas de precios).
    descripcion TEXT DEFAULT '',
    precio DECIMAL(10,2) NOT NULL DEFAULT 0,
    stock INTEGER NOT NULL DEFAULT 0,
    categoria_id INTEGER REFERENCES categorias(id) ON DELETE SET NULL,
    imagen_path TEXT DEFAULT '',
    activo BOOLEAN DEFAULT TRUE,
    -- Etiquetas de búsqueda (uso interno, no se muestran al cliente): array JSON de strings, ej. ["limpieza","cuidado del hogar"]
    etiquetas TEXT DEFAULT '[]',
    -- Costeo interno (uso admin, nunca visible al público): a partir de
    -- costo_actual + lista_porcentaje se recalcula "precio" en cada guardado.
    marca VARCHAR(100) DEFAULT '',
    um VARCHAR(20) DEFAULT '',
    costo_anterior DECIMAL(10,4) NOT NULL DEFAULT 0,
    costo_actual DECIMAL(10,4) NOT NULL DEFAULT 0,
    -- DECIMAL(12,2): con costo casi cero, el % de margen puede dispararse a
    -- millones (ej. costo 0.01 y precio 1.5 = 14900%) — matemáticamente
    -- correcto aunque poco útil para mostrar, pero no debe romper el guardado.
    minimo_porcentaje DECIMAL(12,2) NOT NULL DEFAULT 0,
    lista_porcentaje DECIMAL(12,2) NOT NULL DEFAULT 0,
    -- Precio mínimo de venta = costo_actual × (1 + minimo_porcentaje / 100)
    precio_minimo DECIMAL(10,2) NOT NULL DEFAULT 0,
    -- Código de barras (EAN), columna "Catálogo" del listado de precios
    codigo_barras VARCHAR(50) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT NOW(),
    updated_at TIMESTAMP DEFAULT NOW()
);

-- Imágenes adicionales de un producto (además de productos.imagen_path, que
-- sigue siendo la principal) — hasta 4 más, 5 en total, se valida en el admin.
CREATE TABLE IF NOT EXISTS producto_imagenes (
    id SERIAL PRIMARY KEY,
    producto_id INTEGER NOT NULL REFERENCES productos(id) ON DELETE CASCADE,
    imagen_path TEXT NOT NULL,
    orden INTEGER DEFAULT 0,
    created_at TIMESTAMP DEFAULT NOW()
);

-- Ficha técnica: filas libres nombre/valor por producto (ej: Peso, Tamaño,
-- Color, Lote...) — sin plantilla fija, el admin define y renombra los campos.
CREATE TABLE IF NOT EXISTS producto_ficha_tecnica (
    id SERIAL PRIMARY KEY,
    producto_id INTEGER NOT NULL REFERENCES productos(id) ON DELETE CASCADE,
    nombre_campo VARCHAR(100) NOT NULL,
    valor VARCHAR(500) NOT NULL DEFAULT '',
    orden INTEGER DEFAULT 0
);

-- Trabaja con nosotros: postulaciones (nombre, DNI, teléfono, CV) por tienda
CREATE TABLE IF NOT EXISTS postulaciones (
    id SERIAL PRIMARY KEY,
    tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
    nombre VARCHAR(150) NOT NULL,
    dni VARCHAR(15) NOT NULL,
    telefono VARCHAR(20) NOT NULL,
    cv_path TEXT NOT NULL,
    estado VARCHAR(20) NOT NULL DEFAULT 'nueva',
    created_at TIMESTAMP DEFAULT NOW()
);

-- Campañas: códigos de descuento públicos con fecha (no requieren login ni
-- cliente asociado, a diferencia de los cupones de puntos de fidelización)
CREATE TABLE IF NOT EXISTS campanas (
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
);

-- Configuración general (una fila por tienda, el id ES el id de la tienda)
CREATE TABLE IF NOT EXISTS config (
    id INTEGER PRIMARY KEY REFERENCES tiendas(id),
    -- Tienda
    nombre_tienda VARCHAR(200) DEFAULT 'Mi Tienda Online',
    descripcion TEXT DEFAULT '',
    logo_path TEXT DEFAULT '',
    color_primary VARCHAR(7) DEFAULT '#dc2626',
    -- Franja de anuncio sobre el header
    anuncio_texto TEXT DEFAULT '',
    anuncio_activo BOOLEAN DEFAULT FALSE,
    -- WhatsApp
    whatsapp_numero VARCHAR(20) DEFAULT '',
    whatsapp_mensaje TEXT DEFAULT 'Hola! Realizé el pedido {codigo} por S/ {total}. Adjunto mi comprobante de pago.',
    -- Yape
    yape_numero VARCHAR(20) DEFAULT '',
    yape_titular VARCHAR(100) DEFAULT '',
    yape_qr_path TEXT DEFAULT '',
    -- Plin
    plin_numero VARCHAR(20) DEFAULT '',
    plin_titular VARCHAR(100) DEFAULT '',
    plin_qr_path TEXT DEFAULT '',
    -- Banco / Billetera digital
    banco_nombre VARCHAR(100) DEFAULT '',
    banco_cuenta VARCHAR(50) DEFAULT '',
    banco_cci VARCHAR(50) DEFAULT '',
    banco_titular VARCHAR(100) DEFAULT '',
    billetera_qr_path TEXT DEFAULT '',
    -- Conexión Farmacia API
    farmacia_api_url TEXT DEFAULT 'http://localhost/farmacia/modules/ecommerce/api.php',
    farmacia_schema VARCHAR(100) DEFAULT '',
    modo_productos VARCHAR(20) DEFAULT 'api',
    -- Facturación electrónica (proveedor conectable vía API)
    facturacion_activo BOOLEAN DEFAULT FALSE,
    facturacion_proveedor VARCHAR(100) DEFAULT '',
    facturacion_api_url TEXT DEFAULT '',
    facturacion_api_token TEXT DEFAULT '',
    facturacion_ruc_emisor VARCHAR(20) DEFAULT '',
    -- Programa de puntos
    puntos_activo BOOLEAN DEFAULT FALSE,
    puntos_por_sol DECIMAL(10,2) DEFAULT 1.00,
    -- Mostrar cantidades exactas de stock en la tienda pública (si está
    -- apagado, sigue bloqueando la compra cuando stock=0, solo se ocultan
    -- los números exactos de "X disponibles"/"Últimas X unidades")
    mostrar_stock BOOLEAN DEFAULT TRUE,
    -- Modo tienda: TRUE = e-commerce (carrito activo), FALSE = catálogo
    -- electrónico (sin compra, cada producto muestra botón "Consultar por
    -- WhatsApp", carrito/checkout/confirmación redirigen al home y crear_pedido
    -- en api/ responde 403 aunque alguien lo invoque directo)
    carrito_activo BOOLEAN DEFAULT TRUE,
    -- Origen de las compras de tienda física: manual (Compras en tienda / API ERP)
    -- o crm (solo cargas del CRM; pasa a crm con la primera carga)
    fuente_compras_tienda VARCHAR(10) NOT NULL DEFAULT 'manual' CHECK (fuente_compras_tienda IN ('manual','crm')),
    updated_at TIMESTAMP DEFAULT NOW()
);

-- Bloqueo temporal de login tras intentos fallidos (fuerza bruta)
CREATE TABLE IF NOT EXISTS login_intentos (
    id SERIAL PRIMARY KEY,
    clave VARCHAR(255) UNIQUE NOT NULL,
    intentos INTEGER NOT NULL DEFAULT 0,
    bloqueado_hasta TIMESTAMP DEFAULT NULL,
    updated_at TIMESTAMP DEFAULT NOW()
);

-- Promociones: seleccionan productos existentes para destacarlos en Inicio
-- (no cambian el precio, solo agrupan/visibilizan) — por tienda.
CREATE TABLE IF NOT EXISTS promociones (
    id SERIAL PRIMARY KEY,
    tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
    nombre VARCHAR(150) NOT NULL,
    activo BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS promocion_productos (
    id SERIAL PRIMARY KEY,
    promocion_id INTEGER NOT NULL REFERENCES promociones(id) ON DELETE CASCADE,
    producto_id INTEGER NOT NULL REFERENCES productos(id) ON DELETE CASCADE,
    orden INTEGER DEFAULT 0,
    UNIQUE(promocion_id, producto_id)
);

-- Banners pop-up: modal al entrar a la web (distinto del slider de abajo).
-- 1 banner activo por tienda se muestra como ventana centrada con imagen y
-- un botón opcional con enlace. Se recuerda cerrado en localStorage por id,
-- así que al publicar un banner nuevo (id distinto) vuelve a aparecer.
CREATE TABLE IF NOT EXISTS banners_popup (
    id SERIAL PRIMARY KEY,
    tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
    imagen_path TEXT NOT NULL,
    enlace_url TEXT DEFAULT '',
    enlace_label VARCHAR(50) DEFAULT '',
    activo BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT NOW()
);

-- Banners flotantes: modal con imagen + formulario de captura de leads
-- (nombre, email, etc.). A cambio de suscribirse, el visitante recibe el
-- código de una campaña (fila de `campanas`) para usar en checkout. Si hay
-- un banner flotante activo y un pop-up simple activo a la vez, el flotante
-- tiene prioridad.
CREATE TABLE IF NOT EXISTS banners_flotantes (
    id SERIAL PRIMARY KEY,
    tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
    titulo VARCHAR(200) NOT NULL,
    subtitulo VARCHAR(300) DEFAULT '',
    imagen_path TEXT DEFAULT '',
    color_fondo VARCHAR(7) DEFAULT '#fcd34d',
    color_texto VARCHAR(7) DEFAULT '#1e293b',
    campana_id INTEGER REFERENCES campanas(id) ON DELETE SET NULL,
    boton_texto VARCHAR(50) DEFAULT 'Enviar',
    mensaje_exito VARCHAR(300) DEFAULT '¡Gracias por suscribirte! Usa este código en tu primera compra:',
    mostrar_nombre BOOLEAN DEFAULT TRUE,
    mostrar_apellido BOOLEAN DEFAULT TRUE,
    mostrar_celular BOOLEAN DEFAULT FALSE,
    mostrar_genero BOOLEAN DEFAULT FALSE,
    mostrar_cumpleanos BOOLEAN DEFAULT FALSE,
    activo BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS banners_flotantes_leads (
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
);

-- Banners del slider de inicio (por tienda)
CREATE TABLE IF NOT EXISTS banners (
    id SERIAL PRIMARY KEY,
    tienda_id INTEGER NOT NULL REFERENCES tiendas(id),
    imagen_path TEXT NOT NULL,
    titulo VARCHAR(200) DEFAULT '',
    subtitulo VARCHAR(300) DEFAULT '',
    enlace VARCHAR(500) DEFAULT '',
    orden INTEGER DEFAULT 0,
    activo BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT NOW()
);

-- Programa de puntos: movimientos (ledger/auditoría de saldo por cliente)
CREATE TABLE IF NOT EXISTS puntos_movimientos (
    id SERIAL PRIMARY KEY,
    cliente_id INTEGER NOT NULL REFERENCES clientes(id),
    tipo VARCHAR(20) NOT NULL, -- 'ganado' | 'canjeado' | 'revertido' | 'ajuste_admin' | 'saldo_crm'
    puntos INTEGER NOT NULL,   -- con signo
    pedido_id INTEGER REFERENCES pedidos(id),
    recompensa_id INTEGER,
    nota TEXT DEFAULT '',
    admin_id INTEGER REFERENCES admin_usuarios(id),
    created_at TIMESTAMP DEFAULT NOW()
);

-- Programa de puntos: catálogo de recompensas canjeables (admin)
CREATE TABLE IF NOT EXISTS puntos_recompensas (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(150) NOT NULL,
    tipo VARCHAR(20) NOT NULL, -- 'monto' | 'porcentaje'
    valor DECIMAL(10,2) NOT NULL,
    costo_puntos INTEGER NOT NULL,
    compra_minima DECIMAL(10,2) DEFAULT 0,
    vigencia_dias INTEGER DEFAULT 0,
    activo BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT NOW()
);

-- Programa de puntos: cupones generados al canjear una recompensa
-- (snapshot de la recompensa al momento del canje, igual que pedido_detalles)
CREATE TABLE IF NOT EXISTS puntos_cupones (
    id SERIAL PRIMARY KEY,
    codigo VARCHAR(30) UNIQUE NOT NULL,
    cliente_id INTEGER NOT NULL REFERENCES clientes(id),
    recompensa_id INTEGER,
    recompensa_nombre VARCHAR(150) NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    valor DECIMAL(10,2) NOT NULL,
    compra_minima DECIMAL(10,2) DEFAULT 0,
    puntos_gastados INTEGER NOT NULL,
    estado VARCHAR(20) DEFAULT 'activo', -- 'activo' | 'usado' | 'vencido'
    pedido_id INTEGER REFERENCES pedidos(id),
    expira_at TIMESTAMP,
    created_at TIMESTAMP DEFAULT NOW(),
    used_at TIMESTAMP
);

-- Padrón del CRM (spec clientes-crm-puntos §5.2): cada carga es una instantánea
-- del importe acumulado por DNI a una fecha de corte; solo se insertan.
CREATE TABLE IF NOT EXISTS crm_cargas (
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
);

-- Una fila por DNI del CRM (por tienda)
CREATE TABLE IF NOT EXISTS crm_clientes (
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
);

CREATE INDEX IF NOT EXISTS crm_clientes_estado_idx ON crm_clientes (tienda_id, estado);
CREATE INDEX IF NOT EXISTS crm_clientes_cliente_idx ON crm_clientes (cliente_id) WHERE cliente_id IS NOT NULL;

-- Tramos de puntos por DNI: uno por carga que aumentó su importe
CREATE TABLE IF NOT EXISTS crm_saldos (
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
);

CREATE INDEX IF NOT EXISTS crm_saldos_carga_idx ON crm_saldos (carga_id);

-- Movimiento que acreditó un tramo del CRM (tipo saldo_crm); uno por tramo
ALTER TABLE puntos_movimientos ADD COLUMN IF NOT EXISTS crm_saldo_id INTEGER REFERENCES crm_saldos(id);
CREATE UNIQUE INDEX IF NOT EXISTS puntos_movimientos_crm_saldo_unico ON puntos_movimientos (crm_saldo_id) WHERE tipo = 'saldo_crm';

-- Datos por defecto

-- Tienda por defecto (instalación local / primer negocio)
INSERT INTO tiendas (slug, hostname) VALUES ('default', 'localhost') ON CONFLICT (hostname) DO NOTHING;

INSERT INTO config (id) VALUES ((SELECT id FROM tiendas WHERE hostname = 'localhost')) ON CONFLICT (id) DO NOTHING;

-- Admin por defecto: admin / admin123
INSERT INTO admin_usuarios (tienda_id, nombre, email, password_hash)
VALUES ((SELECT id FROM tiendas WHERE hostname = 'localhost'), 'Administrador', 'admin', '$2y$10$tCq8.q6YA.MXRTqCMmXsy.nxbAK7dGpLSKvRBWmn.LXgzd6rgY0iy')
ON CONFLICT (tienda_id, email) DO NOTHING;

-- Empresas de envío de ejemplo
INSERT INTO empresas_envio (nombre, descripcion, precio) VALUES
    ('Media Empresa 1', 'Envío estándar', 15.00),
    ('Media Empresa 2', 'Envío express', 25.00)
ON CONFLICT DO NOTHING;
