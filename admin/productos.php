<?php
$adminPage  = 'productos';
$adminTitle = 'Productos';
require_once __DIR__ . '/includes/header.php';

$pdo = getDB();

// ── Pestañas de esta pantalla (lista vs. config de API ERP) ──
$tab = in_array($_GET['tab'] ?? '', ['categorias', 'api'], true) ? $_GET['tab'] : 'lista';
$apiOk  = '';
$apiErr = '';

// ── Pestaña "Categorías": alta/edición y baja (antes en admin/categorias.php) ──
$catOk  = '';
$catErr = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_categoria'])) {
    $id     = intval($_POST['categoria_id'] ?? 0);
    $nombre = trim($_POST['nombre'] ?? '');
    $activo = isset($_POST['activo']) ? 't' : 'f';

    if (!$nombre) {
        $catErr = 'El nombre es requerido.';
    } else {
        $dup = $pdo->prepare('SELECT id FROM categorias WHERE LOWER(nombre) = LOWER(?) AND id != ? AND tienda_id = ?');
        $dup->execute([$nombre, $id, TIENDA_ID]);
        if ($dup->fetch()) {
            $catErr = 'Ya existe una categoría con ese nombre.';
        } elseif ($id) {
            $pdo->prepare('UPDATE categorias SET nombre = ?, activo = ? WHERE id = ? AND tienda_id = ?')->execute([$nombre, $activo, $id, TIENDA_ID]);
            $catOk = 'Categoría actualizada.';
        } else {
            $pdo->prepare('INSERT INTO categorias (tienda_id, nombre, activo) VALUES (?, ?, ?)')->execute([TIENDA_ID, $nombre, $activo]);
            $catOk = 'Categoría creada.';
        }
    }
}
// Eliminar (bloqueado si tiene productos)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['del']) && is_numeric($_POST['del'])) {
    $id = intval($_POST['del']);
    $total = $pdo->prepare('SELECT COUNT(*) FROM productos WHERE categoria_id = ? AND tienda_id = ?');
    $total->execute([$id, TIENDA_ID]);
    if ($total->fetchColumn() > 0) {
        $catErr = 'No se puede eliminar: hay productos usando esta categoría.';
    } else {
        $pdo->prepare('DELETE FROM categorias WHERE id = ? AND tienda_id = ?')->execute([$id, TIENDA_ID]);
        header('Location: ' . BASE_URL . '/admin/productos.php?tab=categorias&ok=1');
        exit;
    }
}
if (isset($_GET['ok'])) $catOk = 'Categoría eliminada.';

// POST handlers de la pestaña "Configurar Api". El check CSRF corre en
// admin/includes/header.php para todo POST, no hace falta validarlo aquí.
$accionApi = $_POST['accion_api'] ?? '';
// Guardar la config de polling saliente (sync desde API externa del ERP).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $accionApi === 'guardar_sync_config') {
    $url       = trim($_POST['sync_url'] ?? '');
    $token     = trim($_POST['sync_token'] ?? '');
    $almacen   = trim(mb_substr($_POST['sync_almacen'] ?? '', 0, 50));
    $intervalo = max(5, min(1440, intval($_POST['sync_intervalo'] ?? 60))); // 5 min a 24 h
    $activo    = isset($_POST['sync_activo']) ? 't' : 'f';

    // Validar URL si está activado (si está desactivado permitimos guardar vacío)
    if ($activo === 't' && $url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) {
        setFlashToast('La URL del ERP no es válida.', 'error');
    } elseif ($activo === 't' && $url === '') {
        setFlashToast('Para activar la sincronización hay que configurar la URL.', 'error');
    } else {
        $pdo->prepare('UPDATE config SET erp_sync_url=?, erp_sync_token=?, erp_sync_almacen=?, erp_sync_intervalo_min=?, erp_sync_activo=?, updated_at=NOW() WHERE id=?')
            ->execute([$url, $token, $almacen, $intervalo, $activo, TIENDA_ID]);
        setFlashToast('Configuración de sincronización guardada.', 'success');
    }
    header('Location: ' . BASE_URL . '/admin/productos.php?tab=api'); exit;
}

// Config de sync del ERP. Solo se consulta cuando estamos en la pestaña api.
$syncCfg  = ['erp_sync_url'=>'', 'erp_sync_token'=>'', 'erp_sync_almacen'=>'', 'erp_sync_intervalo_min'=>60, 'erp_sync_activo'=>false, 'erp_sync_ultimo_at'=>null, 'erp_sync_ultimo_resultado'=>''];
if ($tab === 'api') {
    $t = $pdo->prepare('SELECT erp_sync_url, erp_sync_token, erp_sync_almacen, erp_sync_intervalo_min, erp_sync_activo, erp_sync_ultimo_at, erp_sync_ultimo_resultado FROM config WHERE id = ?');
    $t->execute([TIENDA_ID]);
    $row = $t->fetch() ?: [];
    foreach ($syncCfg as $k => $_) if (isset($row[$k])) $syncCfg[$k] = $row[$k];
}

// ── Filtros (server-side: con miles de productos no se puede cargar todo y filtrar en JS) ──
$fBuscar = trim($_GET['buscar'] ?? '');
$fCat    = trim($_GET['cat'] ?? '');
$fEstado = trim($_GET['estado'] ?? '');
$porPagina = 20;
$pagina    = max(1, intval($_GET['pagina'] ?? 1));

$where  = ['p.tienda_id = ?'];
$params = [TIENDA_ID];
if ($fBuscar !== '') {
    $where[]  = '(p.nombre ILIKE ? OR p.codigo ILIKE ? OR p.codigo_barras ILIKE ?)';
    $params[] = "%$fBuscar%";
    $params[] = "%$fBuscar%";
    $params[] = "%$fBuscar%";
}
if ($fCat !== '') {
    $where[]  = 'c.nombre = ?';
    $params[] = $fCat;
}
if ($fEstado === 'activo')   $where[] = 'p.activo = TRUE';
elseif ($fEstado === 'inactivo') $where[] = 'p.activo = FALSE';
$whereSql = implode(' AND ', $where);

$totalStmt = $pdo->prepare("SELECT COUNT(*) FROM productos p LEFT JOIN categorias c ON c.id = p.categoria_id WHERE $whereSql");
$totalStmt->execute($params);
$totalFiltrados = (int) $totalStmt->fetchColumn();
$totalPaginas   = max(1, (int) ceil($totalFiltrados / $porPagina));
if ($pagina > $totalPaginas) $pagina = $totalPaginas;
$offset = ($pagina - 1) * $porPagina;

