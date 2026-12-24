<?php
$adminPage  = 'clientes';
$adminTitle = 'Clientes';
require_once __DIR__ . '/includes/header.php';


$pdo = getDB();
$q = trim($_GET['q'] ?? '');

$where = '1=1';
$params = [];
if ($q) {
    $where = 'c.nombre ILIKE :q OR c.email ILIKE :q OR c.celular ILIKE :q OR c.dni ILIKE :q';
    $params['q'] = "%$q%";
}

$clientes = $pdo->prepare("
    SELECT c.*,
           CASE WHEN c.ultimo_actividad >= NOW() - make_interval(mins => 5) THEN 1 ELSE 0 END AS en_linea,
           COUNT(p.id)                                                         AS total_pedidos,
           COALESCE(SUM(p.total) FILTER (WHERE p.estado != 'cancelado'), 0)    AS total_gastado,
           MAX(p.created_at)                                                   AS ultimo_pedido
    FROM clientes c
    LEFT JOIN pedidos p ON p.cliente_id = c.id
    WHERE $where
    GROUP BY c.id
    ORDER BY total_gastado DESC
");
$clientes->execute($params);
$clientes = $clientes->fetchAll();

$esAdminRol = adminRol() === 'admin';

$totals = $pdo->query("
    SELECT COUNT(*) AS total,
           COUNT(*) FILTER (WHERE activo = TRUE) AS activos
    FROM clientes
")->fetch();
?>

<div class="admin-topbar">
    <div>
        <h1 class="admin-page-title"><i class="fas fa-users"></i> Clientes</h1>
        <p style="color:var(--text-muted);font-size:.83rem;margin-top:2px">
            <?= $totals['total'] ?> registrados · <?= $totals['activos'] ?> activos
        </p>
    </div>
</div>

<!-- Búsqueda -->
<div style="display:flex;gap:10px;margin-bottom:20px">
    <div style="position:relative;flex:1;max-width:360px">
        <input type="text" id="f-q" class="form-control" value="<?= htmlspecialchars($q) ?>"
               placeholder="Buscar por nombre, email, celular o DNI..."
               onkeydown="if(event.key==='Enter')buscar()"
               style="padding-left:36px">
        <i class="fas fa-search" style="position:absolute;left:11px;top:50%;transform:translateY(-50%);color:var(--text-light);font-size:.85rem"></i>
    </div>
    <button onclick="buscar()" class="btn btn-primary"><i class="fas fa-search"></i> Buscar</button>
    <?php if ($q): ?>
    <a href="<?= BASE_URL ?>/admin/clientes.php" class="btn btn-secondary"><i class="fas fa-times"></i> Limpiar</a>
    <?php endif; ?>
</div>

<div class="table-wrapper">
    <table class="data-table">
        <thead>
            <tr>
                <th>Cliente</th>
                <th>Contacto</th>
                <th>DNI</th>
                <th>Ubicación</th>
                <th>Pedidos</th>
                <th>Total gastado</th>
                <th>Último pedido</th>
                <th>Estado</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        <?php if (!$clientes): ?>
        <tr><td colspan="9" style="text-align:center;color:var(--text-muted);padding:40px">Sin resultados</td></tr>
        <?php endif; ?>
        <?php foreach ($clientes as $c): ?>
        <tr id="cli-<?= $c['id'] ?>" class="cli-fila" onclick="verCliente(<?= (int) $c['id'] ?>)" style="cursor:pointer" title="Ver detalle">
            <td>
                <div style="display:flex;align-items:center;gap:10px">
                    <div style="width:36px;height:36px;background:var(--primary);border-radius:50%;display:flex;align-items:center;justify-content:center;color:#fff;font-weight:700;font-size:.85rem;flex-shrink:0">
                        <?= strtoupper(substr($c['nombre'], 0, 1)) ?>
                    </div>
                    <div>
                        <div style="font-weight:600;font-size:.9rem"><?= htmlspecialchars($c['nombre'] . ' ' . $c['apellidos']) ?></div>
                        <div style="font-size:.75rem;color:var(--text-muted)"><?= htmlspecialchars($c['email']) ?></div>
                    </div>
                </div>
            </td>
            <td style="font-size:.87rem"><?= htmlspecialchars($c['celular'] ?: '—') ?></td>
            <td style="font-family:monospace;font-size:.85rem"><?= htmlspecialchars($c['dni'] ?: '—') ?></td>
            <td style="font-size:.83rem;color:var(--text-muted)">
                <?php $ub = array_filter([$c['distrito'], $c['ciudad']]); echo htmlspecialchars(implode(', ', $ub) ?: '—'); ?>
            </td>
            <td style="text-align:center">
                <span style="background:var(--primary-bg);color:var(--primary);border-radius:20px;padding:2px 10px;font-weight:700;font-size:.82rem">
                    <?= $c['total_pedidos'] ?>
                </span>
            </td>
            <td style="font-weight:700;color:var(--success)">
                <?= $c['total_gastado'] > 0 ? 'S/ ' . number_format($c['total_gastado'], 2) : '—' ?>
            </td>
            <td style="font-size:.82rem;color:var(--text-muted)">
                <?= $c['ultimo_pedido'] ? date('d/m/Y', strtotime($c['ultimo_pedido'])) : '—' ?>
            </td>
            <td>
                <?php
                    // Estado: Inactivo si la cuenta está desactivada; si está activa, En línea o Fuera de línea.
                    $estadoTxt = !$c['activo'] ? 'Inactivo' : ($c['en_linea'] ? 'En línea' : 'Fuera de línea');
                    $estadoBg  = !$c['activo'] ? 'var(--danger-bg)' : ($c['en_linea'] ? 'var(--success-bg)' : '#e5e7eb');
                    $estadoFg  = !$c['activo'] ? 'var(--danger)' : ($c['en_linea'] ? 'var(--success)' : '#4b5563');
                ?>
                <span style="background:<?= $estadoBg ?>;color:<?= $estadoFg ?>;border-radius:20px;padding:2px 10px;font-size:.73rem;font-weight:700">
                    <?= $estadoTxt ?>
                </span>
            </td>
            <td>
                <div style="display:flex;gap:6px">
                    <button onclick="event.stopPropagation(); verCliente(<?= $c['id'] ?>)" class="btn btn-secondary" style="padding:5px 10px;font-size:.75rem" title="Ver detalle">
                        <i class="fas fa-eye"></i>
                    </button>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<!-- Modal: cambiar contraseña de la tienda (el cliente no puede recuperarla) -->
<div id="modal-clave" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:200;align-items:center;justify-content:center">
    <div style="background:#fff;border-radius:var(--radius-lg);padding:28px;max-width:420px;width:92%;box-shadow:var(--shadow-lg)">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
            <h3 style="font-weight:700">Cambiar contraseña</h3>
            <button type="button" onclick="cerrarCambioClave()" style="background:none;border:none;cursor:pointer;font-size:1.3rem;color:var(--text-muted)">×</button>
        </div>
        <p style="font-size:.9rem;color:var(--text-muted);margin-bottom:16px">
            Cliente: <strong id="clave-cli-nombre" style="color:var(--text)"></strong>
        </p>
        <div class="form-group">
            <label class="form-label">Nueva contraseña</label>
            <div style="position:relative">
                <input type="password" id="clave-cli-nueva" class="form-control" minlength="8" maxlength="12" autocomplete="new-password" placeholder="8 a 12 caracteres" style="padding-right:42px">
                <button type="button" onclick="toggleClaveCli(this)" tabindex="-1" aria-label="Mostrar u ocultar contraseña"
                        style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--text-muted);font-size:.9rem;padding:4px">
                    <i class="fas fa-eye"></i>
                </button>
            </div>
            <div class="form-hint">Entre 8 y 12 caracteres, con al menos una letra y un número, sin espacios.</div>
        </div>
        <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:18px">
            <button type="button" class="btn btn-secondary" onclick="cerrarCambioClave()">Cancelar</button>
            <button type="button" class="btn btn-primary" id="clave-cli-guardar" onclick="guardarClaveCliente()">Guardar</button>
        </div>
    </div>
</div>

<!-- Modal detalle cliente -->
<div id="modal-cli" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:200;align-items:center;justify-content:center">
    <div style="background:#fff;border-radius:var(--radius-lg);padding:28px;max-width:780px;width:94%;max-height:90vh;overflow-y:auto;box-shadow:var(--shadow-lg)">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
            <h3 style="font-weight:700">Detalle del cliente</h3>
            <button onclick="document.getElementById('modal-cli').style.display='none'" style="background:none;border:none;cursor:pointer;font-size:1.3rem;color:var(--text-muted)">×</button>
        </div>
        <div id="modal-cli-content"></div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<script>
function buscar() {
    window.location = window.BASE_URL + '/admin/clientes.php?q=' + encodeURIComponent(document.getElementById('f-q').value);
}

async function toggleCliente(id, activo) {
    const label = activo ? 'activar' : 'desactivar';
    if (!confirm(`¿${label} este cliente?`)) return;
    const res  = await fetch(window.BASE_URL + '/admin/api.php?action=toggle_cliente', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({id, activo: activo === true || activo === 'true'})
    });
    const data = await res.json();
    if (data.success) { showToast('Cliente actualizado', 'success'); setTimeout(() => location.reload(), 700); }
    else showToast(data.error, 'error');
}

