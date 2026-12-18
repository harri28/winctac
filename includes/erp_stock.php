<?php
// ============================================================
// Sincronización de STOCK desde el ERP (lógica compartida).
//
// Usada por:
//   - admin/api.php   → botones de "Configurar Api" (consulta de prueba y lotes manuales)
//   - scripts/erp_sync_poll.php → cron automático (repite lotes hasta terminar)
//
// El ERP no permite buscar por código ni listar el catálogo: se consulta
// cada producto por su descripción exacta y se toma el artículo cuyo
// CodigoArticulo coincide con productos.codigo. Solo se actualiza stock.
//
// El avance se guarda en config.erp_sync_cursor (id del último producto
// procesado). Cuando un lote no encuentra más productos, el cursor vuelve
// a 0 y la corrida se da por terminada.
// ============================================================

// Consulta un artículo en el ERP y devuelve el resultado completo:
// código HTTP, tiempo, mensaje de error (si lo hubo) y los artículos.
// $por = 'codigo' busca por CodigoArticulo (exacto); 'descripcion' busca por texto.
function erpConsultarERP(string $url, string $token, string $almacen, string $valor, string $por = 'descripcion'): array {
    $filtro = $por === 'codigo'
        ? ['CodigoArticulo' => mb_substr($valor, 0, 50)]
        : ['descripcion' => mb_substr($valor, 0, 200)];
    $q = http_build_query($filtro + [
        'codigoAlmacen' => $almacen,
        'limite'        => 100,
    ]);
    $sep = strpos($url, '?') === false ? '?' : '&';

    $inicio = microtime(true);
    $ch = curl_init($url . $sep . $q);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    $seg = round(microtime(true) - $inicio, 2);

    $fallo = fn (int $http, string $msg) => ['ok' => false, 'http' => $http, 'segundos' => $seg, 'error' => $msg, 'data' => []];

    if ($body === false) return $fallo(0, 'No se pudo conectar con el ERP: ' . $err);

    $json = json_decode($body, true);
    if ($code < 200 || $code >= 300) {
        // Intentamos extraer el mensaje que da el ERP (ej. "descripcion debe tener...").
        $detalle = is_array($json) ? (string) ($json['mensaje'] ?? $json['error'] ?? $json['message'] ?? '') : '';
        if ($detalle === '') $detalle = mb_substr(trim(strip_tags($body)), 0, 200);
        return $fallo($code, 'El ERP respondió HTTP ' . $code . ($detalle !== '' ? ': ' . $detalle : ''));
    }
    if (!is_array($json)) return $fallo($code, 'El ERP respondió HTTP ' . $code . ' pero no devolvió JSON válido');

    return ['ok' => true, 'http' => $code, 'segundos' => $seg, 'error' => '', 'data' => $json];
}

// Consulta un artículo en el ERP por descripción. Devuelve la lista tal cual la entrega.
function erpBuscarArticulo(string $url, string $token, string $almacen, string $valor, string $por = 'codigo'): array {
    $r = erpConsultarERP($url, $token, $almacen, $valor, $por);
    if (!$r['ok']) throw new RuntimeException($r['error']);
    return $r['data'];
}