$productosStmt = $pdo->prepare("
    SELECT p.*, c.nombre AS categoria
    FROM productos p
    LEFT JOIN categorias c ON c.id = p.categoria_id
    WHERE $whereSql
    ORDER BY p.nombre ASC
    LIMIT $porPagina OFFSET $offset
");
$productosStmt->execute($params);
$productos = $productosStmt->fetchAll();

$categoriasStmt = $pdo->prepare('SELECT id, nombre FROM categorias WHERE tienda_id = ? ORDER BY nombre ASC');
$categoriasStmt->execute([TIENDA_ID]);
$categorias = $categoriasStmt->fetchAll();

$stmtTotales = $pdo->prepare('SELECT COUNT(*) AS total, COUNT(*) FILTER (WHERE activo) AS activos FROM productos WHERE tienda_id = ?');
$stmtTotales->execute([TIENDA_ID]);
$totales = $stmtTotales->fetch();
$totalGeneral   = (int) $totales['total'];
$totalActivos   = (int) $totales['activos'];
$totalInactivos = $totalGeneral - $totalActivos;

// Construye la query string de paginación preservando los filtros activos
function paginaUrl(int $n, string $buscar, string $cat, string $estado): string {
    $q = ['pagina' => $n];
    if ($buscar !== '') $q['buscar'] = $buscar;
    if ($cat !== '')    $q['cat']    = $cat;
    if ($estado !== '') $q['estado'] = $estado;
    return '?' . http_build_query($q);
}
?>

<div class="admin-topbar">
    <div>
        <h1 class="admin-page-title"><i class="fas fa-box"></i> Productos</h1>
        <?php if ($tab === 'lista'): ?>
        <p style="color:var(--text-muted);font-size:.83rem;margin-top:2px">
            <?= $totalGeneral ?> productos · <span style="color:var(--success)"><?= $totalActivos ?> activos</span> · <span style="color:var(--text-muted)"><?= $totalInactivos ?> inactivos</span>
            <?php if ($fBuscar !== '' || $fCat !== '' || $fEstado !== ''): ?>
            · <?= $totalFiltrados ?> coinciden con el filtro
            <?php endif; ?>
        </p>
        <?php else: ?>
        <p style="color:var(--text-muted);font-size:.83rem;margin-top:2px">
            Credenciales para que un sistema externo (ERP, app móvil, etc.) actualice costos, precios y stock.
        </p>
        <?php endif; ?>
    </div>
    <?php if ($tab === 'lista'): ?>
    <div style="display:flex;gap:10px">
        <button onclick="toggleTodos(true)" class="btn btn-secondary" style="font-size:.83rem"><i class="fas fa-eye"></i> Activar todos</button>
        <button onclick="toggleTodos(false)" class="btn btn-secondary" style="font-size:.83rem"><i class="fas fa-eye-slash"></i> Desactivar todos</button>
        <a href="<?= BASE_URL ?>/admin/importar-productos.php" class="btn btn-secondary" style="font-size:.83rem"><i class="fas fa-file-import"></i> Importar productos</a>
        <button onclick="abrirNuevo()" class="btn btn-primary" style="font-size:.83rem"><i class="fas fa-plus"></i> Nuevo producto</button>
    </div>
    <?php endif; ?>
</div>

<!-- Pestañas -->
<div style="display:flex;gap:4px;border-bottom:2px solid var(--border);margin:0 0 20px 0">
    <?php foreach ([['lista','fa-table-list','Productos'], ['categorias','fa-tags','Categorías'], ['api','fa-plug','Configurar Api']] as [$t, $ico, $lbl]): ?>
    <a href="?tab=<?= $t ?>" style="padding:10px 16px;text-decoration:none;font-size:.85rem;font-weight:600;border-bottom:2px solid <?= $tab === $t ? 'var(--primary)' : 'transparent' ?>;margin-bottom:-2px;color:<?= $tab === $t ? 'var(--primary)' : 'var(--text-muted)' ?>">
        <i class="fas <?= $ico ?>"></i> <?= $lbl ?>
    </a>
    <?php endforeach; ?>
</div>

<?php if ($tab === 'api'): ?>
<!-- Card 2: Sincronización SALIENTE (tu tienda consulta a la API del ERP cada N min) -->
<div class="card" style="margin-top:20px">
    <div class="card-title"><i class="fas fa-arrows-rotate"></i> Sincronización automática desde el ERP</div>
    <p style="color:var(--text-muted);font-size:.85rem;margin-bottom:16px">
        Tu tienda consulta periódicamente la API del ERP para actualizar el stock de los productos cuyo código coincide.
        El cron del servidor dispara la sincronización; este formulario define cada cuánto y con qué credenciales.
    </p>

<?php $syncBloqueado = !empty($syncCfg['erp_sync_url']); // con config guardada, el formulario arranca bloqueado ?>
    <form method="POST" id="form-sync">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
        <input type="hidden" name="accion_api" value="guardar_sync_config">

        <div class="form-group">
            <label class="form-label">URL del endpoint del ERP</label>
            <input type="url" name="sync_url" id="sync-url" class="form-control" <?= $syncBloqueado ? 'disabled' : '' ?> placeholder="https://pruebas.wintacsac.com/api/prueba/articulos/buscar"
                   value="<?= htmlspecialchars($syncCfg['erp_sync_url']) ?>" style="font-family:monospace">
            <div class="form-hint">Endpoint de búsqueda de artículos (termina en <code>/articulos/buscar</code>). La sincronización agrega <code>descripcion</code>, <code>codigoAlmacen</code> y <code>limite</code>.</div>
        </div>

        <div class="form-group">
            <label class="form-label">Bearer token</label>
            <div style="display:flex;gap:6px">
                <input type="password" name="sync_token" id="sync-token" class="form-control" <?= $syncBloqueado ? 'disabled' : '' ?> placeholder="xxxxxxxxxxxxxxxxxxxx"
                       value="<?= htmlspecialchars($syncCfg['erp_sync_token']) ?>" style="font-family:monospace" autocomplete="off">
                <button type="button" class="btn btn-secondary" onclick="toggleVerCampo('sync-token', this)" style="white-space:nowrap"><i class="fas fa-eye"></i> Ver</button>
            </div>
            <div class="form-hint">Se enviará como <code>Authorization: Bearer &lt;token&gt;</code> en cada request.</div>
        </div>

        <div style="display:flex;gap:12px;flex-wrap:wrap">
            <div class="form-group" style="flex:1;min-width:180px">
                <label class="form-label">Código de almacén</label>
                <input type="text" name="sync_almacen" id="sync-almacen" class="form-control" <?= $syncBloqueado ? 'disabled' : '' ?> placeholder="1007070001" maxlength="50"
                       value="<?= htmlspecialchars($syncCfg['erp_sync_almacen']) ?>">
                <div class="form-hint">Se envía como parámetro <code>codigoAlmacen</code>.</div>
            </div>
            <div class="form-group" style="width:160px">
                <label class="form-label">Intervalo (min)</label>
                <input type="number" name="sync_intervalo" class="form-control" <?= $syncBloqueado ? 'disabled' : '' ?> min="5" max="1440" step="5"
                       value="<?= intval($syncCfg['erp_sync_intervalo_min']) ?>">
                <div class="form-hint">5 a 1440.</div>
            </div>
        </div>

        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;margin:10px 0 18px 0">
            <input type="checkbox" name="sync_activo" <?= $syncCfg['erp_sync_activo'] ? 'checked' : '' ?> <?= $syncBloqueado ? 'disabled' : '' ?>>
            <span>Activar sincronización automática</span>
        </label>

        <div style="display:flex;gap:10px">
            <button type="submit" id="btn-guardar-sync" class="btn btn-primary" style="font-size:.83rem" <?= $syncBloqueado ? 'disabled' : '' ?>>
                <i class="fas fa-save"></i> Guardar configuración
            </button>
            <button type="button" id="btn-editar-sync" class="btn btn-secondary" onclick="syncEditar()"
                    style="font-size:.83rem;display:<?= $syncBloqueado ? 'inline-flex' : 'none' ?>">
                <i class="fas fa-pen"></i> Editar
            </button>
        </div>
    </form>

    <!-- Estado del último run -->
    <div style="margin-top:20px;padding-top:16px;border-top:1px solid var(--border)">
        <div style="font-size:.78rem;color:var(--text-muted);margin-bottom:4px">Último sync</div>
        <?php if ($syncCfg['erp_sync_ultimo_at']): ?>
        <div style="font-size:.88rem"><strong><?= htmlspecialchars($syncCfg['erp_sync_ultimo_at']) ?></strong></div>
        <div style="font-size:.82rem;color:var(--text-muted);margin-top:2px"><?= htmlspecialchars($syncCfg['erp_sync_ultimo_resultado'] ?: '(sin detalle)') ?></div>
        <?php else: ?>
        <div style="font-size:.85rem;color:var(--text-muted)">Todavía no se ha ejecutado ninguna sincronización.</div>
        <?php endif; ?>
    </div>
</div>

<!-- Card 3: Prueba manual del ERP y sincronización de stock con botones -->
<div class="card" style="margin-top:20px">
    <div class="card-title"><i class="fas fa-flask"></i> Prueba y sincronización manual</div>
    <p style="color:var(--text-muted);font-size:.85rem;margin-bottom:16px">
        La consulta de prueba usa la URL, el token y el almacén del formulario de arriba, así que puedes probar antes de guardar.
        Los botones de sincronización usan la configuración <strong>guardada</strong>.
    </p>

    <div class="form-group">
        <label class="form-label">Buscar artículo en el ERP</label>
        <div style="display:flex;gap:6px">
            <select id="erp-por" class="form-control" style="max-width:150px">
                <option value="codigo">Por código</option>
                <option value="descripcion">Por descripción</option>
            </select>
            <input type="text" id="erp-desc" class="form-control" maxlength="200" placeholder="Ej: ABR0005 o ABRE LATAS (2306) JIANG GUTENG">
            <button type="button" class="btn btn-secondary" onclick="erpConsultar(this)" style="white-space:nowrap">
                <i class="fas fa-magnifying-glass"></i> Consultar ERP
            </button>
        </div>
        <div class="form-hint">Por código busca el artículo exacto. Por descripción, el texto completo del producto.</div>
    </div>
    <div id="erp-consulta-msg" style="font-size:.85rem;margin-bottom:8px"></div>
    <div id="erp-consulta-resultado" style="overflow:auto"></div>

    <div style="margin-top:18px;padding-top:16px;border-top:1px solid var(--border)">
        <div style="display:flex;gap:10px;flex-wrap:wrap">
            <button type="button" class="btn btn-primary" onclick="erpLote(this)" style="font-size:.83rem">
                <i class="fas fa-rotate"></i> Sincronizar siguiente lote (20)
            </button>
            <button type="button" class="btn btn-primary" onclick="erpSincronizarTodo(this)" style="font-size:.83rem">
                <i class="fas fa-arrows-rotate"></i> Sincronizar todo el stock
            </button>
            <button type="button" class="btn btn-secondary" onclick="erpDetener()" style="font-size:.83rem">
                <i class="fas fa-stop"></i> Detener
            </button>
        </div>
        <div id="erp-lote-msg" style="font-size:.85rem;color:var(--text-muted);margin-top:10px"></div>
        <div class="form-hint" style="margin-top:6px">Cada lote de 20 productos tarda entre 20 y 60 segundos. "Sincronizar todo" puede durar horas con el catálogo completo.</div>
    </div>
</div>

<script>
// Desbloquea el formulario de sincronización para editarlo.
function syncEditar() {
    document.querySelectorAll('#form-sync input:not([type=hidden])').forEach(el => el.disabled = false);
    document.getElementById('btn-guardar-sync').disabled = false;
    document.getElementById('btn-editar-sync').style.display = 'none';
}

let erpDetenerFlag = false;

function erpCampos() {
    return {
        url:    document.getElementById('sync-url').value.trim(),
        token:  document.getElementById('sync-token').value.trim(),
        almacen: document.getElementById('sync-almacen').value.trim(),
    };
}
function erpMsg(id, texto, tipo) {
    const el = document.getElementById(id);
    el.textContent = texto;
    el.style.color = tipo === 'error' ? 'var(--danger)' : (tipo === 'ok' ? '#166534' : 'var(--text-muted)');
}
function erpTabla(items) {
    const cols = [['CodigoArticulo', 'Código'], ['Descripcion', 'Descripción'], ['Marca', 'Marca'],
                  ['UM', 'UM'], ['Categoria', 'Categoría'], ['SubCategoria', 'Subcategoría'],
                  ['PrecioLista', 'Precio lista'], ['Stock', 'Stock']];
    const t = document.createElement('table');
    t.className = 'data-table';
    const cabecera = t.createTHead().insertRow();
    cols.forEach(([, etiqueta]) => {
        const th = document.createElement('th');
        th.textContent = etiqueta;
        cabecera.appendChild(th);
    });
    const cuerpo = t.createTBody();
    items.forEach(it => {
        const fila = cuerpo.insertRow();
        cols.forEach(([clave]) => { fila.insertCell().textContent = it[clave] ?? ''; });
    });
    return t;
}
async function erpConsultar(btn) {
    const desc = document.getElementById('erp-desc').value.trim();
    const cont = document.getElementById('erp-consulta-resultado');
    cont.replaceChildren();
    if (!desc) { erpMsg('erp-consulta-msg', 'Escribe una descripción.', 'error'); return; }

    btn.disabled = true;
    erpMsg('erp-consulta-msg', 'Consultando el ERP…', 'info');
    try {
        const r = await fetch('api.php?action=erp_consultar', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ descripcion: desc, por: document.getElementById('erp-por').value, ...erpCampos() }),
        });
        const j = await r.json();
        const detalle = 'HTTP ' + j.http + ' · ' + j.segundos + ' s';
        if (!j.success) {
            erpMsg('erp-consulta-msg', j.error + ' (' + detalle + ')', 'error');
            return;
        }
        let texto = detalle + ' · ' + j.data.length + ' resultado(s).';
        if (j.data.length === 0) {
            texto += ' El ERP busca el texto tal cual: revisa tildes, espacios y mayúsculas.';
        }
        erpMsg('erp-consulta-msg', texto, j.data.length ? 'ok' : 'info');
        if (j.data.length) cont.appendChild(erpTabla(j.data));
    } catch (e) {
        erpMsg('erp-consulta-msg', 'No se pudo consultar: ' + e.message, 'error');
    } finally {
        btn.disabled = false;
    }
}
async function erpPedirLote(limite = 20) {
    const r = await fetch('api.php?action=erp_sincronizar_lote', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ limite }),
    });
    const j = await r.json();
    if (!j.success) { erpMsg('erp-lote-msg', j.error, 'error'); return null; }
    erpMsg('erp-lote-msg',
        'Lote: ' + j.resumen + '. ' + (j.terminado ? 'Sincronización terminada.' : 'Pendientes: ' + j.pendientes + '.'),
        j.terminado ? 'ok' : 'info');
    return j;
}
async function erpLote(btn) {
    btn.disabled = true;
    try { await erpPedirLote(); } finally { btn.disabled = false; }
}
// ── Ventana de progreso de "Sincronizar todo" ──
function erpModalAbrir() {
    erpModalCerrar();
    const ov = document.createElement('div');
    ov.id = 'erp-modal';
    ov.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:300;display:flex;align-items:center;justify-content:center;padding:16px';
    ov.innerHTML = `
      <div style="background:#fff;border-radius:12px;width:min(580px,100%);box-shadow:0 20px 50px rgba(0,0,0,.25);padding:18px">
        <div style="font-weight:700;font-size:.95rem;margin-bottom:4px"><i class="fas fa-arrows-rotate"></i> Sincronizando stock y categorías</div>
        <div id="erp-modal-resumen" style="font-size:.82rem;color:var(--text-muted);margin-bottom:12px">Iniciando…</div>
        <div id="erp-modal-lista" style="height:400px;overflow-y:auto;border:1px solid var(--border);border-radius:8px"></div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px">
          <button type="button" id="erp-modal-detener" class="btn btn-secondary" style="font-size:.83rem" onclick="erpDetener()"><i class="fas fa-stop"></i> Detener</button>
          <button type="button" id="erp-modal-cerrar" class="btn btn-primary" style="font-size:.83rem" disabled onclick="erpModalCerrar()">Cerrar</button>
        </div>
      </div>`;
    document.body.appendChild(ov);
}
function erpModalCerrar() {
    const ov = document.getElementById('erp-modal');
    if (ov) ov.remove();
}
// Agrega una fila "sincronizando..." y devuelve sus elementos para actualizarla.
function erpAgregarFila() {
    const lista = document.getElementById('erp-modal-lista');
    const fila = document.createElement('div');
    fila.style.cssText = 'display:flex;justify-content:space-between;gap:12px;padding:9px 12px;border-bottom:1px solid var(--border);font-size:.84rem';
    const nombre = document.createElement('span');
    nombre.style.cssText = 'overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0';
    nombre.textContent = 'Siguiente producto';
    const estado = document.createElement('span');
    estado.style.cssText = 'flex-shrink:0;font-weight:600;color:var(--text-muted)';
    estado.innerHTML = '<i class="fas fa-spinner fa-spin"></i> sincronizando...';
    fila.append(nombre, estado);
    lista.appendChild(fila);
    lista.scrollTop = lista.scrollHeight;
    return { fila, nombre, estado };
}
function erpPintarFila(f, d) {
    f.nombre.textContent = d.nombre;
    if (d.estado === 'error') {
        f.estado.style.color = 'var(--danger)';
        f.estado.textContent = 'error: ' + (d.mensaje || '');
    } else if (d.estado === 'sin_match') {
        f.estado.style.color = '#92400e';
        f.estado.textContent = 'sin match';
    } else {
        f.estado.style.color = '#166534';
        f.estado.innerHTML = '<i class="fas fa-check"></i> completo';
    }
    document.getElementById('erp-modal-lista').scrollTop = document.getElementById('erp-modal-lista').scrollHeight;
}

