<?php
// ============================================================
// Sincronización OUTBOUND desde la API del ERP (cron)
//
// Qué hace: por cada tienda con `config.erp_sync_activo = TRUE`,
// si pasó más tiempo que `config.erp_sync_intervalo_min` desde el
// último run, consulta la API externa y actualiza stock/precio de
// los productos locales cuyo `codigo` coincida con `CodigoArticulo`.
//
// Cron sugerido (correr cada 5 min; la ventana real la decide la BD):
//   */5 * * * * cd /var/www/ecomerce && /usr/bin/php scripts/erp_sync_poll.php >> /var/log/wintac-erp-sync.log 2>&1
//
// En el VPS necesita las mismas env vars de BD que el sitio web
// (DB_HOST/PORT/NAME/USER/PASS). Si no están disponibles al proceso cron
// (cron corre con env vacío por default), se puede:
//   a) Crear /var/www/ecomerce/config/env.local.php con putenv() de cada var
//      (gitignored, se carga automático desde config/database.php).
//   b) Exportarlas en el propio crontab: */5 * * * * DB_HOST=... DB_PASS=... php ...
//
// IMPORTANTE: el fetch del paso 3 (obtenerArticulosDelERP) es un STUB.
// Cambia según qué endpoint se confirme en la API del ERP (listar paginado,
// por código, etc.). Mientras tanto hace un ping y sale sin actualizar nada.
// ============================================================

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo CLI'); }

$raiz = dirname(__DIR__);
chdir($raiz);
require_once $raiz . '/config/database.php';

$pdo = getDB();
$tiendas = $pdo->query("SELECT id, slug FROM tiendas WHERE activo = TRUE")->fetchAll();
$log = fn (string $m) => fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $m . PHP_EOL);

foreach ($tiendas as $tienda) {
    $tiendaId = (int) $tienda['id'];

    // 1. Leer config de sync de esta tienda
    $stmt = $pdo->prepare('SELECT erp_sync_url, erp_sync_token, erp_sync_almacen, erp_sync_intervalo_min, erp_sync_activo, erp_sync_ultimo_at FROM config WHERE id = ?');
    $stmt->execute([$tiendaId]);
    $cfg = $stmt->fetch() ?: [];
    if (empty($cfg['erp_sync_activo']) || empty($cfg['erp_sync_url'])) continue;

    // 2. ¿Toca ya? (cron se dispara cada 5 min; el intervalo real lo decidimos acá)
    $sqlDue = 'SELECT CASE WHEN erp_sync_ultimo_at IS NULL THEN TRUE ELSE (NOW() - erp_sync_ultimo_at) >= (erp_sync_intervalo_min * interval \'1 minute\') END FROM config WHERE id = ?';
    $due = $pdo->prepare($sqlDue);
    $due->execute([$tiendaId]);
    if (!$due->fetchColumn()) {
        $log("tienda {$tienda['slug']}: aún no toca (intervalo {$cfg['erp_sync_intervalo_min']} min)");
        continue;
    }

    $log("tienda {$tienda['slug']}: iniciando sync…");

    try {
        // 3. Traer artículos del ERP. Esta función depende del endpoint real.
        $articulos = obtenerArticulosDelERP(
            $cfg['erp_sync_url'],
            (string) $cfg['erp_sync_token'],
            (string) $cfg['erp_sync_almacen']
        );
        if (!is_array($articulos)) throw new RuntimeException('Respuesta no reconocida del ERP');

        // 4. Aplicar los updates matcheando por codigo
        $r = aplicarArticulos($pdo, $tiendaId, $articulos);
        $resumen = "ok · {$r['actualizados']} actualizados · {$r['sin_cambio']} sin cambio · {$r['no_encontrados']} sin match";
        $log("tienda {$tienda['slug']}: $resumen");
    } catch (Throwable $e) {
        $resumen = 'error · ' . $e->getMessage();
        $log("tienda {$tienda['slug']}: $resumen");
    }

    // 5. Dejar la huella en config (siempre, haya salido bien o mal)
    $pdo->prepare('UPDATE config SET erp_sync_ultimo_at = NOW(), erp_sync_ultimo_resultado = ? WHERE id = ?')
        ->execute([mb_substr($resumen, 0, 500), $tiendaId]);
}

// ──────────────────────────────────────────────────────────────
// STUB: reemplazar por la implementación real según endpoint confirmado.
// Hoy solo verifica que la URL responda; no trae artículos.
//
// Cuando se confirme el endpoint, esta función debe devolver un array de
// items con, al menos, las claves que mapeen a:
//   CodigoArticulo (string)  → productos.codigo
//   Descripcion    (string)  → productos.nombre
//   Marca          (string)  → productos.marca
//   UM             (string)  → productos.um
//   PrecioLista    (number)  → productos.precio
//   Stock          (number)  → productos.stock (se trunca a int)
// Si la API devuelve paginado, iterar acá dentro y concatenar.
// ──────────────────────────────────────────────────────────────
function obtenerArticulosDelERP(string $url, string $token, string $almacen): array {
    $sep = str_contains($url, '?') ? '&' : '?';
    $url .= $sep . 'codigoAlmacen=' . rawurlencode($almacen);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ],
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($body === false)                throw new RuntimeException('curl: ' . $err);
    if ($code < 200 || $code >= 300)    throw new RuntimeException('HTTP ' . $code . ' del ERP');

    $json = json_decode($body, true);
    if (!is_array($json))               throw new RuntimeException('respuesta no es JSON válido');

    // Hoy la API es endpoint de búsqueda por descripción; sin descripcion
    // podría o no devolver todo. Lo dejamos pasar: si viene vacío, no
    // actualizamos nada y queda en el log para investigar.
    return $json;
}

// Aplica cada artículo del ERP al producto local correspondiente.
// Solo actualiza los campos que trae la API (precio, stock, marca, um, nombre).
// NO crea productos nuevos ni cambia categoría — eso se maneja aparte.
function aplicarArticulos(PDO $pdo, int $tiendaId, array $articulos): array {
    $upd = $pdo->prepare('
        UPDATE productos
           SET nombre = COALESCE(NULLIF(?, \'\'), nombre),
               marca  = COALESCE(NULLIF(?, \'\'), marca),
               um     = COALESCE(NULLIF(?, \'\'), um),
               precio = ?,
               stock  = ?,
               updated_at = NOW()
         WHERE tienda_id = ? AND codigo = ?
    ');

    $actualizados = 0; $sinCambio = 0; $noEncontrados = 0;
    foreach ($articulos as $a) {
        $codigo = trim((string) ($a['CodigoArticulo'] ?? ''));
        if ($codigo === '') continue;

        $nombre = trim((string) ($a['Descripcion'] ?? ''));
        $marca  = trim((string) ($a['Marca'] ?? ''));
        $um     = trim((string) ($a['UM'] ?? ''));
        $precio = round((float) ($a['PrecioLista'] ?? 0), 2);
        $stock  = (int) floor((float) ($a['Stock'] ?? 0));

        $upd->execute([$nombre, $marca, $um, $precio, $stock, $tiendaId, $codigo]);
        $n = $upd->rowCount();
        if ($n === 0) $noEncontrados++;
        else          $actualizados++;
    }
    return ['actualizados' => $actualizados, 'sin_cambio' => $sinCambio, 'no_encontrados' => $noEncontrados];
}
