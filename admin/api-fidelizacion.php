<?php
$adminPage  = 'api_fidelizacion';
$adminTitle = 'Configurar Api';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/../includes/fidelizacion_api.php';

$pdo = getDB();

// ── Guardar la configuración de la API de fidelización ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion_fid'] ?? '') === 'guardar_fid_config') {
    $url   = trim((string) ($_POST['fid_url'] ?? ''));
    $token = trim((string) ($_POST['fid_token'] ?? ''));

    if ($url === '') {
        setFlashToast('Escribe la URL base de la API de fidelización.', 'error');
    } elseif (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
        setFlashToast('La URL base no es válida.', 'error');
    } else {
        $pdo->prepare('UPDATE config SET fidelizacion_api_url = ?, fidelizacion_api_token = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$url, $token, TIENDA_ID]);
        setFlashToast('Configuración de la API de fidelización guardada.', 'success');
    }
    header('Location: ' . BASE_URL . '/admin/api-fidelizacion.php'); exit;
}

$cfgStmt = $pdo->prepare('SELECT fidelizacion_api_url, fidelizacion_api_token FROM config WHERE id = ?');
$cfgStmt->execute([TIENDA_ID]);
$cfg = $cfgStmt->fetch() ?: ['fidelizacion_api_url' => '', 'fidelizacion_api_token' => ''];

// Con configuración guardada, el formulario arranca bloqueado (Editar para cambiar).
$bloqueado = $cfg['fidelizacion_api_url'] !== '';
?>

<?php adminSeccionTabs('fidelizacion'); ?>

<!-- Card 1: conexión -->
<div class="card" style="margin-top:20px">
    <div class="card-title"><i class="fas fa-plug"></i> Conexión con la API de fidelización</div>
    <p style="color:var(--text-muted);font-size:.85rem;margin-bottom:16px">
        Conecta la tienda con el ERP (FOXSOFT) para consultar la afiliación de un cliente y su kardex de puntos.
        La documentación no define el método de autenticación: el token se envía como <code>Authorization: Bearer</code>.
    </p>

    <form method="POST" id="form-fid">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
        <input type="hidden" name="accion_fid" value="guardar_fid_config">

        <div class="form-group">
            <label class="form-label">URL base</label>
            <input type="url" name="fid_url" id="fid-url" class="form-control" placeholder="https://pruebas.wintacsac.com"
                   value="<?= htmlspecialchars($cfg['fidelizacion_api_url']) ?>" style="font-family:monospace" <?= $bloqueado ? 'disabled' : '' ?>>
            <div class="form-hint">Sin ruta. La tienda agrega <code>/api/prueba/puntos/...</code> según la operación.</div>
        </div>

        <div class="form-group">
            <label class="form-label">Bearer token</label>
            <div style="display:flex;gap:6px">
                <input type="password" name="fid_token" id="fid-token" class="form-control" placeholder="xxxxxxxxxxxxxxxxxxxx"
                       value="<?= htmlspecialchars($cfg['fidelizacion_api_token']) ?>" style="font-family:monospace" autocomplete="off" <?= $bloqueado ? 'disabled' : '' ?>>
                <button type="button" class="btn btn-secondary" onclick="fidVerToken(this)" style="white-space:nowrap"><i class="fas fa-eye"></i> Ver</button>
            </div>
            <div class="form-hint">Se envía como <code>Authorization: Bearer &lt;token&gt;</code> en cada consulta.</div>
        </div>

        <div style="display:flex;gap:10px">
            <button type="submit" id="btn-guardar-fid" class="btn btn-primary" style="font-size:.83rem" <?= $bloqueado ? 'disabled' : '' ?>>
                <i class="fas fa-save"></i> Guardar configuración
            </button>
            <button type="button" id="btn-editar-fid" class="btn btn-secondary" onclick="fidEditar()"
                    style="font-size:.83rem;display:<?= $bloqueado ? 'inline-flex' : 'none' ?>">
                <i class="fas fa-pen"></i> Editar
            </button>
        </div>
    </form>
</div>

<!-- Card 2: prueba manual (solo lectura) -->
<div class="card" style="margin-top:20px">
    <div class="card-title"><i class="fas fa-flask"></i> Prueba manual</div>
    <p style="color:var(--text-muted);font-size:.85rem;margin-bottom:16px">
        Las consultas usan la URL y el token del formulario de arriba, así que puedes probar antes de guardar.
        Solo son consultas de lectura: registro, login y cambio de contraseña no están en esta pantalla.
    </p>

    <!-- Validar afiliación por DNI -->
    <div class="form-group">
        <label class="form-label">Validar afiliación por DNI</label>
        <div style="display:flex;gap:6px">
            <input type="text" id="fid-dni" class="form-control" maxlength="8" inputmode="numeric" placeholder="DNI de 8 dígitos">
            <button type="button" class="btn btn-secondary" onclick="fidValidar(this)" style="white-space:nowrap">
                <i class="fas fa-id-card"></i> Validar DNI
            </button>
        </div>
    </div>
    <div id="fid-validar-msg" style="font-size:.85rem;margin-bottom:8px"></div>
    <div id="fid-validar-resultado" style="overflow:auto;margin-bottom:18px"></div>

    <!-- Kardex -->
    <div class="form-group">
        <label class="form-label">Consultar kardex de puntos</label>
        <div style="display:flex;gap:6px">
            <input type="text" id="fid-codigo" class="form-control" maxlength="10" placeholder="Código de cliente (10 caracteres)">
            <button type="button" class="btn btn-secondary" onclick="fidKardex(this)" style="white-space:nowrap">
                <i class="fas fa-list"></i> Consultar kardex
            </button>
        </div>
    </div>
    <div id="fid-kardex-msg" style="font-size:.85rem;margin-bottom:8px"></div>
    <div id="fid-kardex-resultado" style="overflow:auto"></div>