// Sincroniza producto por producto, mostrando cada uno en la ventana.
async function erpSincronizarTodo(btn) {
    erpDetenerFlag = false;
    btn.disabled = true;
    erpModalAbrir();
    const acum = { procesados: 0, completos: 0, sin_match: 0, errores: 0 };
    const pintarResumen = () => {
        document.getElementById('erp-modal-resumen').textContent =
            `Procesados: ${acum.procesados} · completos: ${acum.completos} · sin match: ${acum.sin_match} · errores: ${acum.errores}`;
    };
    let terminado = false;
    let fallo = false;
    try {
        while (!terminado && !erpDetenerFlag) {
            const f = erpAgregarFila();
            const j = await erpPedirLote(1);
            if (!j) { // error ya mostrado en el panel
                f.estado.style.color = 'var(--danger)';
                f.estado.textContent = 'no se pudo consultar';
                fallo = true;
                break;
            }
            if (!j.detalle || !j.detalle.length) { // no quedan productos
                f.fila.remove();
                terminado = true;
                break;
            }
            const d = j.detalle[0];
            erpPintarFila(f, d);
            acum.procesados++;
            if (d.estado === 'error') acum.errores++;
            else if (d.estado === 'sin_match') acum.sin_match++;
            else acum.completos++;
            pintarResumen();
            terminado = j.terminado;
        }
    } catch (e) {
        fallo = true;
        erpMsg('erp-lote-msg', 'Error de conexión: ' + e.message, 'error');
    } finally {
        btn.disabled = false;
        const estadoFinal = fallo ? 'Se detuvo por un error.'
            : terminado ? 'Sincronización terminada.'
            : 'Detenido. El avance quedó guardado; "Sincronizar todo" retoma desde el último producto.';
        document.getElementById('erp-modal-resumen').textContent = pintarResumenTexto(acum) + ' · ' + estadoFinal;
        document.getElementById('erp-modal-detener').disabled = true;
        document.getElementById('erp-modal-cerrar').disabled = false;
    }
}
function pintarResumenTexto(acum) {
    return `Procesados: ${acum.procesados} · completos: ${acum.completos} · sin match: ${acum.sin_match} · errores: ${acum.errores}`;
}
function erpDetener() { erpDetenerFlag = true; }

