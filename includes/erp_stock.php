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
function erpConsultarERP(string $url, string $token, string $almacen, string $descripcion): array {
    $q = http_build_query([
        'descripcion'   => mb_substr($descripcion, 0, 200),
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
function erpBuscarArticulo(string $url, string $token, string $almacen, string $descripcion): array {
    $r = erpConsultarERP($url, $token, $almacen, $descripcion);
    if (!$r['ok']) throw new RuntimeException($r['error']);
    return $r['data'];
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
            'sin_match' => 0, 'errores' => 0, 'pendientes' => 0, 'terminado' => false];

    if (!$filas) {
        $pdo->prepare('UPDATE config SET erp_sync_cursor = 0 WHERE id = ?')->execute([$tiendaId]);
        $res['terminado'] = true;
        return $res;
    }

    $upd = $pdo->prepare('UPDATE productos SET stock = ?, updated_at = NOW()
        WHERE id = ? AND tienda_id = ? AND stock IS DISTINCT FROM ?');
    $consecutivos = 0;
    $ultimoId = $cursor;

    foreach ($filas as $p) {
        $ultimoId = (int) $p['id'];
        $res['procesados']++;
        try {
            $items = erpBuscarArticulo($url, $token, $almacen, (string) $p['nombre']);
        } catch (Throwable $e) {
            $res['errores']++;
            if (++$consecutivos >= 20) throw new RuntimeException('20 errores seguidos del ERP; lote cancelado (' . $e->getMessage() . ')');
            continue;
        }
        $consecutivos = 0;

        $stock = null;
        $buscado = strtoupper(trim((string) $p['codigo']));
        foreach ($items as $it) {
            if (strtoupper(trim((string) ($it['CodigoArticulo'] ?? ''))) === $buscado) {
                $stock = max(0, (int) floor((float) ($it['Stock'] ?? 0)));
                break;
            }
        }
        if ($stock === null) { $res['sin_match']++; continue; }

        $upd->execute([$stock, (int) $p['id'], $tiendaId, $stock]);
        if ($upd->rowCount() > 0) $res['actualizados']++;
        else                      $res['sin_cambio']++;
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
