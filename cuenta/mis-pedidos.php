<?php
// La auth debe resolverse ANTES de includes/header.php: ese archivo ya
// imprime HTML, así que un header('Location: ...') después fallaría en
// silencio (headers already sent) en vez de redirigir a login.
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth_cliente.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/fidelizacion_api.php';

requireClienteAuth();

$pageTitle  = 'Mis Pedidos';
$currentPage = 'pedidos';
require_once __DIR__ . '/../includes/header.php';

$pdo = getDB();
$pedidos = $pdo->prepare('
    SELECT p.*, e.nombre AS empresa_nombre
    FROM pedidos p
    LEFT JOIN empresas_envio e ON e.id = p.empresa_envio_id
    WHERE p.cliente_id = ?
    ORDER BY p.created_at DESC
');
$pedidos->execute([clienteId()]);
$pedidos = $pedidos->fetchAll();

$estadoLabel = ['pendiente' => 'Pendiente', 'confirmado' => 'Confirmado', 'enviado' => 'Enviado', 'entregado' => 'Entregado', 'cancelado' => 'Cancelado'];
?>

<div class="page-wrapper">
    <div class="container">
        <div class="cuenta-layout">
            <?php $cuentaActiva = 'pedidos'; require __DIR__ . '/../includes/cuenta_sidebar.php'; ?>
            <div class="cuenta-main">
        <div class="section-header" style="margin-bottom:24px">
            <h2 class="section-title"><i class="fas fa-list"></i> Mis Pedidos</h2>
            <a href="<?= BASE_URL ?>/" class="btn btn-secondary"><i class="fas fa-store"></i> Seguir comprando</a>
        </div>

        <?php
        // Tarjeta de puntos: el saldo es el del movimiento más reciente que devuelve el ERP.
        $clienteFid = $pdo->prepare('SELECT codigo_erp FROM clientes WHERE id = ?');
        $clienteFid->execute([clienteId()]);
        $codigoFid = trim((string) ($clienteFid->fetchColumn() ?: ''));
        $saldoFid = null;
        if ($codigoFid !== '') {
            $kFid = fidKardex($pdo, $codigoFid);
            if ($kFid['ok'] && !empty($kFid['data'])) {
                // Saldo disponible: suma de la columna Saldo de todos los movimientos.
                $saldoFid = 0;
                foreach ($kFid['data'] as $movSaldo) {
                    $saldoFid += (int) (kardexCampo($movSaldo, 'Saldo', 'saldo') ?? 0);
                }
            }
        }
        ?>
        <?php if ($codigoFid !== ''): ?>
        <style>
        /* Latido suave del saldo de puntos (se desactiva si el sistema pide menos movimiento) */
        @keyframes saldo-latido {
            0%, 100% { transform: scale(1); }
            14%      { transform: scale(1.08); }
            28%      { transform: scale(1); }
            42%      { transform: scale(1.05); }
            70%      { transform: scale(1); }
        }
        .saldo-latido { display: inline-block; transform-origin: left center; animation: saldo-latido 1.8s ease-in-out infinite; }
        @media (prefers-reduced-motion: reduce) { .saldo-latido { animation: none; } }
        </style>
        <div class="fid-tarjeta" style="display:flex;align-items:center;gap:28px;flex-wrap:wrap;background:#fff;border:1px solid var(--border);border-radius:var(--radius);padding:24px;margin-bottom:28px">
            <!-- Ilustración principal (izquierda) -->
            <img src="<?= BASE_URL ?>/assets/img/tarjeta-puntos.png" alt="" style="width:260px;max-width:100%;height:auto;flex-shrink:0;border-radius:12px">

            <!-- Datos (derecha), en orden de lectura: saldo, código, acción -->
            <div style="flex:1;min-width:220px;display:flex;flex-direction:column;align-items:flex-start;gap:6px">
                <div style="font-size:.78rem;text-transform:uppercase;letter-spacing:.06em;color:var(--text-muted);font-weight:600">Saldo de puntos</div>
                <div class="saldo-latido" style="position:relative;width:150px;height:150px">
                    <svg viewBox="0 0 100 100" aria-hidden="true" style="position:absolute;inset:0;width:100%;height:100%">
                        <polygon points="54,4 62,31 95,26 70,48 84,92 49,69 18,94 32,58 4,40 41,37" fill="#facc15"/>
                    </svg>
                    <div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:clamp(1.5rem,4vw,2.1rem);font-weight:800;color:#1f2937;line-height:1">
                        <?= $saldoFid === null ? '—' : htmlspecialchars((string) $saldoFid) ?>
                    </div>
                </div>
                <div style="font-size:.9rem;color:var(--text-muted)">
                    Código de cliente: <strong style="color:var(--text)"><?= htmlspecialchars($codigoFid) ?></strong>
                </div>
                <a href="<?= BASE_URL ?>/cuenta/puntos" class="btn btn-secondary" style="margin-top:8px">Ver movimientos</a>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!$pedidos): ?>
        <div class="empty-state" style="background:#fff;border:1px solid var(--border);border-radius:var(--radius);padding:56px 24px">
            <i class="fas fa-box-open"></i>
            <h3>No tienes pedidos aún</h3>
            <p>¡Haz tu primer pedido y aparecerá aquí!</p>
            <a href="<?= BASE_URL ?>/" class="btn btn-primary" style="margin-top:16px">Ver productos</a>
        </div>
        <?php else: ?>
        <?php foreach ($pedidos as $p):
            $estado = $p['estado'];
            $badgeClass = 'badge-' . ($estado ?: 'pendiente');
        ?>
        <details class="pedido-row" style="flex-direction:column;align-items:stretch;cursor:pointer">
            <summary style="display:flex;align-items:center;gap:16px;list-style:none">
                <div class="pedido-codigo"><?= htmlspecialchars($p['codigo']) ?></div>
                <div>
                    <div style="font-weight:600;font-size:.9rem"><?= date('d/m/Y H:i', strtotime($p['created_at'])) ?></div>
                    <div class="pedido-fecha"><?= htmlspecialchars($p['empresa_nombre'] ?? 'Sin envío') ?></div>
                </div>
                <span class="badge <?= $badgeClass ?>"><?= $estadoLabel[$estado] ?? $estado ?></span>
                <div class="pedido-total">S/ <?= number_format($p['total'], 2) ?></div>
                <i class="fas fa-chevron-down" style="color:var(--text-muted);margin-left:auto;font-size:.8rem"></i>
            </summary>

            <?php
            $det = $pdo->prepare('SELECT * FROM pedido_detalles WHERE pedido_id = ?');
            $det->execute([$p['id']]);
            $det = $det->fetchAll();
            ?>
            <div style="margin-top:14px;padding-top:14px;border-top:1px solid var(--border)">
                <?php foreach ($det as $d): ?>
                <div style="display:flex;justify-content:space-between;font-size:.88rem;padding:4px 0">
                    <span><?= htmlspecialchars($d['producto_nombre']) ?> <span style="color:var(--text-muted)">x<?= $d['cantidad'] ?></span></span>
                    <span style="font-weight:600">S/ <?= number_format($d['subtotal'], 2) ?></span>
                </div>
                <?php endforeach; ?>
                <div style="display:flex;justify-content:space-between;font-size:.85rem;color:var(--text-muted);margin-top:6px">
                    <span>Envío</span><span>S/ <?= number_format($p['costo_envio'], 2) ?></span>
                </div>
                <div style="display:flex;justify-content:space-between;font-weight:700;color:var(--primary);margin-top:6px;padding-top:6px;border-top:1px solid var(--border)">
                    <span>Total</span><span>S/ <?= number_format($p['total'], 2) ?></span>
                </div>
                <div style="margin-top:10px;font-size:.82rem;color:var(--text-muted)">
                    Pago: <?= htmlspecialchars(strtoupper($p['metodo_pago'])) ?>
                    <?php if ($p['direccion_entrega']): ?>
                    &nbsp;|&nbsp; Dirección: <?= htmlspecialchars($p['direccion_entrega']) ?>
                    <?php endif; ?>
                </div>
            </div>
        </details>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