function toggleVerCampo(id, btn) {
    const el = document.getElementById(id);
    el.type = el.type === 'password' ? 'text' : 'password';
    btn.innerHTML = el.type === 'text' ? '<i class="fas fa-eye-slash"></i> Ocultar' : '<i class="fas fa-eye"></i> Ver';
}
</script>


<?php elseif ($tab === 'categorias'):
    $catsPanel = $pdo->prepare('
        SELECT c.*, COUNT(p.id) AS total_productos
        FROM categorias c
        LEFT JOIN productos p ON p.categoria_id = c.id AND p.tienda_id = c.tienda_id
        WHERE c.tienda_id = ?
        GROUP BY c.id
        ORDER BY c.nombre ASC');
    $catsPanel->execute([TIENDA_ID]);
    $catsPanel = $catsPanel->fetchAll();
    // Nombres de subcategorías por categoría (separados por coma).
    $stSubs = $pdo->prepare("SELECT categoria_id, string_agg(nombre, ', ' ORDER BY nombre) AS nombres FROM subcategorias WHERE tienda_id = ? AND activo = TRUE GROUP BY categoria_id");
    $stSubs->execute([TIENDA_ID]);
    $subsNombres = $stSubs->fetchAll(PDO::FETCH_KEY_PAIR);
?>
<div class="card" style="margin-top:4px">
    <div class="card-title"><i class="fas fa-tags"></i> Categorías del catálogo</div>
    <p style="color:var(--text-muted);font-size:.85rem;margin-bottom:16px">
        Las categorías agrupan los productos en el catálogo público. No puedes eliminar una categoría que tenga productos.
    </p>

    <?php if ($catOk): ?><div class="alert alert-success"><?= htmlspecialchars($catOk) ?></div><?php endif; ?>
    <?php if ($catErr): ?><div class="alert alert-error"><?= htmlspecialchars($catErr) ?></div><?php endif; ?>

    <table class="data-table" style="margin-bottom:20px">
        <thead>
            <tr><th>Nombre</th><th>Subcategorías</th><th>Productos</th><th>Estado</th><th>Acciones</th></tr>
        </thead>
        <tbody>
        <?php foreach ($catsPanel as $c): ?>
        <tr>
            <td style="font-weight:600"><?= htmlspecialchars($c['nombre']) ?></td>
            <td style="font-size:.82rem;color:var(--text-muted)"><?= htmlspecialchars($subsNombres[$c['id']] ?? '—') ?></td>
            <td><?= (int) $c['total_productos'] ?></td>
            <td>
                <span style="font-size:.72rem;font-weight:700;padding:3px 10px;border-radius:20px;<?= $c['activo'] ? 'background:#dcfce7;color:#166534' : 'background:#f1f5f9;color:#94a3b8' ?>">
                    <?= $c['activo'] ? 'Activa' : 'Inactiva' ?>
                </span>
            </td>
            <td>
                <button type="button" onclick='editarCategoria(<?= json_encode($c) ?>)' class="btn btn-secondary" style="padding:4px 10px;font-size:.78rem">
                    <i class="fas fa-edit"></i>
                </button>
                <form method="POST" style="display:inline" onsubmit="return confirm('¿Eliminar esta categoría?')">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <input type="hidden" name="del" value="<?= (int) $c['id'] ?>">
                    <button type="submit" class="btn btn-danger" style="padding:4px 10px;font-size:.78rem">
                        <i class="fas fa-trash"></i>
                    </button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$catsPanel): ?>
        <tr><td colspan="5" style="text-align:center;color:var(--text-muted)">Sin categorías todavía</td></tr>
        <?php endif; ?>
        </tbody>
    </table>

    <form method="POST" style="display:grid;grid-template-columns:2fr auto auto;gap:12px;align-items:end">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
        <div>
            <label class="form-label">Nombre de la categoría</label>
            <input type="text" name="nombre" id="cat-nombre" class="form-control" placeholder="Ej: Bebidas" required>
        </div>
        <div>
            <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:.85rem;padding-bottom:9px">
                <input type="checkbox" name="activo" id="cat-activo" value="1" checked>
                Activa
            </label>
        </div>
        <div>
            <input type="hidden" name="categoria_id" id="cat-id" value="0">
            <button type="submit" name="save_categoria" class="btn btn-primary" id="cat-btn">
                <i class="fas fa-plus"></i> Agregar
            </button>
        </div>
    </form>
</div>
<script>
function editarCategoria(c) {
    document.getElementById('cat-id').value = c.id;
    document.getElementById('cat-nombre').value = c.nombre;
    document.getElementById('cat-activo').checked = c.activo === true || c.activo === 't';
    document.getElementById('cat-btn').innerHTML = '<i class="fas fa-save"></i> Actualizar';
    document.getElementById('cat-nombre').focus();
}
</script>
<?php else: ?>

<?php if (!$categorias): ?>
<div class="alert alert-warning">
    Todavía no tienes categorías. <a href="<?= BASE_URL ?>/admin/productos.php?tab=categorias">Crea una primero</a> para poder clasificar tus productos.
</div>
<?php endif; ?>

<!-- Filtros (server-side, vía GET) -->
<form method="GET" style="display:flex;gap:10px;margin-bottom:20px;flex-wrap:wrap;align-items:center">
    <div style="position:relative;flex:1;min-width:200px">
        <input type="text" name="buscar" id="f-buscar" class="form-control" placeholder="Buscar producto o código..." value="<?= htmlspecialchars($fBuscar) ?>" style="padding-left:36px">
        <i class="fas fa-search" style="position:absolute;left:11px;top:50%;transform:translateY(-50%);color:var(--text-light);font-size:.85rem"></i>
    </div>
    <select name="cat" id="f-cat" class="form-control" style="width:180px" onchange="this.form.submit()">
        <option value="">Todas las categorías</option>
        <?php foreach ($categorias as $cat): ?>
        <option value="<?= htmlspecialchars($cat['nombre']) ?>" <?= $fCat === $cat['nombre'] ? 'selected' : '' ?>><?= htmlspecialchars($cat['nombre']) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="estado" id="f-estado" class="form-control" style="width:150px" onchange="this.form.submit()">
        <option value="">Todos</option>
        <option value="activo" <?= $fEstado === 'activo' ? 'selected' : '' ?>>Activos</option>
        <option value="inactivo" <?= $fEstado === 'inactivo' ? 'selected' : '' ?>>Inactivos</option>
    </select>
    <button type="submit" class="btn btn-secondary" style="font-size:.83rem"><i class="fas fa-filter"></i> Buscar</button>
</form>