// Pedido de eliminación del titular: borra sus datos personales y desactiva la
// cuenta (los movimientos de puntos se conservan). Se confirma escribiendo el DNI.
async function anonimizarCliente(id, tieneDni) {
    const pide = tieneDni ? 'el DNI' : 'el correo';
    const conf = prompt(`Anonimizar esta cuenta borra su nombre, correo, celular, dirección y DNI, y la desactiva. No se puede deshacer.

Para confirmar, escribe ${pide} de la cuenta:`);
    if (conf === null || conf.trim() === '') return;
    const res  = await fetch(window.BASE_URL + '/admin/api.php?action=anonimizar_cliente', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({id, confirmacion: conf.trim()})
    });
    const data = await res.json();
    if (data.success) { showToast('Cuenta anonimizada', 'success'); setTimeout(() => location.reload(), 700); }
    else showToast(data.error, 'error');
}

// Eliminar cliente: solo cuentas fuera del ERP. Borra la cuenta de la tienda.
async function eliminarCliente(id, nombre) {
    if (!confirm(`¿Eliminar a ${nombre || 'este cliente'} de la tienda?\n\nSe borra la cuenta. No se puede deshacer. No afecta al ERP.`)) return;
    const res  = await fetch(window.BASE_URL + '/admin/api.php?action=eliminar_cliente', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({id})
    });
    const data = await res.json();
    if (data.success) { showToast('Cliente eliminado', 'success'); setTimeout(() => location.reload(), 700); }
    else showToast(data.error, 'error');
}

