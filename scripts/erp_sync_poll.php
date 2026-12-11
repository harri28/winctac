<?php
// ============================================================
// Sincronización automática de STOCK desde el ERP (cron)
//
// Por cada tienda con config.erp_sync_activo = TRUE, si pasó
// config.erp_sync_intervalo_min desde el último inicio, recorre todos los
// productos activos en lotes y actualiza su stock desde el ERP.
// La lógica está en includes/erp_stock.php (la misma que usan los botones
// manuales de Configurar Api).
//
// Cron sugerido (correr cada 5 min; el intervalo real lo decide la BD):
//   */5 * * * * cd /var/www/ecomerce && /usr/bin/php scripts/erp_sync_poll.php >> /var/log/wintac-erp-sync.log 2>&1
//
// Necesita las mismas env vars de BD que el sitio web (DB_HOST/PORT/NAME/USER/PASS).
// ============================================================

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo CLI'); }

$raiz = dirname(__DIR__);
chdir($raiz);
require_once $raiz . '/config/database.php';
require_once $raiz . '/includes/erp_stock.php';

$pdo = getDB();
$tiendas = $pdo->query("SELECT id, slug FROM tiendas WHERE activo = TRUE")->fetchAll();
$log = fn (string $m) => fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $m . PHP_EOL);

foreach ($tiendas as $tienda) {
    $tiendaId = (int) $tienda['id'];

    // 1. Config de sync de esta tienda
    $stmt = $pdo->prepare('SELECT erp_sync_url, erp_sync_token, erp_sync_almacen, erp_sync_intervalo_min, erp_sync_activo FROM config WHERE id = ?');
    $stmt->execute([$tiendaId]);
    $cfg = $stmt->fetch() ?: [];
    if (empty($cfg['erp_sync_activo']) || empty($cfg['erp_sync_url'])) continue;

    // 2. ¿Toca ya?
    $due = $pdo->prepare('SELECT CASE WHEN erp_sync_ultimo_at IS NULL THEN TRUE ELSE (NOW() - erp_sync_ultimo_at) >= (erp_sync_intervalo_min * interval \'1 minute\') END FROM config WHERE id = ?');
    $due->execute([$tiendaId]);
    if (!$due->fetchColumn()) {
        $log("tienda {$tienda['slug']}: aún no toca (intervalo {$cfg['erp_sync_intervalo_min']} min)");
        continue;
    }

    $log("tienda {$tienda['slug']}: iniciando sync de stock…");

    // Marcamos el inicio antes de consultar: el cron de 5 min no debe lanzar otra corrida mientras esta sigue.
    $pdo->prepare('UPDATE config SET erp_sync_ultimo_at = NOW(), erp_sync_cursor = 0 WHERE id = ?')->execute([$tiendaId]);

    try {
        $acum = ['procesados' => 0, 'actualizados' => 0, 'sin_cambio' => 0, 'sin_match' => 0, 'errores' => 0];
        do {
            $r = erpSincronizarStockLote($pdo, $tiendaId, (string) $cfg['erp_sync_url'], (string) $cfg['erp_sync_token'], (string) $cfg['erp_sync_almacen'], 50);
            foreach ($acum as $k => $_) $acum[$k] += $r[$k];
        } while (!$r['terminado']);

        $resumen = 'ok · ' . erpResumenLote($acum);
        $log("tienda {$tienda['slug']}: $resumen");
    } catch (Throwable $e) {
        $resumen = 'error · ' . $e->getMessage();
        $log("tienda {$tienda['slug']}: $resumen");
    }

    $pdo->prepare('UPDATE config SET erp_sync_ultimo_resultado = ? WHERE id = ?')
        ->execute([mb_substr($resumen, 0, 500), $tiendaId]);
}