<!-- Tabla -->
<div class="table-wrapper">
    <table class="data-table" id="tabla-productos">
        <thead>
            <tr>
                <th style="width:60px">Imagen</th>
                <th style="width:100px">ID</th>
                <th>Producto</th>
                <th>Categoría</th>
                <th>Precio</th>
                <th>Stock</th>
                <th>Estado</th>
                <th>Acciones</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($productos as $p): ?>
        <tr id="prod-row-<?= $p['id'] ?>"
            data-nombre="<?= strtolower(htmlspecialchars($p['nombre'])) ?>"
            data-cat="<?= htmlspecialchars($p['categoria'] ?? '') ?>"
            data-estado="<?= $p['activo'] ? 'activo' : 'inactivo' ?>">

            <td>
                <div style="width:48px;height:48px;border-radius:8px;overflow:hidden;background:var(--surface-3);cursor:pointer" onclick='abrirEditar(<?= json_encode($p) ?>)' title="Editar producto">
                    <?php if (!empty($p['imagen_path'])): ?>
                        <img src="<?= UPLOADS_URL ?>/productos/<?= htmlspecialchars($p['imagen_path']) ?>" style="width:100%;height:100%;object-fit:contain;padding:4px" onerror="this.style.display='none'">
                    <?php else: ?>
                        <div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;color:var(--text-light)"><i class="fas fa-image"></i></div>
                    <?php endif; ?>
                </div>
            </td>

            <td style="font-family:monospace;font-size:.82rem;color:var(--text-muted)">
                <?= htmlspecialchars($p['codigo'] ?? '—') ?>
            </td>

            <td>
                <div style="font-weight:600;font-size:.9rem"><?= htmlspecialchars($p['nombre']) ?></div>
            </td>

            <td>
                <span style="background:var(--primary-bg);color:var(--primary);padding:2px 8px;border-radius:12px;font-size:.75rem;font-weight:600">
                    <?= htmlspecialchars($p['categoria'] ?? '—') ?>
                </span>
            </td>

            <td style="font-weight:600">S/ <?= number_format(floatval($p['precio']), 2) ?></td>

            <td>
                <?php $stock = intval($p['stock']); ?>
                <span style="font-weight:600;color:<?= $stock > 5 ? 'var(--success)' : ($stock > 0 ? 'var(--warning)' : 'var(--danger)') ?>">
                    <?= $stock ?> uds
                </span>
            </td>

            <td>
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                    <div class="toggle-switch" onclick="toggleActivo(<?= $p['id'] ?>, this)" data-on="<?= $p['activo'] ? '1' : '0' ?>">
                        <div class="toggle-track <?= $p['activo'] ? 'on' : '' ?>">
                            <div class="toggle-thumb"></div>
                        </div>
                    </div>
                    <span id="label-<?= $p['id'] ?>" style="font-size:.8rem;color:var(--text-muted)"><?= $p['activo'] ? 'Activo' : 'Inactivo' ?></span>
                </label>
            </td>

            <td>
                <button onclick='abrirEditar(<?= json_encode($p) ?>)' class="btn btn-secondary" style="padding:5px 10px;font-size:.75rem" title="Editar producto">
                    <i class="fas fa-edit"></i>
                </button>
                <button onclick="eliminarProducto(<?= $p['id'] ?>)" class="btn btn-danger" style="padding:5px 10px;font-size:.75rem" title="Eliminar producto">
                    <i class="fas fa-trash"></i>
                </button>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$productos): ?>
        <tr><td colspan="7" style="text-align:center;color:var(--text-muted);padding:40px">Sin productos todavía. Crea el primero con "Nuevo producto".</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>

<?php if ($totalPaginas > 1): ?>
<div class="pagination">
    <?php $hrefAnterior = $pagina > 1 ? paginaUrl($pagina - 1, $fBuscar, $fCat, $fEstado) : '#'; ?>
    <a href="<?= $hrefAnterior ?>" class="page-btn page-nav" style="display:inline-flex;align-items:center;justify-content:center;text-decoration:none;<?= $pagina <= 1 ? 'opacity:.4;pointer-events:none' : '' ?>">
        <i class="fas fa-chevron-left"></i>
    </a>
    <?php
    $rango = 1;
    $paginasAMostrar = [];
    for ($i = 1; $i <= $totalPaginas; $i++) {
        if ($i === 1 || $i === $totalPaginas || ($i >= $pagina - $rango && $i <= $pagina + $rango)) {
            $paginasAMostrar[] = $i;
        } elseif (end($paginasAMostrar) !== '...') {
            $paginasAMostrar[] = '...';
        }
    }
    foreach ($paginasAMostrar as $p):
        if ($p === '...'): ?>
        <span class="page-ellipsis">…</span>
        <?php else: ?>
        <a href="<?= paginaUrl($p, $fBuscar, $fCat, $fEstado) ?>" class="page-btn <?= $p === $pagina ? 'active' : '' ?>" style="display:inline-flex;align-items:center;justify-content:center;text-decoration:none"><?= $p ?></a>
        <?php endif;
    endforeach; ?>
    <?php $hrefSiguiente = $pagina < $totalPaginas ? paginaUrl($pagina + 1, $fBuscar, $fCat, $fEstado) : '#'; ?>
    <a href="<?= $hrefSiguiente ?>" class="page-btn page-nav" style="display:inline-flex;align-items:center;justify-content:center;gap:6px;text-decoration:none;width:auto;padding:0 14px;<?= $pagina >= $totalPaginas ? 'opacity:.4;pointer-events:none' : '' ?>">
        Siguiente <i class="fas fa-chevron-right"></i>
    </a>
</div>
<?php endif; ?>

<!-- Modal crear/editar -->
<div id="modal-producto" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:200;align-items:center;align-items:safe center;justify-content:center;overflow-y:auto;padding:20px">
    <div style="background:#fff;border-radius:var(--radius-lg);padding:28px;max-width:1280px;width:calc(100vw - 40px);box-shadow:var(--shadow-lg);margin:auto 0">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:18px">
            <h3 id="modal-titulo" style="font-weight:700;font-size:.95rem"><i class="fas fa-box"></i> Nuevo producto</h3>
            <button onclick="cerrarModal()" style="background:none;border:none;cursor:pointer;font-size:1.3rem;color:var(--text-muted)">×</button>
        </div>

        <div id="img-gallery" style="display:flex;gap:8px;justify-content:center;flex-wrap:wrap;margin-bottom:6px">
            <div id="modal-img-preview" style="display:none;width:clamp(64px,18vw,100px);height:clamp(64px,18vw,100px);border-radius:10px;background:var(--surface-3);overflow:hidden;align-items:center;justify-content:center;color:var(--text-light)"></div>
        </div>
        <div class="form-hint" style="text-align:center;margin-bottom:18px">Hasta 5 imágenes en total (la principal + 4 adicionales) — copia una imagen y pégala aquí con Ctrl+V</div>

        <div class="form-group">
            <label class="form-label">Datos del producto <span style="color:var(--text-muted);font-size:.75rem;font-weight:400">(orden tipo hoja de costeo)</span></label>
            <div style="overflow-x:auto;border:1px solid var(--border);border-radius:var(--radius-sm)">
                <table class="planilla-table">
                    <thead>
                        <tr>
                            <th rowspan="2">ITEM</th>
                            <th rowspan="2">CÓDIGO</th>
                            <th rowspan="2">DESCRIPCIÓN</th>
                            <th rowspan="2">MARCA</th>
                            <th rowspan="2">UM</th>
                            <th colspan="3">COSTO</th>
                            <th colspan="3">MÍNIMO</th>
                            <th colspan="3">LISTA</th>
                            <th rowspan="2">STOCK</th>
                            <th rowspan="2">CATÁLOGO</th>
                        </tr>
                        <tr>
                            <th>Anterior S/</th><th>Actual S/</th><th>Resultado</th>
                            <th>%</th><th>Precio S/</th><th>Utilidad S/</th>
                            <th>%</th><th>Precio S/</th><th>Utilidad S/</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td id="planilla-item" class="planilla-readonly" style="width:40px">—</td>
                            <td><input type="text" id="f-codigo" class="planilla-input" style="width:80px" placeholder="Opcional"></td>
                            <td><input type="text" id="f-nombre" class="planilla-input" style="width:200px;text-align:left" placeholder="Ej: Jabón Antibacterial"></td>
                            <td><input type="text" id="f-marca" class="planilla-input" style="width:90px"></td>
                            <td><input type="text" id="f-um" class="planilla-input" style="width:55px" placeholder="UND"></td>
                            <td><input type="number" id="f-costo-anterior" class="planilla-input" style="width:75px" step="0.0001" min="0" placeholder="0.0000" oninput="recalcularPrecio()"></td>
                            <td><input type="number" id="f-costo-actual" class="planilla-input" style="width:75px" step="0.0001" min="0" placeholder="0.0000" oninput="recalcularPrecio()"></td>
                            <td id="r-resultado" class="planilla-readonly" style="width:65px">0.00</td>
                            <td><input type="number" id="f-minimo-pct" class="planilla-input" style="width:55px" step="0.01" placeholder="0.00" oninput="recalcularPrecio()"></td>
                            <td id="r-precio-min" class="planilla-readonly" style="width:70px">0.00</td>
                            <td id="r-utilidad-min" class="planilla-readonly" style="width:70px">0.00</td>
                            <td><input type="number" id="f-lista-pct" class="planilla-input" style="width:55px" step="0.01" placeholder="0.00" oninput="recalcularPrecio()"></td>
                            <td id="r-precio-lista" class="planilla-readonly" style="width:75px;color:var(--primary);font-weight:700">0.00</td>
                            <td id="r-utilidad-lista" class="planilla-readonly" style="width:70px">0.00</td>
                            <td><input type="number" id="f-stock" class="planilla-input" style="width:60px" step="1" min="0" placeholder="0"></td>
                            <td><input type="text" id="f-codigo-barras" class="planilla-input" style="width:115px" maxlength="50" placeholder="Cód. barras" title="Código de barras (EAN)"></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="form-hint">
                El precio de venta (columna LISTA → Precio S/) se calcula solo, con Costo actual × (1 + % Lista). Si dejas "Costo actual" en 0, se conserva el precio que ya tenía el producto. El nombre del producto va en la columna DESCRIPCIÓN.
            </div>
        </div>

        <div class="form-group" style="max-width:280px">
            <label class="form-label" style="display:flex;justify-content:space-between;align-items:center">
                Categoría
                <span onclick="toggleNuevaCategoria()" style="cursor:pointer;color:var(--primary);font-weight:600;font-size:.78rem">
                    <i class="fas fa-plus"></i> Nueva
                </span>
            </label>
            <select id="f-categoria" class="form-control">
                <option value="">— Sin categoría —</option>
                <?php foreach ($categorias as $cat): ?>
                <option value="<?= $cat['id'] ?>"><?= htmlspecialchars($cat['nombre']) ?></option>
                <?php endforeach; ?>
            </select>
            <div id="nueva-categoria-row" style="display:none;margin-top:6px;gap:6px">
                <input type="text" id="nueva-categoria-nombre" class="form-control" placeholder="Nombre de la categoría" style="font-size:.85rem"
                       onkeydown="if(event.key==='Enter'){event.preventDefault();guardarNuevaCategoria();} if(event.key==='Escape'){toggleNuevaCategoria();}">
                <button type="button" class="btn btn-primary" onclick="guardarNuevaCategoria()" title="Guardar" style="padding:6px 10px">
                    <i class="fas fa-check"></i>
                </button>
                <button type="button" class="btn btn-secondary" onclick="toggleNuevaCategoria()" title="Cancelar" style="padding:6px 10px">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>

        <div class="form-group">
            <label class="form-label">Descripción técnica <span style="color:var(--text-muted);font-size:.75rem;font-weight:400">(se muestra al cliente en la página del producto)</span></label>
            <textarea id="f-descripcion" class="form-control" rows="2" placeholder="Opcional"></textarea>
        </div>

        <div class="form-group" style="position:relative">
            <label class="form-label">
                Etiquetas <span style="color:var(--text-muted);font-size:.75rem;font-weight:400">(uso interno, ayudan a que el buscador lo encuentre)</span>
            </label>
            <div id="tags-box" class="form-control" style="height:auto;min-height:38px;display:flex;flex-wrap:wrap;gap:6px;align-items:center;padding:6px 8px;cursor:text" onclick="document.getElementById('f-tag-input').focus()">
                <input type="text" id="f-tag-input" placeholder="Escribe y presiona Enter..." style="border:none;outline:none;flex:1;min-width:120px;font-size:.85rem;padding:4px 2px;background:transparent">
            </div>
            <div id="tags-suggestions" style="display:none;position:absolute;z-index:10;background:#fff;border:1px solid var(--border);border-radius:8px;box-shadow:var(--shadow-lg);margin-top:4px;max-height:160px;overflow-y:auto;width:100%"></div>
            <div class="form-hint">Ej: limpieza, cuidado del hogar. Enter o coma para agregar.</div>
        </div>

        <div class="form-group">
            <label class="form-label">Imagen</label>
            <input type="file" id="f-imagen" class="form-control" accept="image/*" onchange="previewImagen(this)">
            <div class="form-hint">JPG, PNG, WEBP — Recomendado: 400×400px</div>
        </div>

        <div id="qr-section" class="form-group" style="display:none;text-align:center;padding:14px;background:var(--surface-3);border-radius:var(--radius)">
            <label class="form-label">Código QR del producto</label>
            <img id="qr-img" src="" alt="QR del producto" style="width:120px;height:120px;background:#fff;border-radius:8px;padding:6px">
            <div class="form-hint">Enlaza directo a la página pública del producto — útil para imprimir en etiquetas/empaques</div>
        </div>

        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;margin-bottom:16px">
            <input type="checkbox" id="f-activo" checked>
            Mostrar en la tienda
        </label>

        <button onclick="guardarProducto()" class="btn btn-primary btn-full" id="btn-guardar">
            <i class="fas fa-save"></i> Guardar producto
        </button>
        <div id="modal-msg" style="margin-top:10px;display:none"></div>
    </div>