// Cambio de contraseña de la tienda por el admin (no toca el ERP).
let claveClienteId = null;
function abrirCambioClave(id, nombre) {
    claveClienteId = id;
    document.getElementById('clave-cli-nombre').textContent = nombre || '';
    const inp = document.getElementById('clave-cli-nueva');
    inp.value = '';
    inp.type = 'password';
    document.getElementById('modal-clave').style.display = 'flex';
    inp.focus();
}
function cerrarCambioClave() {
    document.getElementById('modal-clave').style.display = 'none';
    claveClienteId = null;
}
function toggleClaveCli(btn) {
    const inp = document.getElementById('clave-cli-nueva');
    const mostrar = inp.type === 'password';
    inp.type = mostrar ? 'text' : 'password';
    btn.querySelector('i').className = mostrar ? 'fas fa-eye-slash' : 'fas fa-eye';
}
async function guardarClaveCliente() {
    const pwd = document.getElementById('clave-cli-nueva').value;
    if (!/^(?=.*[A-Za-z])(?=.*\d)\S{8,12}$/.test(pwd)) {
        showToast('La contraseña debe tener entre 8 y 12 caracteres, con al menos una letra y un número, y sin espacios.', 'error');
        return;
    }
    const btn = document.getElementById('clave-cli-guardar');
    btn.disabled = true;
    try {
        const res  = await fetch(window.BASE_URL + '/admin/api.php?action=cambiar_clave_cliente', {
            method: 'POST',
            headers: {'Content-Type':'application/json'},
            body: JSON.stringify({id: claveClienteId, password: pwd})
        });
        const data = await res.json();
        if (data.success) {
            showToast('Contraseña cambiada. Avísale al cliente.', 'success');
            cerrarCambioClave();
        } else {
            showToast(data.error, 'error');
        }
    } finally {
        btn.disabled = false;
    }
}