// Devuelve el id de la categoría del ERP, creándola o actualizándola si hace falta.
// Se busca primero por código del ERP; si no existe, por nombre (y se adopta);
// si tampoco, se crea. Siempre manda el ERP: si cambia el nombre, se actualiza.
function erpCategoriaId(PDO $pdo, int $tiendaId, string $codigo, string $nombre, array &$cache): int {
    $clave = 'c:' . $codigo;
    if (isset($cache[$clave])) return $cache[$clave];

    $porCodigo = $pdo->prepare('SELECT id, nombre FROM categorias WHERE tienda_id = ? AND codigo_erp = ?');
    $porCodigo->execute([$tiendaId, $codigo]);
    if ($fila = $porCodigo->fetch()) {
        if ($fila['nombre'] !== $nombre) {
            // Solo renombramos si el nombre nuevo no choca con otra categoría de la tienda.
            $pdo->prepare('UPDATE categorias SET nombre = ? WHERE id = ? AND tienda_id = ?
                AND NOT EXISTS (SELECT 1 FROM categorias o WHERE o.tienda_id = ? AND LOWER(o.nombre) = LOWER(?) AND o.id <> ?)')
                ->execute([$nombre, $fila['id'], $tiendaId, $tiendaId, $nombre, $fila['id']]);
        }
        return $cache[$clave] = (int) $fila['id'];
    }

    $porNombre = $pdo->prepare('SELECT id FROM categorias WHERE tienda_id = ? AND LOWER(nombre) = LOWER(?) ORDER BY id LIMIT 1');
    $porNombre->execute([$tiendaId, $nombre]);
    if ($id = $porNombre->fetchColumn()) {
        // Categoría existente con el mismo nombre: la adoptamos con el código del ERP.
        $pdo->prepare('UPDATE categorias SET codigo_erp = ? WHERE id = ? AND codigo_erp IS NULL')->execute([$codigo, $id]);
        return $cache[$clave] = (int) $id;
    }

    $ins = $pdo->prepare('INSERT INTO categorias (tienda_id, nombre, codigo_erp, activo) VALUES (?, ?, ?, TRUE) RETURNING id');
    $ins->execute([$tiendaId, $nombre, $codigo]);
    return $cache[$clave] = (int) $ins->fetchColumn();
}

// Igual que erpCategoriaId, pero las subcategorías cuelgan de una categoría.
function erpSubcategoriaId(PDO $pdo, int $tiendaId, int $categoriaId, string $codigo, string $nombre, array &$cache): int {
    $clave = 's:' . $codigo;
    if (isset($cache[$clave])) return $cache[$clave];

    $porCodigo = $pdo->prepare('SELECT id FROM subcategorias WHERE tienda_id = ? AND codigo_erp = ?');
    $porCodigo->execute([$tiendaId, $codigo]);
    if ($id = $porCodigo->fetchColumn()) {
        $pdo->prepare('UPDATE subcategorias SET categoria_id = ?, nombre = ? WHERE id = ?')->execute([$categoriaId, $nombre, $id]);
        return $cache[$clave] = (int) $id;
    }

    $porNombre = $pdo->prepare('SELECT id FROM subcategorias WHERE tienda_id = ? AND categoria_id = ? AND LOWER(nombre) = LOWER(?) AND codigo_erp IS NULL ORDER BY id LIMIT 1');
    $porNombre->execute([$tiendaId, $categoriaId, $nombre]);
    if ($id = $porNombre->fetchColumn()) {
        $pdo->prepare('UPDATE subcategorias SET codigo_erp = ? WHERE id = ?')->execute([$codigo, $id]);
        return $cache[$clave] = (int) $id;
    }

    $ins = $pdo->prepare('INSERT INTO subcategorias (tienda_id, categoria_id, nombre, codigo_erp, activo) VALUES (?, ?, ?, ?, TRUE) RETURNING id');
    $ins->execute([$tiendaId, $categoriaId, $nombre, $codigo]);
    return $cache[$clave] = (int) $ins->fetchColumn();
}

// Clasificación (categoría y subcategoría) de un artículo del ERP.
// Devuelve [categoria_id, subcategoria_id] o [null, null] si el ERP no la trae.
function erpClasificar(PDO $pdo, int $tiendaId, array $it, array &$cache): array {
    $codCat = trim((string) ($it['CodigoCategoria'] ?? ''));
    $nomCat = trim((string) ($it['Categoria'] ?? ''));
    if ($codCat === '' || $nomCat === '') return [null, null];
    $catId = erpCategoriaId($pdo, $tiendaId, $codCat, $nomCat, $cache);

    $codSub = trim((string) ($it['CodigoSubCategoria'] ?? ''));
    $nomSub = trim((string) ($it['SubCategoria'] ?? ''));
    $subId  = ($codSub !== '' && $nomSub !== '') ? erpSubcategoriaId($pdo, $tiendaId, $catId, $codSub, $nomSub, $cache) : null;
    return [$catId, $subId];
}

// Procesa el siguiente lote de productos activos de la tienda (desde el cursor).
// Devuelve el resumen del lote y si la corrida terminó.
// Si el ERP falla 20 veces seguidas, lanza excepción y no avanza el cursor.
function erpSincronizarStockLote(PDO $pdo, int $tiendaId, string $url, string $token, string $almacen, int $limite = 20): array {
    $c = $pdo->prepare('SELECT erp_sync_cursor FROM config WHERE id = ?');
    $c->execute([$tiendaId]);
    $cursor = (int) $c->fetchColumn();

    $lista = $pdo->prepare("SELECT id, codigo, nombre FROM productos
        WHERE tienda_id = ? AND activo = TRUE AND codigo <> '' AND id > ? ORDER BY id LIMIT ?");
    $lista->bindValue(1, $tiendaId, PDO::PARAM_INT);
    $lista->bindValue(2, $cursor, PDO::PARAM_INT);
    $lista->bindValue(3, $limite, PDO::PARAM_INT);
    $lista->execute();
    $filas = $lista->fetchAll();

    $res = ['inicio' => $cursor === 0, 'procesados' => 0, 'actualizados' => 0, 'sin_cambio' => 0,
            'sin_match' => 0, 'errores' => 0, 'pendientes' => 0, 'terminado' => false, 'detalle' => []];

    if (!$filas) {
        $pdo->prepare('UPDATE config SET erp_sync_cursor = 0 WHERE id = ?')->execute([$tiendaId]);
        $res['terminado'] = true;
        return $res;
    }

    $upd = $pdo->prepare('UPDATE productos SET stock = ?, updated_at = NOW()
        WHERE id = ? AND tienda_id = ? AND stock IS DISTINCT FROM ?');
    $updClas = $pdo->prepare('UPDATE productos SET stock = ?, categoria_id = ?, subcategoria_id = ?, updated_at = NOW()
        WHERE id = ? AND tienda_id = ?
          AND (stock IS DISTINCT FROM ? OR categoria_id IS DISTINCT FROM ? OR subcategoria_id IS DISTINCT FROM ?)');
    $cacheClas = [];
    $consecutivos = 0;
    $ultimoId = $cursor;

    foreach ($filas as $p) {
        $ultimoId = (int) $p['id'];
        $res['procesados']++;
        try {
            $items = erpBuscarArticulo($url, $token, $almacen, (string) $p['codigo'], 'codigo');
        } catch (Throwable $e) {
            $res['errores']++;
            $res['detalle'][] = ['codigo' => $p['codigo'], 'nombre' => $p['nombre'], 'estado' => 'error', 'mensaje' => $e->getMessage()];
            if (++$consecutivos >= 20) throw new RuntimeException('20 errores seguidos del ERP; lote cancelado (' . $e->getMessage() . ')');
            continue;
        }
        $consecutivos = 0;

        $stock = null;
        $match = null;
        $buscado = strtoupper(trim((string) $p['codigo']));
        foreach ($items as $it) {
            if (strtoupper(trim((string) ($it['CodigoArticulo'] ?? ''))) === $buscado) {
                $stock = max(0, (int) floor((float) ($it['Stock'] ?? 0)));
                $match = $it;
                break;
            }
        }
        if ($stock === null) {
            $res['sin_match']++;
            $res['detalle'][] = ['codigo' => $p['codigo'], 'nombre' => $p['nombre'], 'estado' => 'sin_match'];
            continue;
        }

        [$catId, $subId] = erpClasificar($pdo, $tiendaId, $match, $cacheClas);
        if ($catId === null) {
            // El ERP no trajo categoría: solo se actualiza el stock.
            $upd->execute([$stock, (int) $p['id'], $tiendaId, $stock]);
            $cambio = $upd->rowCount();
        } else {
            $updClas->execute([$stock, $catId, $subId, (int) $p['id'], $tiendaId, $stock, $catId, $subId]);
            $cambio = $updClas->rowCount();
        }
        if ($cambio > 0) { $res['actualizados']++; $estado = 'actualizado'; }
        else             { $res['sin_cambio']++;   $estado = 'sin_cambio'; }
        $res['detalle'][] = ['codigo' => $p['codigo'], 'nombre' => $p['nombre'], 'estado' => $estado, 'stock' => $stock];
    }

    $pdo->prepare('UPDATE config SET erp_sync_cursor = ? WHERE id = ?')->execute([$ultimoId, $tiendaId]);

    $pen = $pdo->prepare("SELECT COUNT(*) FROM productos WHERE tienda_id = ? AND activo = TRUE AND codigo <> '' AND id > ?");
    $pen->execute([$tiendaId, $ultimoId]);
    $res['pendientes'] = (int) $pen->fetchColumn();
    if ($res['pendientes'] === 0) {
        $pdo->prepare('UPDATE config SET erp_sync_cursor = 0 WHERE id = ?')->execute([$tiendaId]);
        $res['terminado'] = true;
    }
    return $res;
}

// Texto corto para mostrar en "Último sync".
function erpResumenLote(array $r): string {
    return "{$r['procesados']} revisados · {$r['actualizados']} actualizados · {$r['sin_cambio']} sin cambio · "
         . "{$r['sin_match']} sin match · {$r['errores']} errores";
}