</div>

<style>
.planilla-table { border-collapse: collapse; white-space: nowrap; }
.planilla-table th, .planilla-table td { border: 1px solid var(--border); padding: 4px; text-align: center; }
.planilla-table thead th {
    background: var(--surface-3);
    font-weight: 700;
    font-size: .64rem;
    text-transform: uppercase;
    color: var(--text-muted);
    letter-spacing: .02em;
}
.planilla-input {
    width: 100%;
    border: 1px solid #93c5fd;
    border-radius: 4px;
    padding: 5px 4px;
    font-size: .78rem;
    font-family: inherit;
    text-align: center;
    background: #eff6ff;
    color: #1e3a8a;
}
.planilla-input:focus { outline: none; border-color: #2563eb; background: #fff; box-shadow: 0 0 0 2px rgba(37,99,235,.15); }
.planilla-input::placeholder { color: #93b8ec; }
/* Sin flechas de subir/bajar en los campos numéricos de la fila */
.planilla-input[type="number"] { -moz-appearance: textfield; }
.planilla-input::-webkit-outer-spin-button,
.planilla-input::-webkit-inner-spin-button {
    -webkit-appearance: none;
    margin: 0;
}
.planilla-readonly {
    font-size: .78rem;
    font-weight: 600;
    color: var(--text-muted);
    background: var(--surface-3);
    cursor: not-allowed;
}

.toggle-track {
    width: 40px; height: 22px;
    background: var(--border);
    border-radius: 20px;
    position: relative;
    transition: background .2s;
    cursor: pointer;
}
.toggle-track.on { background: var(--success); }
.toggle-thumb {
    width: 16px; height: 16px;
    background: #fff;
    border-radius: 50%;
    position: absolute;
    top: 3px; left: 3px;
    transition: left .2s;
    box-shadow: 0 1px 3px rgba(0,0,0,.2);
}
.toggle-track.on .toggle-thumb { left: 21px; }
</style>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<script>
let modalProductoId = 0;
let modalImagenActual = '';
let tagsActuales = [];
let todasLasEtiquetas = [];
let precioActualProducto = 0; // precio ya guardado; se conserva si "costo actual" queda en 0

// ── COSTEO: recalcula Resultado/Precio mínimo/Precio de venta en vivo ──
function recalcularPrecio() {
    const costoAnt = parseFloat(document.getElementById('f-costo-anterior').value) || 0;
    const costoAct = parseFloat(document.getElementById('f-costo-actual').value) || 0;
    const minPct   = parseFloat(document.getElementById('f-minimo-pct').value) || 0;
    const listaPct = parseFloat(document.getElementById('f-lista-pct').value) || 0;

    const resultado     = costoAnt || costoAct ? costoAct - costoAnt : 0;
    const precioMin      = costoAct > 0 ? costoAct * (1 + minPct / 100) : 0;
    const utilidadMin    = costoAct > 0 ? precioMin - costoAct : 0;
    const precioLista    = costoAct > 0 ? costoAct * (1 + listaPct / 100) : precioActualProducto;
    const utilidadLista  = costoAct > 0 ? precioLista - costoAct : 0;

    document.getElementById('r-resultado').textContent    = resultado.toFixed(2);
    document.getElementById('r-precio-min').textContent   = precioMin.toFixed(2);
    document.getElementById('r-utilidad-min').textContent = utilidadMin.toFixed(2);
    document.getElementById('r-precio-lista').textContent = precioLista.toFixed(2);
    document.getElementById('r-utilidad-lista').textContent = utilidadLista.toFixed(2);
}

// ── IMÁGENES ADICIONALES (hasta 4, + la principal = 5 en total) ──
// Array compacto (sin huecos): cada elemento es {existingId, path} (ya guardada) | {file} (recién elegida, sin subir).
// Se muestran solo los slots ocupados más UN cuadro para agregar la siguiente, hasta llegar a 4.
const MAX_EXTRA = 4;
let extraSlots = [];
let eliminarImagenesIds = [];
let eliminarImagenPrincipal = false;

function resetExtraSlots() {
    extraSlots = [];
    eliminarImagenesIds = [];
    renderExtraGallery();
}

function setMainPreview(src) {
    const preview = document.getElementById('modal-img-preview');
    preview.style.display = 'flex';
    preview.style.position = 'relative';
    preview.innerHTML = '';
    const img = document.createElement('img');
    img.src = src;
    img.style.cssText = 'width:100%;height:100%;object-fit:contain;padding:6px';
    preview.appendChild(img);
    const btnX = document.createElement('span');
    btnX.innerHTML = '&times;';
    btnX.title = 'Quitar imagen';
    btnX.style.cssText = 'position:absolute;top:2px;right:2px;width:18px;height:18px;background:rgba(0,0,0,.6);color:#fff;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.8rem;cursor:pointer;z-index:2';
    btnX.onclick = quitarImagenPrincipal;
    preview.appendChild(btnX);
}

function clearMainPreview() {
    const preview = document.getElementById('modal-img-preview');
    preview.style.display = 'none';
    preview.innerHTML = '';
}

function quitarImagenPrincipal(ev) {
    if (ev) ev.stopPropagation();
    // Solo marca el borrado en servidor si hay imagen YA guardada; si solo
    // habia un preview local (archivo recien elegido sin guardar), basta con
    // limpiar el input.
    if (modalImagenActual) eliminarImagenPrincipal = true;
    document.getElementById('f-imagen').value = '';
    clearMainPreview();
}

// Pegar una imagen copiada (ej. de Google) directamente con Ctrl+V, sin tener
// que descargarla y subirla como archivo. Solo actúa si el portapapeles trae
// una imagen — si es texto (pegando en Nombre, Descripción, etc.) no hace nada
// y deja que el pegado normal siga su curso.
document.getElementById('modal-producto').addEventListener('paste', (e) => {
    const items = e.clipboardData?.items;
    if (!items) return;
    for (const item of items) {
        if (item.type && item.type.startsWith('image/')) {
            const blob = item.getAsFile();
            if (!blob) continue;
            e.preventDefault();
            if (extraSlots.length >= MAX_EXTRA) {
                showToast('Ya tienes el máximo de 4 imágenes adicionales', 'error');
                return;
            }
            extraSlots.push({file: blob});
            renderExtraGallery();
            return;
        }
    }
});

function extraSlotHTML(n) {
    return `<div class="img-extra-slot" data-slot="${n}" onclick="clickExtraSlot(${n})"
         style="width:clamp(64px,18vw,100px);height:clamp(64px,18vw,100px);border-radius:10px;background:var(--surface-3);border:2px dashed var(--border);position:relative;overflow:hidden;cursor:pointer;display:flex;align-items:center;justify-content:center;color:var(--text-light)">
        <i class="fas fa-plus"></i>
        <input type="file" class="img-extra-input" data-slot="${n}" accept="image/*" style="display:none" onchange="onExtraFileChange(${n}, this)">
    </div>`;
}

function renderExtraGallery() {
    const gallery = document.getElementById('img-gallery');
    gallery.querySelectorAll('.img-extra-slot').forEach(el => el.remove());

    const totalSlots = extraSlots.length + (extraSlots.length < MAX_EXTRA ? 1 : 0);
    for (let n = 1; n <= totalSlots; n++) {
        gallery.insertAdjacentHTML('beforeend', extraSlotHTML(n));
        renderExtraSlotContent(n);
    }
}

function renderExtraSlotContent(n) {
    const slot  = gallerySlotEl(n);
    const input = slot.querySelector('.img-extra-input');
    const data  = extraSlots[n - 1];

    let src = '';
    if (data && data.file) src = URL.createObjectURL(data.file);
    else if (data && data.path) src = window.BASE_URL + '/uploads/productos/' + data.path;

    if (src) {
        slot.style.border = '1.5px solid var(--border)';
        const img = document.createElement('img');
        img.className = 'img-extra-thumb';
        img.src = src;
        img.style.cssText = 'width:100%;height:100%;object-fit:cover';
        slot.insertBefore(img, input);
        const btnX = document.createElement('span');
        btnX.className = 'img-extra-remove';
        btnX.innerHTML = '&times;';
        btnX.style.cssText = 'position:absolute;top:2px;right:2px;width:18px;height:18px;background:rgba(0,0,0,.6);color:#fff;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.8rem;cursor:pointer;z-index:2';
        btnX.onclick = (e) => removeExtraSlot(n, e);
        slot.appendChild(btnX);
        slot.querySelector('.fa-plus').style.display = 'none';
    }
}

function gallerySlotEl(n) {
    return document.querySelector(`.img-extra-slot[data-slot="${n}"]`);
}

function clickExtraSlot(n) {
    document.querySelector(`.img-extra-input[data-slot="${n}"]`).click();
}

function onExtraFileChange(n, input) {
    const file = input.files[0];
    if (!file) return;
    const idx = n - 1;
    // Si ya había una imagen guardada en este slot, se reemplaza: se marca para borrar.
    if (extraSlots[idx] && extraSlots[idx].existingId) {
        eliminarImagenesIds.push(extraSlots[idx].existingId);
    }
    extraSlots[idx] = {file};
    renderExtraGallery();
}

function removeExtraSlot(n, event) {
    event.stopPropagation();
    const idx = n - 1;
    if (extraSlots[idx] && extraSlots[idx].existingId) {
        eliminarImagenesIds.push(extraSlots[idx].existingId);
    }
    extraSlots.splice(idx, 1);
    renderExtraGallery();
}

async function cargarImagenesExtra(productoId) {
    try {
        const res  = await fetch(window.BASE_URL + '/admin/api.php?action=imagenes_producto&producto_id=' + productoId);
        const data = await res.json();
        if (!data.success) return;
        extraSlots = data.data.slice(0, MAX_EXTRA).map(img => ({existingId: img.id, path: img.imagen_path}));
        renderExtraGallery();
    } catch (e) {}
}

fetch(window.BASE_URL + '/admin/api.php?action=etiquetas_sugeridas')
    .then(r => r.json())
    .then(d => { if (d.success) todasLasEtiquetas = d.data; })
    .catch(() => {});

// ── FILTROS ──

// ── TOGGLE ACTIVO ──
async function toggleActivo(id, el) {
    const track = el.querySelector('.toggle-track');
    const on    = !track.classList.contains('on');
    track.classList.toggle('on', on);
    document.getElementById('label-' + id).textContent = on ? 'Activo' : 'Inactivo';
    const row = document.getElementById('prod-row-' + id);
    if (row) row.dataset.estado = on ? 'activo' : 'inactivo';

    const res  = await fetch(window.BASE_URL + '/admin/api.php?action=toggle_producto', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({producto_id: id, activo: on})
    });
    const data = await res.json();
    if (!data.success) showToast('Error al guardar', 'error');
}

async function toggleTodos(activo) {
    if (!confirm(`¿${activo ? 'Activar' : 'Desactivar'} todos los productos?`)) return;
    const res = await fetch(window.BASE_URL + '/admin/api.php?action=toggle_todos', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({activo})
    });
    const data = await res.json();
    if (data.success) { showToast('Actualizado', 'success'); setTimeout(() => location.reload(), 800); }
}