// ── Detalle del cliente: información, edición, actividad, puntos, pedidos, auditoría y acciones ──
let clienteDetalle = null;
const esAdminRol = <?= $esAdminRol ? 'true' : 'false' ?>;

function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
}
function fmtFecha(s) { return s ? new Date(s).toLocaleDateString('es-PE') : '—'; }
function fmtFechaHora(s) { return s ? new Date(s).toLocaleString('es-PE') : 'Nunca'; }
function campo(etiqueta, valor) {
    return `<div style="padding:7px 0;border-bottom:1px solid var(--border)">
        <div style="font-size:.74rem;color:var(--text-muted);text-transform:uppercase;letter-spacing:.04em">${etiqueta}</div>
        <div style="font-size:.92rem;font-weight:600">${valor ? esc(valor) : '—'}</div>
    </div>`;
}
function seccion(titulo, icono, contenido) {
    return `<div style="margin-bottom:20px">
        <div style="font-weight:700;font-size:.85rem;margin-bottom:8px;color:var(--text-muted);text-transform:uppercase;letter-spacing:.04em"><i class="fas ${icono}"></i> ${titulo}</div>
        ${contenido}
    </div>`;
}

async function verCliente(id) {
    document.getElementById('modal-cli').style.display = 'flex';
    document.getElementById('modal-cli-content').innerHTML = '<div class="loading-overlay"><div class="spinner"></div></div>';
    const res  = await fetch(window.BASE_URL + '/admin/api.php?action=detalle_cliente&id=' + id);
    const data = await res.json();
    if (!data.success) {
        document.getElementById('modal-cli-content').innerHTML = `<div class="alert alert-error">${esc(data.error || 'No se pudo cargar el cliente.')}</div>`;
        return;
    }
    clienteDetalle = data;
    pintarDetalle(false);
}

