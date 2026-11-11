<?php
// Auth y rol ANTES de emitir HTML: solo un admin gestiona los usuarios del panel.
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/includes/roles.php';
if (empty($_SESSION['admin_id'])) {
    header('Location: ' . BASE_URL . '/admin/login.php');
    exit;
}
requireRol(['admin']);

$adminPage  = 'usuarios';
$adminTitle = 'Usuarios';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/../includes/identidad.php';

$pdo     = getDB();
$yoId    = (int) $_SESSION['admin_id'];
$success = '';
$error   = '';
const ROLES_ADMIN = ['admin' => 'Administrador', 'cajero' => 'Cajero'];

// ¿Quedaría la tienda sin ningún admin activo si $id deja de serlo? (bloquea filas)
function quedariaSinAdmin(PDO $pdo, int $id): bool {
    $st = $pdo->prepare("SELECT id FROM admin_usuarios WHERE tienda_id = ? AND rol = 'admin' AND activo = TRUE FOR UPDATE");
    $st->execute([TIENDA_ID]);
    $otros = array_filter($st->fetchAll(PDO::FETCH_COLUMN), fn($x) => (int) $x !== $id);
    return count($otros) === 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';
    $id     = (int) ($_POST['id'] ?? 0);
    try {
        if ($accion === 'crear') {
            $nombre = trim($_POST['nombre'] ?? '');
            $email  = trim($_POST['email'] ?? '');
            $pass   = $_POST['password'] ?? '';
            $rol    = $_POST['rol'] ?? '';
            if ($nombre === '' || $email === '') {
                $error = 'Nombre y correo son obligatorios.';
            } elseif (!isset(ROLES_ADMIN[$rol])) {
                $error = 'Rol no válido.';
            } elseif (mb_strlen($pass) < 8) {
                $error = 'La contraseña debe tener al menos 8 caracteres.';
            } else {
                $dup = $pdo->prepare('SELECT 1 FROM admin_usuarios WHERE tienda_id = ? AND LOWER(email) = LOWER(?)');
                $dup->execute([TIENDA_ID, $email]);
                if ($dup->fetchColumn()) {
                    $error = 'Ya existe un usuario con ese correo.';
                } else {
                    $st = $pdo->prepare('INSERT INTO admin_usuarios (tienda_id, nombre, email, password_hash, rol) VALUES (?, ?, ?, ?, ?) RETURNING id');
                    $st->execute([TIENDA_ID, $nombre, $email, password_hash($pass, PASSWORD_DEFAULT), $rol]);
                    $nuevo = (int) $st->fetchColumn();
                    registrarEvento($pdo, $yoId, 'usuario_crear', 'admin_usuarios', $nuevo, ['email' => $email, 'rol' => $rol]);
                    $success = 'Usuario creado.';
                }
            }
        } elseif (in_array($accion, ['rol', 'activo', 'password'], true)) {
            $pdo->beginTransaction();
            $st = $pdo->prepare('SELECT * FROM admin_usuarios WHERE id = ? AND tienda_id = ? FOR UPDATE');
            $st->execute([$id, TIENDA_ID]);
            $u = $st->fetch();
            if (!$u) {
                $pdo->rollBack();
                $error = 'Usuario no encontrado.';
            } elseif ($accion === 'rol') {
                $rol = $_POST['rol'] ?? '';
                if (!isset(ROLES_ADMIN[$rol])) {
                    $pdo->rollBack(); $error = 'Rol no válido.';
                } elseif ($rol !== 'admin' && $u['rol'] === 'admin' && $u['activo'] && quedariaSinAdmin($pdo, $id)) {
                    $pdo->rollBack(); $error = 'Debe quedar al menos un administrador activo.';
                } else {
                    $pdo->prepare('UPDATE admin_usuarios SET rol = ? WHERE id = ?')->execute([$rol, $id]);
                    registrarEvento($pdo, $yoId, 'usuario_rol', 'admin_usuarios', $id, ['de' => $u['rol'], 'a' => $rol]);
                    $pdo->commit();
                    $success = 'Rol actualizado.';
                }
            } elseif ($accion === 'activo') {
                $nuevoActivo = !$u['activo'];
                if (!$nuevoActivo && $u['rol'] === 'admin' && quedariaSinAdmin($pdo, $id)) {
                    $pdo->rollBack(); $error = 'Debe quedar al menos un administrador activo.';
                } else {
                    $pdo->prepare('UPDATE admin_usuarios SET activo = ? WHERE id = ?')->execute([$nuevoActivo ? 't' : 'f', $id]);
                    registrarEvento($pdo, $yoId, $nuevoActivo ? 'usuario_activar' : 'usuario_desactivar', 'admin_usuarios', $id, ['email' => $u['email']]);
                    $pdo->commit();
                    $success = $nuevoActivo ? 'Usuario activado.' : 'Usuario desactivado.';
                }
            } else { // password
                $pass = $_POST['password'] ?? '';
                if (mb_strlen($pass) < 8) {
                    $pdo->rollBack(); $error = 'La contraseña debe tener al menos 8 caracteres.';
                } else {
                    $pdo->prepare('UPDATE admin_usuarios SET password_hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $id]);
                    registrarEvento($pdo, $yoId, 'usuario_password', 'admin_usuarios', $id, ['email' => $u['email']]);
                    $pdo->commit();
                    $success = 'Contraseña restablecida.';
                }
            }
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('admin/usuarios.php: ' . $e->getMessage());
        $error = 'No se pudo completar la acción.';
    }
}

$lista = $pdo->prepare('SELECT id, nombre, email, rol, activo, created_at FROM admin_usuarios WHERE tienda_id = ? ORDER BY activo DESC, nombre');
$lista->execute([TIENDA_ID]);
$usuarios = $lista->fetchAll();
?>

<?php adminSeccionTabs('configuracion'); ?>

<?php if ($success): ?>
<div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
<div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-title"><i class="fas fa-user-shield"></i> Usuarios del panel</div>
    <p style="font-size:.85rem;color:var(--text-muted);margin-bottom:14px">
        <strong>Administrador</strong> accede a todo el panel. <strong>Cajero</strong> solo ve <em>Validar en caja</em>.
    </p>
    <div style="overflow-x:auto">
    <table class="data-table">
        <thead><tr><th>Nombre</th><th>Correo</th><th>Rol</th><th>Estado</th><th>Acciones</th></tr></thead>
        <tbody>
        <?php foreach ($usuarios as $u): ?>
        <tr>
            <td><?= htmlspecialchars($u['nombre']) ?><?= (int) $u['id'] === $yoId ? ' <small style="color:var(--text-muted)">(tú)</small>' : '' ?></td>
            <td><?= htmlspecialchars($u['email']) ?></td>
            <td>
                <form method="POST" style="display:flex;gap:6px;align-items:center">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <input type="hidden" name="accion" value="rol">
                    <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                    <select name="rol" class="form-control" style="padding:4px 8px;font-size:.8rem" onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()">
                        <?php foreach (ROLES_ADMIN as $k => $lbl): ?>
                        <option value="<?= $k ?>"<?= $u['rol'] === $k ? ' selected' : '' ?>><?= $lbl ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </td>
            <td><?= $u['activo'] ? 'Activo' : 'Inactivo' ?></td>
            <td>
                <div style="display:flex;gap:6px;flex-wrap:wrap">
                    <form method="POST">
                        <input type="hidden" name="accion" value="activo">
                        <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                        <button type="submit" class="btn btn-secondary" style="padding:4px 10px;font-size:.78rem"><?= $u['activo'] ? 'Desactivar' : 'Activar' ?></button>
                    </form>
                    <form method="POST" style="display:flex;gap:4px">
                        <input type="hidden" name="accion" value="password">
                        <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                        <input type="password" name="password" class="form-control" minlength="8" placeholder="Nueva contraseña" autocomplete="new-password" required style="padding:4px 8px;font-size:.8rem;width:150px">
                        <button type="submit" class="btn btn-secondary" style="padding:4px 10px;font-size:.78rem">Restablecer</button>
                    </form>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<div class="card" style="max-width:560px">
    <div class="card-title"><i class="fas fa-user-plus"></i> Nuevo usuario</div>
    <form method="POST">
        <input type="hidden" name="accion" value="crear">
        <div class="form-group"><label>Nombre</label>
            <input type="text" name="nombre" class="form-control" maxlength="100" required></div>
        <div class="form-group"><label>Correo</label>
            <input type="text" name="email" class="form-control" maxlength="150" required></div>
        <div class="form-group"><label>Contraseña (mínimo 8 caracteres)</label>
            <input type="password" name="password" class="form-control" minlength="8" autocomplete="new-password" required></div>
        <div class="form-group"><label>Rol</label>
            <select name="rol" class="form-control">
                <?php foreach (ROLES_ADMIN as $k => $lbl): ?>
                <option value="<?= $k ?>"><?= $lbl ?></option>
                <?php endforeach; ?>
            </select></div>
        <button type="submit" class="btn btn-primary"><i class="fas fa-plus"></i> Crear usuario</button>
    </form>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