// ── ELIMINAR ──
async function eliminarProducto(id) {
    if (!confirm('¿Eliminar este producto? Esta acción no se puede deshacer.')) return;
    const res = await fetch(window.BASE_URL + '/admin/api.php?action=eliminar_producto', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({id})
    });
    const data = await res.json();
    if (data.success) {
        showToast('Producto eliminado', 'success');
        document.getElementById('prod-row-' + id)?.remove();
    } else {
        showToast('Error al eliminar', 'error');
    }
}

// ── MODAL CREAR/EDITAR ──
function abrirNuevo() {
    modalProductoId = 0;
    modalImagenActual = '';
    document.getElementById('modal-titulo').innerHTML = '<i class="fas fa-box"></i> Nuevo producto';
    document.getElementById('planilla-item').textContent = 'Nuevo';
    document.getElementById('f-nombre').value = '';
    document.getElementById('f-codigo').value = '';
    document.getElementById('f-marca').value = '';
    document.getElementById('f-um').value = '';
    document.getElementById('f-categoria').value = '';
    document.getElementById('f-costo-anterior').value = '';
    document.getElementById('f-costo-actual').value = '';
    document.getElementById('f-minimo-pct').value = '';
    document.getElementById('f-lista-pct').value = '';
    precioActualProducto = 0;
    recalcularPrecio();
    document.getElementById('f-stock').value = '';
    document.getElementById('f-codigo-barras').value = '';
    document.getElementById('f-descripcion').value = '';
    document.getElementById('f-imagen').value = '';
    document.getElementById('f-activo').checked = true;
    clearMainPreview();
    eliminarImagenPrincipal = false;
    document.getElementById('modal-msg').style.display = 'none';
    document.getElementById('qr-section').style.display = 'none';
    tagsActuales = [];
    renderTags();
    resetExtraSlots();
    cerrarNuevaCategoria();
    document.getElementById('modal-producto').style.display = 'flex';
}