function pintarDetalle(editando) {
    const d = clienteDetalle, c = d.cliente, pedidos = d.pedidos, puntos = d.puntos;
    const anonimizado = /^anonimizado-\d+@invalid\.local$/i.test(c.email || '');
    const enErp = (c.codigo_erp || '').trim() !== '';
    const nombreCompleto = `${c.nombre || ''} ${c.apellido_paterno || ''} ${c.apellido_materno || ''}`.replace(/\s+/g, ' ').trim();
    const estadoColors = {pendiente:'#f59e0b',confirmado:'#3b82f6',enviado:'#8b5cf6',entregado:'#10b981',cancelado:'#ef4444'};
    const conceptos = {'01': 'Bienvenida'};
    const accionesAuditoria = {
        editar_cliente: 'Datos editados',
        cambiar_clave_cliente: 'Contraseña cambiada por el administrador',
        eliminar_cliente: 'Cuenta eliminada',
    };

    // Cabecera
    const cabecera = `
        <div style="display:flex;align-items:center;gap:14px;margin-bottom:20px;padding:16px;background:var(--surface-3);border-radius:10px;flex-wrap:wrap">
            <div style="width:52px;height:52px;background:var(--primary);border-radius:50%;display:flex;align-items:center;justify-content:center;color:#fff;font-size:1.3rem;font-weight:700;flex-shrink:0">
                ${esc((c.nombre || '?').charAt(0).toUpperCase())}
            </div>
            <div style="flex:1;min-width:180px">
                <div style="font-weight:700;font-size:1.02rem">${esc(nombreCompleto)}</div>
                <div style="font-size:.83rem;color:var(--text-muted)">${esc(c.email)}</div>
                <div style="margin-top:4px;display:flex;gap:6px;flex-wrap:wrap">
                    <span style="background:${!c.activo ? 'var(--danger-bg)' : (c.en_linea ? 'var(--success-bg)' : '#e5e7eb')};color:${!c.activo ? 'var(--danger)' : (c.en_linea ? 'var(--success)' : '#4b5563')};border-radius:20px;padding:2px 10px;font-size:.73rem;font-weight:700">${!c.activo ? 'Inactivo' : (c.en_linea ? 'En línea' : 'Fuera de línea')}</span>
                    <span style="background:#e0e7ff;color:#3730a3;border-radius:20px;padding:2px 10px;font-size:.73rem;font-weight:700">${enErp ? 'En el ERP · ' + esc(c.codigo_erp) : 'Solo en la tienda'}</span>
                </div>
            </div>
        </div>`;

    // Información general (ver o editar)
    let info;
    if (editando) {
        info = `
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px 16px">
            <div class="form-group"><label class="form-label">Nombre</label><input class="form-control" id="ed-nombre" value="${esc(c.nombre)}"></div>
            <div class="form-group"><label class="form-label">Apellido paterno</label><input class="form-control" id="ed-paterno" value="${esc(c.apellido_paterno || '')}"></div>
            <div class="form-group"><label class="form-label">Apellido materno</label><input class="form-control" id="ed-materno" value="${esc(c.apellido_materno || '')}"></div>
            <div class="form-group"><label class="form-label">DNI (no editable)</label><input class="form-control" value="${esc(c.dni || '')}" disabled></div>
            <div class="form-group"><label class="form-label">Correo</label><input type="email" class="form-control" id="ed-email" value="${esc(c.email)}"></div>
            <div class="form-group"><label class="form-label">Celular</label><input class="form-control" id="ed-celular" value="${esc(c.celular || '')}"></div>
            <div class="form-group"><label class="form-label">Fecha de nacimiento</label><input type="date" class="form-control" id="ed-fecha" value="${esc(c.fecha_nacimiento || '')}"></div>
            <div class="form-group"><label class="form-label">Dirección</label><input class="form-control" id="ed-direccion" value="${esc(c.direccion || '')}"></div>
            <div class="form-group"><label class="form-label">Distrito</label><input class="form-control" id="ed-distrito" value="${esc(c.distrito || '')}"></div>
            <div class="form-group"><label class="form-label">Ciudad</label><input class="form-control" id="ed-ciudad" value="${esc(c.ciudad || '')}"></div>
        </div>
        <div style="font-size:.8rem;color:var(--text-muted);margin-top:4px">${enErp ? 'Este cliente está en el ERP: los cambios se guardan solo en la tienda.' : 'Los cambios se guardan en la tienda.'}</div>
        <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:14px">
            <button class="btn btn-secondary" onclick="pintarDetalle(false)">Cancelar</button>
            <button class="btn btn-primary" onclick="guardarEdicionCliente(${Number(c.id)})"><i class="fas fa-save"></i> Guardar cambios</button>
        </div>`;
    } else {
        info = `
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 18px">
            ${campo('Nombre', c.nombre)}
            ${campo('Apellido paterno', c.apellido_paterno || c.apellidos)}
            ${campo('Apellido materno', c.apellido_materno)}
            ${campo('DNI', c.dni)}
            ${campo('Correo', c.email)}
            ${campo('Celular', c.celular)}
            ${campo('Fecha de nacimiento', c.fecha_nacimiento ? fmtFecha(c.fecha_nacimiento) : '')}
            ${campo('Distrito', c.distrito)}
            ${campo('Ciudad', c.ciudad)}
        </div>
        <div style="text-align:right;margin-top:10px">
            <button class="btn btn-secondary" onclick="pintarDetalle(true)"><i class="fas fa-pen"></i> Editar datos</button>
        </div>`;
    }

    // Actividad
    const actividad = `
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 18px">
            ${campo('Fecha de registro', fmtFecha(c.created_at))}
            ${campo('Último ingreso', fmtFechaHora(c.ultimo_ingreso))}
            ${campo('Veces que ha ingresado', String(c.ingresos ?? 0))}
            ${campo('Pedidos', String(pedidos.length))}
        </div>`;

    // Puntos (del ERP)
    let puntosHtml;
    if (!enErp) {
        puntosHtml = '<div style="color:var(--text-muted);font-size:.9rem">Esta cuenta no está vinculada al programa de puntos del ERP.</div>';
    } else if (!puntos.ok) {
        puntosHtml = '<div style="color:var(--danger);font-size:.9rem">No se pudieron consultar los puntos en este momento.</div>';
    } else {
        const filas = puntos.movimientos.map(m => {
            const cod = String(m.CodigoConcepto ?? m.codigoConcepto ?? '');
            return `<div style="display:flex;gap:10px;align-items:center;padding:7px 0;border-bottom:1px solid var(--border);font-size:.86rem;flex-wrap:wrap">
                <span style="min-width:150px;color:var(--text-muted)">${fmtFechaHora(m.FechaRegistro ?? m.fechaRegistro)}</span>
                <span style="flex:1">${esc(conceptos[cod] || cod || '—')}</span>
                <span style="font-weight:700">${esc(m.Puntos ?? m.puntos ?? 0)} pts</span>
                <span style="color:#15803d;font-weight:700">saldo ${esc(m.Saldo ?? m.saldo ?? 0)}</span>
            </div>`;
        }).join('');
        puntosHtml = `
            <div style="display:flex;justify-content:space-between;align-items:center;background:#fef9c3;border:1px solid #fde68a;border-radius:10px;padding:12px 16px;margin-bottom:10px;font-weight:700;color:#713f12">
                <span>Saldo de puntos</span><span style="font-size:1.2rem">${esc(puntos.saldo)}</span>
            </div>
            ${filas || '<div style="color:var(--text-muted);text-align:center;padding:12px">Sin movimientos</div>'}`;
    }

    // Pedidos
    const pedidosHtml = pedidos.length ? pedidos.map(p => `
        <div style="display:flex;align-items:center;gap:10px;padding:8px 0;border-bottom:1px solid var(--border);font-size:.84rem;flex-wrap:wrap">
            <span style="font-family:monospace;color:var(--primary);font-weight:600;min-width:130px">${esc(p.codigo)}</span>
            <span style="flex:1;color:var(--text-muted)">${fmtFecha(p.created_at)}</span>
            <span style="background:${(estadoColors[p.estado]||'#94a3b8')}22;color:${estadoColors[p.estado]||'#94a3b8'};padding:1px 8px;border-radius:20px;font-size:.72rem;font-weight:700">${esc(p.estado)}</span>
            <span style="font-weight:700">S/ ${parseFloat(p.total).toFixed(2)}</span>
        </div>`).join('') : '<div style="color:var(--text-muted);text-align:center;padding:16px">Sin pedidos</div>';

    // Auditoría de la cuenta
    const auditoriaHtml = d.auditoria.length ? d.auditoria.map(ev => {
        let extra = '';
        try {
            const det = typeof ev.detalle === 'string' ? JSON.parse(ev.detalle) : ev.detalle;
            if (det && Array.isArray(det.campos) && det.campos.length) extra = ' · campos: ' + det.campos.join(', ');
        } catch (e) {}
        return `<div style="padding:7px 0;border-bottom:1px solid var(--border);font-size:.86rem">
            <span style="color:var(--text-muted);margin-right:8px">${fmtFechaHora(ev.created_at)}</span>
            ${esc(accionesAuditoria[ev.accion] || ev.accion)}${esc(extra)}
        </div>`;
    }).join('') : '<div style="color:var(--text-muted);text-align:center;padding:12px">Sin acciones registradas</div>';

    // Acciones
    const acciones = `
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button class="btn ${c.activo ? 'btn-danger' : 'btn-success'}" onclick="toggleCliente(${Number(c.id)}, ${c.activo ? 'false' : 'true'})">
                <i class="fas fa-${c.activo ? 'ban' : 'check'}"></i> ${c.activo ? 'Desactivar' : 'Activar'}
            </button>
            <button class="btn btn-secondary" onclick="abrirCambioClaveDetalle()"><i class="fas fa-key"></i> Cambiar contraseña</button>
            ${esAdminRol && !enErp ? '<button class="btn btn-danger" onclick="eliminarClienteDetalle()"><i class="fas fa-trash"></i> Eliminar</button>' : ''}
            ${esAdminRol && !anonimizado ? '<button class="btn btn-secondary" style="color:var(--danger)" onclick="anonimizarClienteDetalle()"><i class="fas fa-user-slash"></i> Anonimizar</button>' : ''}
            ${esAdminRol && !anonimizado ? '<span class="anon-ayuda"><button type="button" aria-label="¿Qué hace Anonimizar?" style="width:26px;height:26px;border-radius:50%;padding:0;border:1px solid var(--border);background:var(--surface-2);color:var(--text-muted);font-weight:700;font-size:.8rem;cursor:pointer">?</button><span class="anon-tip">Anonimizar borra sus datos personales (nombre, correo, DNI, celular y dirección) y desactiva la cuenta. Conserva sus pedidos y puntos.</span></span>' : ''}
        </div>
        <style>
        .anon-ayuda { position: relative; display: inline-flex; }
        .anon-ayuda .anon-tip { display: none; position: absolute; bottom: calc(100% + 8px); right: 0; width: 240px; padding: 8px 10px; border-radius: 8px; background: #1f2937; color: #fff; font-size: .78rem; line-height: 1.4; font-weight: 400; text-align: left; box-shadow: 0 4px 12px rgba(0,0,0,.2); z-index: 10; }
        .anon-ayuda:hover .anon-tip, .anon-ayuda:focus-within .anon-tip { display: block; }
        </style>`;

    document.getElementById('modal-cli-content').innerHTML = cabecera
        + seccion('Información general', 'fa-id-card', info)
        + seccion('Actividad', 'fa-chart-line', actividad)
        + seccion('Puntos', 'fa-star', puntosHtml)
        + seccion(`Pedidos (${pedidos.length})`, 'fa-list', pedidosHtml)
        + seccion('Registro', 'fa-clipboard-list', auditoriaHtml)
        + seccion('Acciones', 'fa-gear', acciones);
}

function abrirCambioClaveDetalle() {
    const c = clienteDetalle.cliente;
    abrirCambioClave(c.id, `${c.nombre || ''} ${c.apellidos || ''}`.trim());
}
function eliminarClienteDetalle() {
    const c = clienteDetalle.cliente;
    eliminarCliente(c.id, `${c.nombre || ''} ${c.apellidos || ''}`.trim());
}
function anonimizarClienteDetalle() {
    const c = clienteDetalle.cliente;
    anonimizarCliente(c.id, (c.dni || '').trim() !== '');
}

async function guardarEdicionCliente(id) {
    const v = k => document.getElementById('ed-' + k).value.trim();
    const res  = await fetch(window.BASE_URL + '/admin/api.php?action=editar_cliente', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({
            id,
            nombre: v('nombre'), apellido_paterno: v('paterno'), apellido_materno: v('materno'),
            email: v('email'), celular: v('celular'), fecha_nacimiento: v('fecha'),
            direccion: v('direccion'), distrito: v('distrito'), ciudad: v('ciudad'),
        })
    });
    const data = await res.json();
    if (data.success) {
        showToast('Datos actualizados', 'success');
        verCliente(id);
    } else {
        showToast(data.error, 'error');
    }
}
</script>
