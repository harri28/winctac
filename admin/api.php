<?php
// ============================================================
// API ADMIN — Selvadigital Ecommerce
// ============================================================
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/facturacion.php';
require_once __DIR__ . '/../includes/puntos.php';

function adminLogueado(): bool { return !empty($_SESSION['admin_id']); }

header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? '';
$readOnlyActions = ['detalle_pedido', 'imagenes_producto', 'etiquetas_sugeridas', 'detalle_cliente'];
if (!in_array($action, $readOnlyActions, true)
    && ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrfTokenValido($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null)))) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Solicitud no válida.']);
    exit;
}

if (!adminLogueado()) {
    echo json_encode(['success' => false, 'error' => 'No autorizado']);
    exit;
}
require_once __DIR__ . '/includes/roles.php';
requireAdminSoloRol(true); // el cajero no usa esta API

$pdo    = getDB();

try {
    switch ($action) {

        // ── PEDIDOS ──────────────────────────────────────────
        case 'cambiar_estado':
            $body   = json_decode(file_get_contents('php://input'), true);
            $id     = intval($body['id'] ?? 0);
            $estado = $body['estado'] ?? '';
            if (!in_array($estado, ['pendiente','confirmado','enviado','entregado','cancelado'])) {
                echo json_encode(['success' => false, 'error' => 'Estado no válido']); break;
            }
            $ya = $pdo->prepare('SELECT comprobante_estado FROM pedidos WHERE id = ?');
            $ya->execute([$id]);
            $comprobanteEstado = $ya->fetchColumn();

            $pdo->beginTransaction();
            $pdo->prepare('UPDATE pedidos SET estado = ?, updated_at = NOW() WHERE id = ?')->execute([$estado, $id]);

            if ($estado === 'confirmado') {
                otorgarPuntosPedido($pdo, $id);
            } elseif ($estado === 'cancelado') {
                revertirPuntosPedido($pdo, $id);
            }
            $pdo->commit();

            $facturacion = null;
            if ($estado === 'confirmado' && $comprobanteEstado !== 'emitido') {
                $facturacion = emitirComprobante($pdo, $id);
            }
            echo json_encode(['success' => true, 'facturacion' => $facturacion]);
            break;

        case 'detalle_pedido':
            $id = intval($_GET['id'] ?? 0);
            $p  = $pdo->prepare('
                SELECT p.*,
                       COALESCE(c.nombre, p.cliente_nombre) AS cliente_nombre,
                       c.email AS cliente_email,
                       COALESCE(c.celular, p.cliente_celular) AS cliente_celular
                FROM pedidos p LEFT JOIN clientes c ON c.id = p.cliente_id WHERE p.id = ?
            ');
            $p->execute([$id]);
            $pedido = $p->fetch();
            $det    = $pdo->prepare('SELECT * FROM pedido_detalles WHERE pedido_id = ?');
            $det->execute([$id]);
            echo json_encode(['success' => true, 'pedido' => $pedido, 'detalles' => $det->fetchAll()]);
            break;

        // ── PRODUCTOS ────────────────────────────────────────
        case 'toggle_producto':
            $body       = json_decode(file_get_contents('php://input'), true);
            $productoId = intval($body['producto_id'] ?? 0);
            $activo     = ($body['activo'] ?? true) ? 't' : 'f';
            $pdo->prepare('UPDATE productos SET activo = ?, updated_at = NOW() WHERE id = ? AND tienda_id = ?')->execute([$activo, $productoId, TIENDA_ID]);
            echo json_encode(['success' => true]);
            break;

        case 'toggle_todos':
            $body   = json_decode(file_get_contents('php://input'), true);
            $activo = ($body['activo'] ?? true) ? 't' : 'f';
            $pdo->prepare('UPDATE productos SET activo = ?, updated_at = NOW() WHERE tienda_id = ?')->execute([$activo, TIENDA_ID]);
            echo json_encode(['success' => true]);
            break;

        case 'guardar_producto':
            $productoId  = intval($_POST['producto_id'] ?? 0);
            $nombre      = trim($_POST['nombre'] ?? '');
            $codigo      = trim($_POST['codigo'] ?? '');
            $descripcion = trim($_POST['descripcion'] ?? '');
            $stock       = intval($_POST['stock'] ?? 0);
            $categoriaId = !empty($_POST['categoria_id']) ? intval($_POST['categoria_id']) : null;
            $activo      = (isset($_POST['activo']) && $_POST['activo'] !== '0') ? 't' : 'f';

            $marca            = trim(mb_substr($_POST['marca'] ?? '', 0, 100));
            $um               = trim(mb_substr($_POST['um'] ?? '', 0, 20));
            $costoAnterior    = max(0, floatval($_POST['costo_anterior'] ?? 0));
            $costoActual      = max(0, floatval($_POST['costo_actual'] ?? 0));
            $minimoPorcentaje = floatval($_POST['minimo_porcentaje'] ?? 0);
            $listaPorcentaje  = floatval($_POST['lista_porcentaje'] ?? 0);
            $codigoBarras     = trim(mb_substr($_POST['codigo_barras'] ?? '', 0, 50));

            // El precio de venta (y el mínimo) se calculan del costeo, nunca se
            // escriben a mano. Si todavía no se cargó un costo actual para este
            // producto (caso de productos ya existentes antes de este costeo),
            // se conservan los precios que ya tenía en vez de pisarlos con 0.
            if ($costoActual > 0) {
                $precio       = round($costoActual * (1 + $listaPorcentaje / 100), 2);
                $precioMinimo = round($costoActual * (1 + $minimoPorcentaje / 100), 2);
            } elseif ($productoId) {
                $prevPrecio = $pdo->prepare('SELECT precio, precio_minimo FROM productos WHERE id = ? AND tienda_id = ?');
                $prevPrecio->execute([$productoId, TIENDA_ID]);
                $prev = $prevPrecio->fetch() ?: ['precio' => 0, 'precio_minimo' => 0];
                $precio       = (float) $prev['precio'];
                $precioMinimo = (float) $prev['precio_minimo'];
            } else {
                $precio = 0;
                $precioMinimo = 0;
            }

            // Etiquetas de búsqueda: llegan como JSON (array de strings) desde el input tipo chips.
            // Nunca se confía en lo que mande el navegador: se limpia, se recorta longitud y se
            // deduplica sin distinguir mayúsculas/minúsculas antes de guardar.
            $etiquetasRaw = json_decode($_POST['etiquetas'] ?? '[]', true);
            $etiquetas    = [];
            if (is_array($etiquetasRaw)) {
                $vistas = [];
                foreach ($etiquetasRaw as $t) {
                    $t = trim(mb_substr((string)$t, 0, 40));
                    if ($t === '' || isset($vistas[mb_strtolower($t)])) continue;
                    $vistas[mb_strtolower($t)] = true;
                    $etiquetas[] = $t;
                }
            }
            $etiquetasJson = json_encode($etiquetas, JSON_UNESCAPED_UNICODE);

            if (!$nombre) { echo json_encode(['success' => false, 'error' => 'El nombre es requerido']); break; }
            if ($precio < 0 || $stock < 0) { echo json_encode(['success' => false, 'error' => 'Precio y stock no pueden ser negativos']); break; }

            // Imagen (opcional)
            // $imagenPath === null  → no tocar la imagen actual
            // $imagenPath === ''    → blanquearla y borrar el archivo viejo
            // $imagenPath === 'xx'  → reemplazar por este nuevo archivo
            $imagenPath = null;
            if (!empty($_FILES['imagen']['tmp_name'])) {
                $ext = strtolower(pathinfo($_FILES['imagen']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg','jpeg','png','gif','webp'])) {
                    echo json_encode(['success' => false, 'error' => 'Formato de imagen no permitido']); break;
                }
                $dir = UPLOADS_PATH . '/productos';
                if (!is_dir($dir)) mkdir($dir, 0775, true);
                $fname = 'prod_' . time() . '_' . rand(100, 999) . '.' . $ext;
                if (!move_uploaded_file($_FILES['imagen']['tmp_name'], $dir . '/' . $fname)) {
                    echo json_encode(['success' => false, 'error' => 'Error al guardar la imagen']); break;
                }
                $imagenPath = $fname;
            } elseif (!empty($_POST['eliminar_imagen_principal'])) {
                // La rama de UPDATE que sigue ya borra el archivo viejo del disco
                // cuando $imagenPath !== null, asi que solo hace falta setearlo a ''.
                $imagenPath = '';
            }

            if ($productoId) {
                if ($imagenPath !== null) {
                    $prev = $pdo->prepare('SELECT imagen_path FROM productos WHERE id = ? AND tienda_id = ?');
                    $prev->execute([$productoId, TIENDA_ID]);
                    $prevPath = $prev->fetchColumn();
                    if ($prevPath && file_exists(UPLOADS_PATH . '/productos/' . $prevPath)) {
                        @unlink(UPLOADS_PATH . '/productos/' . $prevPath);
                    }
                    $pdo->prepare('
                        UPDATE productos SET nombre=?, codigo=?, descripcion=?, precio=?, stock=?, categoria_id=?, activo=?, imagen_path=?, etiquetas=?,
                               marca=?, um=?, costo_anterior=?, costo_actual=?, minimo_porcentaje=?, lista_porcentaje=?, precio_minimo=?, codigo_barras=?, updated_at=NOW()
                        WHERE id=? AND tienda_id=?
                    ')->execute([$nombre, $codigo, $descripcion, $precio, $stock, $categoriaId, $activo, $imagenPath, $etiquetasJson,
                                  $marca, $um, $costoAnterior, $costoActual, $minimoPorcentaje, $listaPorcentaje, $precioMinimo, $codigoBarras, $productoId, TIENDA_ID]);
                } else {
                    $pdo->prepare('
                        UPDATE productos SET nombre=?, codigo=?, descripcion=?, precio=?, stock=?, categoria_id=?, activo=?, etiquetas=?,
                               marca=?, um=?, costo_anterior=?, costo_actual=?, minimo_porcentaje=?, lista_porcentaje=?, precio_minimo=?, codigo_barras=?, updated_at=NOW()
                        WHERE id=? AND tienda_id=?
                    ')->execute([$nombre, $codigo, $descripcion, $precio, $stock, $categoriaId, $activo, $etiquetasJson,
                                  $marca, $um, $costoAnterior, $costoActual, $minimoPorcentaje, $listaPorcentaje, $precioMinimo, $codigoBarras, $productoId, TIENDA_ID]);
                }
            } else {
                $ins = $pdo->prepare('
                    INSERT INTO productos (tienda_id, nombre, codigo, descripcion, precio, stock, categoria_id, activo, imagen_path, etiquetas,
                                            marca, um, costo_anterior, costo_actual, minimo_porcentaje, lista_porcentaje, precio_minimo, codigo_barras)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    RETURNING id
                ');
                $ins->execute([TIENDA_ID, $nombre, $codigo, $descripcion, $precio, $stock, $categoriaId, $activo, $imagenPath ?? '', $etiquetasJson,
                               $marca, $um, $costoAnterior, $costoActual, $minimoPorcentaje, $listaPorcentaje, $precioMinimo, $codigoBarras]);
                $productoId = $ins->fetchColumn();
            }

            // Imágenes adicionales (hasta 4, más la principal = 5 en total).
            // Eliminar las marcadas por el usuario (llegan como JSON de ids).
            $eliminarImgs = json_decode($_POST['eliminar_imagenes'] ?? '[]', true);
            if (is_array($eliminarImgs) && $eliminarImgs) {
                $ph = implode(',', array_fill(0, count($eliminarImgs), '?'));
                $sel = $pdo->prepare("SELECT id, imagen_path FROM producto_imagenes WHERE producto_id = ? AND id IN ($ph)");
                $sel->execute(array_merge([$productoId], array_map('intval', $eliminarImgs)));
                foreach ($sel->fetchAll() as $img) {
                    if (file_exists(UPLOADS_PATH . '/productos/' . $img['imagen_path'])) {
                        @unlink(UPLOADS_PATH . '/productos/' . $img['imagen_path']);
                    }
                }
                $pdo->prepare("DELETE FROM producto_imagenes WHERE producto_id = ? AND id IN ($ph)")
                    ->execute(array_merge([$productoId], array_map('intval', $eliminarImgs)));
            }

            // Subir las nuevas (slots imagen_extra_1..4)
            $insExtra = $pdo->prepare('INSERT INTO producto_imagenes (producto_id, imagen_path, orden) VALUES (?, ?, ?)');
            $primeraExtraSubida = null;
            for ($i = 1; $i <= 4; $i++) {
                $campo = "imagen_extra_$i";
                if (empty($_FILES[$campo]['tmp_name'])) continue;
                $ext = strtolower(pathinfo($_FILES[$campo]['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg','jpeg','png','gif','webp'])) continue;
                $dir = UPLOADS_PATH . '/productos';
                if (!is_dir($dir)) mkdir($dir, 0775, true);
                $fname = 'prod_' . time() . '_' . rand(100, 999) . '_' . $i . '.' . $ext;
                if (move_uploaded_file($_FILES[$campo]['tmp_name'], $dir . '/' . $fname)) {
                    $insExtra->execute([$productoId, $fname, $i]);
                    if ($primeraExtraSubida === null) $primeraExtraSubida = $fname;
                }
            }

            // Si el producto todavía no tiene imagen principal, la primera imagen
            // adicional recién subida se MUEVE a principal (no se copia) para que
            // aparezca en los listados sin quedar duplicada también como adicional.
            if ($primeraExtraSubida !== null) {
                $tieneImagen = $pdo->prepare('SELECT imagen_path FROM productos WHERE id = ? AND tienda_id = ?');
                $tieneImagen->execute([$productoId, TIENDA_ID]);
                if (empty($tieneImagen->fetchColumn())) {
                    $pdo->prepare('UPDATE productos SET imagen_path = ? WHERE id = ? AND tienda_id = ?')
                        ->execute([$primeraExtraSubida, $productoId, TIENDA_ID]);
                    $pdo->prepare('DELETE FROM producto_imagenes WHERE producto_id = ? AND imagen_path = ?')
                        ->execute([$productoId, $primeraExtraSubida]);
                }
            }

            echo json_encode(['success' => true, 'id' => $productoId]);
            break;

        // Imágenes adicionales de un producto (para precargar el modal de edición)
        case 'imagenes_producto':
            $productoId = intval($_GET['producto_id'] ?? 0);
            $img = $pdo->prepare('
                SELECT pi.id, pi.imagen_path FROM producto_imagenes pi
                JOIN productos p ON p.id = pi.producto_id
                WHERE pi.producto_id = ? AND p.tienda_id = ?
                ORDER BY pi.orden ASC, pi.id ASC
            ');
            $img->execute([$productoId, TIENDA_ID]);
            echo json_encode(['success' => true, 'data' => $img->fetchAll()]);
            break;

        case 'eliminar_producto':
            $body       = json_decode(file_get_contents('php://input'), true);
            $productoId = intval($body['id'] ?? 0);
            $row = $pdo->prepare('SELECT imagen_path FROM productos WHERE id = ? AND tienda_id = ?');
            $row->execute([$productoId, TIENDA_ID]);
            $imgPath = $row->fetchColumn();
            $extraImgs = $pdo->prepare('SELECT imagen_path FROM producto_imagenes WHERE producto_id = ?');
            $extraImgs->execute([$productoId]);
            $extraPaths = $extraImgs->fetchAll(PDO::FETCH_COLUMN);
            // producto_imagenes se borra sola por ON DELETE CASCADE
            $pdo->prepare('DELETE FROM productos WHERE id = ? AND tienda_id = ?')->execute([$productoId, TIENDA_ID]);
            if ($imgPath && file_exists(UPLOADS_PATH . '/productos/' . $imgPath)) {
                @unlink(UPLOADS_PATH . '/productos/' . $imgPath);
            }
            foreach ($extraPaths as $p) {
                if ($p && file_exists(UPLOADS_PATH . '/productos/' . $p)) @unlink(UPLOADS_PATH . '/productos/' . $p);
            }
            echo json_encode(['success' => true]);
            break;

        // Lista de etiquetas ya usadas en cualquier producto, para autocompletado
        // en el input de etiquetas (estilo sugerencias de hashtags).
        case 'etiquetas_sugeridas':
            $etStmt = $pdo->prepare("SELECT etiquetas FROM productos WHERE etiquetas IS NOT NULL AND etiquetas != '[]' AND tienda_id = ?");
            $etStmt->execute([TIENDA_ID]);
            $rows = $etStmt->fetchAll(PDO::FETCH_COLUMN);
            $vistas = [];
            foreach ($rows as $json) {
                $arr = json_decode($json, true);
                if (!is_array($arr)) continue;
                foreach ($arr as $t) {
                    $t = trim((string)$t);
                    if ($t === '' || isset($vistas[mb_strtolower($t)])) continue;
                    $vistas[mb_strtolower($t)] = $t;
                }
            }
            $lista = array_values($vistas);
            sort($lista, SORT_FLAG_CASE | SORT_STRING);
            echo json_encode(['success' => true, 'data' => $lista]);
            break;

        // ── CATEGORÍAS ───────────────────────────────────────
        case 'crear_categoria':
            $body   = json_decode(file_get_contents('php://input'), true);
            $nombre = trim($body['nombre'] ?? '');
            if (!$nombre) { echo json_encode(['success' => false, 'error' => 'El nombre es requerido']); break; }

            $dup = $pdo->prepare('SELECT id FROM categorias WHERE LOWER(nombre) = LOWER(?) AND tienda_id = ?');
            $dup->execute([$nombre, TIENDA_ID]);
            if ($dup->fetch()) {
                echo json_encode(['success' => false, 'error' => 'Ya existe una categoría con ese nombre']); break;
            }

            $ins = $pdo->prepare('INSERT INTO categorias (tienda_id, nombre, activo) VALUES (?, ?, TRUE) RETURNING id');
            $ins->execute([TIENDA_ID, $nombre]);
            echo json_encode(['success' => true, 'id' => $ins->fetchColumn(), 'nombre' => $nombre]);
            break;

        // ── CLIENTES ─────────────────────────────────────────
        case 'toggle_cliente':
            $body   = json_decode(file_get_contents('php://input'), true);
            require_once __DIR__ . '/../includes/identidad.php';
            $id     = intval($body['id'] ?? 0);
            // Una cuenta anonimizada no se reactiva (clienteCambiarActivo lo rechaza)
            $r = clienteCambiarActivo($pdo, $id, (bool) ($body['activo'] ?? true));
            echo json_encode($r['ok'] ? ['success' => true] : ['success' => false, 'error' => $r['error']]);
            break;

        // Eliminar cliente: SOLO cuentas que no están en el ERP (sin codigo_erp) y solo de la tienda.
        // Si la cuenta tiene pedidos, puntos u otro historial, la base lo impide y no se borra.
        case 'eliminar_cliente':
            $body = json_decode(file_get_contents('php://input'), true);
            $id   = intval($body['id'] ?? 0);
            $st = $pdo->prepare('SELECT codigo_erp FROM clientes WHERE id = ?');
            $st->execute([$id]);
            $fila = $st->fetch();
            if (!$fila) { echo json_encode(['success' => false, 'error' => 'Cliente no encontrado.']); break; }
            if (trim((string) ($fila['codigo_erp'] ?? '')) !== '') {
                echo json_encode(['success' => false, 'error' => 'Este cliente está registrado en el ERP: no se puede eliminar desde la tienda.']);
                break;
            }
            try {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM clientes WHERE id = ? AND codigo_erp IS NULL')->execute([$id]);
                require_once __DIR__ . '/../includes/identidad.php';
                registrarEvento($pdo, (int) ($_SESSION['admin_id'] ?? 0) ?: null, 'eliminar_cliente', 'cliente', $id);
                $pdo->commit();
                echo json_encode(['success' => true]);
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($e->getCode() === '23503') {
                    echo json_encode(['success' => false, 'error' => 'Este cliente tiene pedidos, puntos u otro historial: no se puede eliminar. Usa Anonimizar o Desactivar.']);
                } else {
                    error_log('[admin] eliminar_cliente: ' . $e->getMessage());
                    echo json_encode(['success' => false, 'error' => 'No se pudo eliminar el cliente.']);
                }
            }
            break;

        // Cambio de contraseña de la TIENDA por el admin (cuando el cliente no puede recuperarla).
        // Nunca toca el ERP. Queda registrado en la auditoría.
        case 'cambiar_clave_cliente':
            $body  = json_decode(file_get_contents('php://input'), true);
            $id    = intval($body['id'] ?? 0);
            $nueva = (string) ($body['password'] ?? '');
            if (!preg_match('/^(?=.*[A-Za-z])(?=.*\d)\S{8,12}$/', $nueva)) {
                echo json_encode(['success' => false, 'error' => 'La contraseña debe tener entre 8 y 12 caracteres, con al menos una letra y un número, y sin espacios.']);
                break;
            }
            $st = $pdo->prepare('SELECT email FROM clientes WHERE id = ?');
            $st->execute([$id]);
            $emailCli = $st->fetchColumn();
            if ($emailCli === false) { echo json_encode(['success' => false, 'error' => 'Cliente no encontrado.']); break; }
            if (preg_match('/^anonimizado-\d+@invalid\.local$/i', (string) $emailCli)) {
                echo json_encode(['success' => false, 'error' => 'Esta cuenta fue anonimizada: no se puede cambiar su contraseña.']);
                break;
            }
            $pdo->prepare('UPDATE clientes SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($nueva, PASSWORD_DEFAULT), $id]);
            require_once __DIR__ . '/../includes/identidad.php';
            registrarEvento($pdo, (int) ($_SESSION['admin_id'] ?? 0) ?: null, 'cambiar_clave_cliente', 'cliente', $id);
            echo json_encode(['success' => true]);
            break;

        // Pedido de eliminación del titular (spec §8). El admin confirma
        // escribiendo el DNI de la cuenta (o su correo, si no tiene DNI).
        case 'anonimizar_cliente':
            require_once __DIR__ . '/../includes/identidad.php';
            $body = json_decode(file_get_contents('php://input'), true);
            $id   = intval($body['id'] ?? 0);
            $conf = trim((string) ($body['confirmacion'] ?? ''));
            $c = $pdo->prepare('SELECT dni, email FROM clientes WHERE id = ?');
            $c->execute([$id]);
            $cli = $c->fetch();
            if (!$cli) { echo json_encode(['success' => false, 'error' => 'Cliente no encontrado.']); break; }
            $coincide = trim((string) $cli['dni']) !== ''
                ? normalizarDocumento($conf) === normalizarDocumento((string) $cli['dni'])
                : strcasecmp($conf, (string) $cli['email']) === 0;
            if (!$coincide) {
                echo json_encode(['success' => false, 'error' => trim((string) $cli['dni']) !== ''
                    ? 'El DNI escrito no coincide con el de la cuenta.' : 'El correo escrito no coincide con el de la cuenta.']);
                break;
            }
            anonimizarCliente($pdo, $id, (int) $_SESSION['admin_id']);
            echo json_encode(['success' => true]);
            break;

        case 'detalle_cliente':
            $id = intval($_GET['id'] ?? 0);
            // Columnas explícitas: nunca password_hash
            $c  = $pdo->prepare('SELECT id, nombre, apellido_paterno, apellido_materno, apellidos, dni, email, celular, direccion, distrito, ciudad,
                    fecha_nacimiento, activo, codigo_erp, ingresos, ultimo_ingreso, created_at,
                    (ultimo_actividad >= NOW() - make_interval(mins => 5)) AS en_linea
                FROM clientes WHERE id = ?');
            $c->execute([$id]);
            $cliente = $c->fetch();
            if (!$cliente) { echo json_encode(['success' => false, 'error' => 'Cliente no encontrado.']); break; }
            $p = $pdo->prepare('SELECT codigo, total, estado, created_at FROM pedidos WHERE cliente_id = ? ORDER BY created_at DESC LIMIT 20');
            $p->execute([$id]);
            // Puntos: movimientos y saldo del ERP (solo si el cliente está vinculado)
            $puntos = ['vinculado' => trim((string) ($cliente['codigo_erp'] ?? '')) !== '', 'ok' => true, 'movimientos' => [], 'saldo' => 0];
            if ($puntos['vinculado']) {
                require_once __DIR__ . '/../includes/fidelizacion_api.php';
                $k = fidKardex($pdo, (string) $cliente['codigo_erp']);
                $puntos['ok'] = (bool) $k['ok'];
                if ($k['ok']) {
                    $puntos['movimientos'] = $k['data'];
                    foreach ($k['data'] as $mv) { $puntos['saldo'] += (int) (kardexCampo($mv, 'Saldo', 'saldo') ?? 0); }
                }
            }
            // Auditoría: acciones del administrador sobre esta cuenta
            $au = $pdo->prepare("SELECT accion, detalle, created_at FROM auditoria_eventos WHERE entidad = 'cliente' AND entidad_id = ? ORDER BY created_at DESC LIMIT 30");
            $au->execute([$id]);
            echo json_encode(['success' => true, 'cliente' => $cliente, 'pedidos' => $p->fetchAll(), 'puntos' => $puntos, 'auditoria' => $au->fetchAll()]);
            break;

        // Editar datos del cliente. No se cambian DNI ni código del ERP.
        case 'editar_cliente': {
            $body = json_decode(file_get_contents('php://input'), true);
            $id   = intval($body['id'] ?? 0);
            $st = $pdo->prepare('SELECT nombre, apellido_paterno, apellido_materno, email, celular, direccion, distrito, ciudad, fecha_nacimiento FROM clientes WHERE id = ?');
            $st->execute([$id]);
            $antes = $st->fetch();
            if (!$antes) { echo json_encode(['success' => false, 'error' => 'Cliente no encontrado.']); break; }
            $nuevo = [
                'nombre'           => trim((string) ($body['nombre'] ?? '')),
                'apellido_paterno' => trim((string) ($body['apellido_paterno'] ?? '')),
                'apellido_materno' => trim((string) ($body['apellido_materno'] ?? '')),
                'email'            => strtolower(trim((string) ($body['email'] ?? ''))),
                'celular'          => preg_replace('/[\s.\-()]+/', '', (string) ($body['celular'] ?? '')),
                'direccion'        => trim((string) ($body['direccion'] ?? '')),
                'distrito'         => trim((string) ($body['distrito'] ?? '')),
                'ciudad'           => trim((string) ($body['ciudad'] ?? '')),
                'fecha_nacimiento' => trim((string) ($body['fecha_nacimiento'] ?? '')),
            ];
            $error = null;
            if ($nuevo['nombre'] === '' || $nuevo['apellido_paterno'] === '') $error = 'Nombre y apellido paterno son obligatorios.';
            elseif (!filter_var($nuevo['email'], FILTER_VALIDATE_EMAIL)) $error = 'El correo electrónico no es válido.';
            elseif (!preg_match('/^9\d{8}$/', $nuevo['celular'])) $error = 'El celular debe tener 9 dígitos y empezar con 9.';
            elseif ($nuevo['fecha_nacimiento'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $nuevo['fecha_nacimiento'])) $error = 'La fecha de nacimiento no es válida.';
            if ($error === null) {
                $dup = $pdo->prepare('SELECT 1 FROM clientes WHERE LOWER(email) = ? AND id <> ?');
                $dup->execute([$nuevo['email'], $id]);
                if ($dup->fetchColumn()) $error = 'Ese correo ya está registrado en otra cuenta.';
            }
            if ($error !== null) { echo json_encode(['success' => false, 'error' => $error]); break; }
            $cambiados = [];
            foreach ($nuevo as $campo => $valor) {
                if ((string) ($antes[$campo] ?? '') !== (string) $valor) $cambiados[] = $campo;
            }
            $sets = implode(', ', array_map(fn($c) => "$c = :$c", array_keys($nuevo)));
            $pdo->prepare("UPDATE clientes SET $sets, apellidos = :apellidos WHERE id = :id")
                ->execute(array_merge($nuevo, ['apellidos' => trim($nuevo['apellido_paterno'] . ' ' . $nuevo['apellido_materno']), 'id' => $id]));
            require_once __DIR__ . '/../includes/identidad.php';
            registrarEvento($pdo, (int) ($_SESSION['admin_id'] ?? 0) ?: null, 'editar_cliente', 'cliente', $id, ['campos' => $cambiados]);
            echo json_encode(['success' => true]);
            break;
        }

        // ── INTEGRACIÓN ERP (pestaña Configurar Api) ─────────
        case 'erp_consultar': {
            // Prueba manual: usa los valores del formulario (aún sin guardar).
            require_once __DIR__ . '/../includes/erp_stock.php';
            $body   = json_decode(file_get_contents('php://input'), true) ?: [];
            $desc   = trim((string) ($body['descripcion'] ?? ''));
            $url    = trim((string) ($body['url'] ?? ''));
            $token  = trim((string) ($body['token'] ?? ''));
            $almac  = trim((string) ($body['almacen'] ?? ''));
            if ($desc === '' || mb_strlen($desc) > 200) { echo json_encode(['success' => false, 'error' => 'La descripción debe tener entre 1 y 200 caracteres.']); break; }
            if (!filter_var($url, FILTER_VALIDATE_URL)) { echo json_encode(['success' => false, 'error' => 'La URL del ERP no es válida.']); break; }
            if ($token === '')                         { echo json_encode(['success' => false, 'error' => 'Falta el token del ERP.']); break; }
            $por = ($body['por'] ?? 'descripcion') === 'codigo' ? 'codigo' : 'descripcion';
            $r = erpConsultarERP($url, $token, $almac, $desc, $por);
            echo json_encode([
                'success'  => $r['ok'],
                'http'     => $r['http'],
                'segundos' => $r['segundos'],
                'error'    => $r['error'],
                'data'     => $r['data'],
            ]);
            break;
        }

        case 'erp_sincronizar_lote': {
            // Un lote manual de productos (usa la config guardada). El JS repite hasta terminado.
            require_once __DIR__ . '/../includes/erp_stock.php';
            set_time_limit(0);
            $cfg = $pdo->prepare('SELECT erp_sync_url, erp_sync_token, erp_sync_almacen FROM config WHERE id = ?');
            $cfg->execute([TIENDA_ID]);
            $cfg = $cfg->fetch() ?: [];
            if (empty($cfg['erp_sync_url']) || empty($cfg['erp_sync_token'])) {
                echo json_encode(['success' => false, 'error' => 'Guarda primero la URL y el token del ERP.']); break;
            }
            $body   = json_decode(file_get_contents('php://input'), true) ?: [];
            $limite = max(1, min(50, (int) ($body['limite'] ?? 20)));
            try {
                $r = erpSincronizarStockLote($pdo, TIENDA_ID, $cfg['erp_sync_url'], $cfg['erp_sync_token'], (string) $cfg['erp_sync_almacen'], $limite);
                $resumen = erpResumenLote($r);
                if ($r['inicio']) {
                    $pdo->prepare('UPDATE config SET erp_sync_ultimo_at = NOW() WHERE id = ?')->execute([TIENDA_ID]);
                }
                $pdo->prepare('UPDATE config SET erp_sync_ultimo_resultado = ? WHERE id = ?')
                    ->execute([mb_substr('manual · ' . $resumen, 0, 500), TIENDA_ID]);
                echo json_encode(['success' => true] + $r + ['resumen' => $resumen]);
            } catch (RuntimeException $e) {
                echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            }
            break;
        }

        // ── API DE FIDELIZACIÓN (pestaña Configurar Api, solo lectura) ──
        case 'fid_validar': {
            require_once __DIR__ . '/../includes/fidelizacion_api.php';
            $body  = json_decode(file_get_contents('php://input'), true) ?: [];
            $dni   = trim((string) ($body['dni'] ?? ''));
            $url   = trim((string) ($body['url'] ?? ''));
            $token = trim((string) ($body['token'] ?? ''));
            if (!preg_match('/^\d{8}$/', $dni))            { echo json_encode(['success' => false, 'error' => 'El DNI debe tener 8 dígitos.']); break; }
            if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) { echo json_encode(['success' => false, 'error' => 'La URL base no es válida.']); break; }
            if ($token === '')                             { echo json_encode(['success' => false, 'error' => 'Falta el token de la API.']); break; }
            $r = fidApiLlamar($url, $token, '/api/prueba/puntos/usuarios/validar', ['DNI' => $dni]);
            echo json_encode(['success' => $r['ok'], 'http' => $r['http'], 'segundos' => $r['segundos'], 'error' => $r['error'], 'data' => $r['data']]);
            break;
        }

        case 'fid_kardex': {
            require_once __DIR__ . '/../includes/fidelizacion_api.php';
            $body   = json_decode(file_get_contents('php://input'), true) ?: [];
            $codigo = trim((string) ($body['codigoCliente'] ?? ''));
            $url    = trim((string) ($body['url'] ?? ''));
            $token  = trim((string) ($body['token'] ?? ''));
            if ($codigo === '' || mb_strlen($codigo) > 10) { echo json_encode(['success' => false, 'error' => 'El código de cliente debe tener hasta 10 caracteres.']); break; }
            if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) { echo json_encode(['success' => false, 'error' => 'La URL base no es válida.']); break; }
            if ($token === '')                             { echo json_encode(['success' => false, 'error' => 'Falta el token de la API.']); break; }
            $r = fidApiLlamar($url, $token, '/api/prueba/puntos/kardex', ['CodigoCliente' => $codigo]);
            // El kardex es una lista; si llega otra forma de JSON, no la mostramos como movimientos.
            if ($r['ok'] && !(empty($r['data']) || isset($r['data'][0]))) {
                $r['ok'] = false;
                $r['error'] = 'La API no devolvió una lista de movimientos.';
            }
            echo json_encode(['success' => $r['ok'], 'http' => $r['http'], 'segundos' => $r['segundos'], 'error' => $r['error'], 'data' => $r['data']]);
            break;
        }

        default:
            echo json_encode(['success' => false, 'error' => 'Acción no válida']);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