</div>

<script>
// Desbloquea el formulario de configuración para editarlo.
function fidEditar() {
    document.querySelectorAll('#form-fid input:not([type=hidden])').forEach(el => el.disabled = false);
    document.getElementById('btn-guardar-fid').disabled = false;
    document.getElementById('btn-editar-fid').style.display = 'none';
}
function fidVerToken(btn) {
    const el = document.getElementById('fid-token');
    el.type = el.type === 'password' ? 'text' : 'password';
    btn.innerHTML = el.type === 'text' ? '<i class="fas fa-eye-slash"></i> Ocultar' : '<i class="fas fa-eye"></i> Ver';
}

function fidMsg(id, texto, tipo) {
    const el = document.getElementById(id);
    el.textContent = texto;
    el.style.color = tipo === 'error' ? 'var(--danger)' : (tipo === 'ok' ? '#166534' : 'var(--text-muted)');
}
function fidCampos() {
    return {
        url:   document.getElementById('fid-url').value.trim(),
        token: document.getElementById('fid-token').value.trim(),
    };
}
// Muestra lo que devuelve la API tal cual: objeto → clave/valor; lista → una fila por elemento.
function fidTablaGenerica(datos) {
    const t = document.createElement("table");
    t.className = "data-table";
    const texto = v => (v === null || v === undefined) ? "null" : (typeof v === "object" ? JSON.stringify(v) : String(v));
    if (!Array.isArray(datos)) {
        const cuerpo = t.createTBody();
        Object.entries(datos).forEach(([k, v]) => {
            const fila = cuerpo.insertRow();
            fila.insertCell().textContent = k;
            fila.insertCell().textContent = texto(v);
        });
        return t;
    }
    const claves = [...new Set(datos.flatMap(f => Object.keys(f)))];
    const cab = t.createTHead().insertRow();
    claves.forEach(k => { const th = document.createElement("th"); th.textContent = k; cab.appendChild(th); });
    const cuerpo = t.createTBody();
    datos.forEach(f => {
        const fila = cuerpo.insertRow();
        claves.forEach(k => fila.insertCell().textContent = texto(f[k]));
    });
    return t;
}
async function fidLlamar(accion, cuerpo, msgId, btn) {
    btn.disabled = true;
    try {
        const r = await fetch('api.php?action=' + accion, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ...cuerpo, ...fidCampos() }),
        });
        return await r.json();
    } catch (e) {
        fidMsg(msgId, 'No se pudo consultar: ' + e.message, 'error');
        return null;
    } finally {
        btn.disabled = false;
    }
}

async function fidValidar(btn) {
    const dni = document.getElementById('fid-dni').value.trim();
    const cont = document.getElementById('fid-validar-resultado');
    cont.replaceChildren();
    if (!/^\d{8}$/.test(dni)) { fidMsg('fid-validar-msg', 'El DNI debe tener 8 dígitos.', 'error'); return; }
    fidMsg('fid-validar-msg', 'Consultando…', 'info');
    const j = await fidLlamar('fid_validar', { dni }, 'fid-validar-msg', btn);
    if (!j) return;
    if (!j.success) { fidMsg('fid-validar-msg', j.error + (j.http ? ' (HTTP ' + j.http + ' · ' + j.segundos + ' s)' : ''), 'error'); return; }
    fidMsg('fid-validar-msg', 'HTTP ' + j.http + ' · ' + j.segundos + ' s', 'ok');
    cont.appendChild(fidTablaGenerica(j.data));
}

async function fidKardex(btn) {
    const codigo = document.getElementById('fid-codigo').value.trim();
    const cont = document.getElementById('fid-kardex-resultado');
    cont.replaceChildren();
    if (codigo === '') { fidMsg('fid-kardex-msg', 'Escribe el código de cliente.', 'error'); return; }
    fidMsg('fid-kardex-msg', 'Consultando…', 'info');
    const j = await fidLlamar('fid_kardex', { codigoCliente: codigo }, 'fid-kardex-msg', btn);
    if (!j) return;
    if (!j.success) { fidMsg('fid-kardex-msg', j.error + (j.http ? ' (HTTP ' + j.http + ' · ' + j.segundos + ' s)' : ''), 'error'); return; }
    fidMsg('fid-kardex-msg', 'HTTP ' + j.http + ' · ' + j.segundos + ' s · ' + j.data.length + ' movimiento(s).', 'ok');
    if (j.data.length) cont.appendChild(fidTablaGenerica(j.data));
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