function abrirEditar(p) {
    modalProductoId = p.id;
    modalImagenActual = p.imagen_path || '';
    document.getElementById('modal-titulo').innerHTML = '<i class="fas fa-edit"></i> Editar producto';
    document.getElementById('planilla-item').textContent = '#' + p.id;
    document.getElementById('f-nombre').value = p.nombre || '';
    document.getElementById('f-codigo').value = p.codigo || '';
    document.getElementById('f-marca').value = p.marca || '';
    document.getElementById('f-um').value = p.um || '';
    document.getElementById('f-categoria').value = p.categoria_id || '';
    document.getElementById('f-costo-anterior').value = parseFloat(p.costo_anterior || 0) || '';
    document.getElementById('f-costo-actual').value = parseFloat(p.costo_actual || 0) || '';
    document.getElementById('f-minimo-pct').value = parseFloat(p.minimo_porcentaje || 0) || '';
    document.getElementById('f-lista-pct').value = parseFloat(p.lista_porcentaje || 0) || '';
    precioActualProducto = parseFloat(p.precio || 0);
    recalcularPrecio();
    document.getElementById('f-stock').value = p.stock || '';
    document.getElementById('f-codigo-barras').value = p.codigo_barras || '';
    document.getElementById('f-descripcion').value = p.descripcion || '';
    document.getElementById('f-imagen').value = '';
    document.getElementById('f-activo').checked = p.activo === true;
    document.getElementById('modal-msg').style.display = 'none';

    eliminarImagenPrincipal = false;
    if (modalImagenActual) {
        setMainPreview(`${window.BASE_URL}/uploads/productos/${modalImagenActual}`);
    } else {
        clearMainPreview();
    }

    try { tagsActuales = JSON.parse(p.etiquetas || '[]'); } catch (e) { tagsActuales = []; }
    if (!Array.isArray(tagsActuales)) tagsActuales = [];
    renderTags();

    const productoUrl = window.BASE_URL + '/producto/' + p.id;
    document.getElementById('qr-img').src = 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=' + encodeURIComponent(productoUrl);
    document.getElementById('qr-section').style.display = 'block';

    resetExtraSlots();
    cargarImagenesExtra(p.id);

    cerrarNuevaCategoria();
    document.getElementById('modal-producto').style.display = 'flex';
}

// ── ETIQUETAS (chips estilo hashtag, con autocompletado) ──
function escapeHtml(s) {
    const div = document.createElement('div');
    div.textContent = s;
    return div.innerHTML;
}

function renderTags() {
    const box = document.getElementById('tags-box');
    const input = document.getElementById('f-tag-input');
    box.querySelectorAll('.tag-pill').forEach(el => el.remove());
    tagsActuales.forEach((t, i) => {
        const pill = document.createElement('span');
        pill.className = 'tag-pill';
        pill.style.cssText = 'background:var(--primary-bg);color:var(--primary);padding:3px 8px;border-radius:14px;font-size:.78rem;display:inline-flex;align-items:center;gap:5px;white-space:nowrap';
        pill.innerHTML = `${escapeHtml(t)} <span style="cursor:pointer;font-weight:700" onclick="quitarTag(${i})">&times;</span>`;
        box.insertBefore(pill, input);
    });
}

function agregarTag(valor) {
    valor = valor.trim().replace(/,$/, '').trim();
    if (!valor) return;
    if (tagsActuales.some(t => t.toLowerCase() === valor.toLowerCase())) {
        document.getElementById('f-tag-input').value = '';
        ocultarSugerencias();
        return;
    }
    tagsActuales.push(valor);
    renderTags();
    document.getElementById('f-tag-input').value = '';
    ocultarSugerencias();
}

function quitarTag(i) {
    tagsActuales.splice(i, 1);
    renderTags();
}

function mostrarSugerencias(q) {
    const box = document.getElementById('tags-suggestions');
    q = q.trim().toLowerCase();
    if (!q) { box.style.display = 'none'; return; }
    const matches = todasLasEtiquetas
        .filter(t => t.toLowerCase().includes(q) && !tagsActuales.some(a => a.toLowerCase() === t.toLowerCase()))
        .slice(0, 8);
    if (!matches.length) { box.style.display = 'none'; return; }
    box.innerHTML = matches.map(t =>
        `<div style="padding:8px 12px;cursor:pointer;font-size:.85rem" onmousedown="agregarTag('${t.replace(/'/g, "\\'")}')" onmouseover="this.style.background='var(--surface-3)'" onmouseout="this.style.background=''">${escapeHtml(t)}</div>`
    ).join('');
    box.style.display = 'block';
}

function ocultarSugerencias() {
    document.getElementById('tags-suggestions').style.display = 'none';
}

const tagInput = document.getElementById('f-tag-input');
tagInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' || e.key === ',') {
        e.preventDefault();
        agregarTag(e.target.value);
    } else if (e.key === 'Backspace' && !e.target.value && tagsActuales.length) {
        quitarTag(tagsActuales.length - 1);
    }
});
tagInput.addEventListener('input', (e) => mostrarSugerencias(e.target.value));
tagInput.addEventListener('blur', () => setTimeout(ocultarSugerencias, 150));

// ── NUEVA CATEGORÍA (inline, desde el modal de producto) ──
function toggleNuevaCategoria() {
    const row = document.getElementById('nueva-categoria-row');
    const abrir = row.style.display === 'none';
    row.style.display = abrir ? 'flex' : 'none';
    if (abrir) document.getElementById('nueva-categoria-nombre').focus();
}

function cerrarNuevaCategoria() {
    document.getElementById('nueva-categoria-row').style.display = 'none';
    document.getElementById('nueva-categoria-nombre').value = '';
}

async function guardarNuevaCategoria() {
    const nombre = document.getElementById('nueva-categoria-nombre').value.trim();
    if (!nombre) return;

    const res = await fetch(window.BASE_URL + '/admin/api.php?action=crear_categoria', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ nombre })
    });
    const data = await res.json();
    if (!data.success) { showToast(data.error || 'Error al crear categoría', 'error'); return; }

    const sel = document.getElementById('f-categoria');
    const opt = document.createElement('option');
    opt.value = data.id;
    opt.textContent = data.nombre;
    sel.appendChild(opt);
    sel.value = data.id;

    cerrarNuevaCategoria();
    showToast('Categoría creada', 'success');
}

function cerrarModal() {
    document.getElementById('modal-producto').style.display = 'none';
}

function previewImagen(input) {
    if (!input.files[0]) return;
    // Nuevo archivo elegido: si venias de haber hecho click en la X, se
    // cancela ese borrado (vas a reemplazar, no eliminar).
    eliminarImagenPrincipal = false;
    const reader = new FileReader();
    reader.onload = e => setMainPreview(e.target.result);
    reader.readAsDataURL(input.files[0]);
}

async function guardarProducto() {
    const nombre = document.getElementById('f-nombre').value.trim();
    const stock  = document.getElementById('f-stock').value;

    if (!nombre) { mostrarMsg('El nombre es requerido.', false); return; }
    if (stock === '' || parseInt(stock) < 0) { mostrarMsg('Ingresa un stock válido.', false); return; }

    const btn = document.getElementById('btn-guardar');
    btn.disabled = true; btn.innerHTML = '<div class="spinner"></div> Guardando...';

    const form = new FormData();
    form.append('producto_id', modalProductoId);
    form.append('nombre', nombre);
    form.append('codigo', document.getElementById('f-codigo').value.trim());
    form.append('marca', document.getElementById('f-marca').value.trim());
    form.append('um', document.getElementById('f-um').value.trim());
    form.append('categoria_id', document.getElementById('f-categoria').value);
    form.append('costo_anterior', document.getElementById('f-costo-anterior').value || 0);
    form.append('costo_actual', document.getElementById('f-costo-actual').value || 0);
    form.append('minimo_porcentaje', document.getElementById('f-minimo-pct').value || 0);
    form.append('lista_porcentaje', document.getElementById('f-lista-pct').value || 0);
    form.append('stock', stock);
    form.append('codigo_barras', document.getElementById('f-codigo-barras').value.trim());
    form.append('descripcion', document.getElementById('f-descripcion').value.trim());
    form.append('etiquetas', JSON.stringify(tagsActuales));

    form.append('activo', document.getElementById('f-activo').checked ? '1' : '0');
    const imgFile = document.getElementById('f-imagen').files[0];
    if (imgFile) form.append('imagen', imgFile);
    if (eliminarImagenPrincipal && !imgFile) form.append('eliminar_imagen_principal', '1');

    extraSlots.forEach((data, idx) => {
        if (data && data.file) form.append('imagen_extra_' + (idx + 1), data.file);
    });
    form.append('eliminar_imagenes', JSON.stringify(eliminarImagenesIds));

    const res  = await fetch(window.BASE_URL + '/admin/api.php?action=guardar_producto', { method: 'POST', body: form });
    const data = await res.json();
    btn.disabled = false; btn.innerHTML = '<i class="fas fa-save"></i> Guardar producto';

    if (data.success) {
        showToast('Producto guardado', 'success');
        setTimeout(() => location.reload(), 800);
    } else {
        mostrarMsg(data.error || 'Error al guardar', false);
    }
}

function mostrarMsg(texto, ok) {
    const msg = document.getElementById('modal-msg');
    msg.style.display = 'block';
    msg.className = ok ? 'alert alert-success' : 'alert alert-error';
    msg.textContent = texto;
}
</script>

<?php endif; // end tab switch ?>
