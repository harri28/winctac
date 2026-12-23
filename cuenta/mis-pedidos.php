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
                $saldoFid = kardexCampo($kFid['data'][0], 'Saldo', 'saldo');
            }
        }
        ?>
        <?php if ($codigoFid !== ''): ?>
        <div class="fid-tarjeta" style="position:relative;max-width:360px;margin:0 auto 28px">
            <img src="<?= BASE_URL ?>/assets/img/tarjeta-puntos.png" alt="Tus puntos WIN TAC" style="width:100%;display:block">
            <div style="position:absolute;left:6%;top:8%;display:inline-block;padding:.35em .6em;border-radius:8px;background:#dc2626;box-shadow:0 2px 6px rgba(0,0,0,.25);text-align:left;font-weight:800;font-size:clamp(1.4rem,5vw,2rem);color:#fff;line-height:1">
                <?= $saldoFid === null ? '—' : htmlspecialchars((string) $saldoFid) ?>
            </div>
            <div style="text-align:center;margin-top:12px;font-size:.9rem;color:var(--text-muted)">
                Código de cliente: <strong><?= htmlspecialchars($codigoFid) ?></strong> ·
                <a href="<?= BASE_URL ?>/cuenta/puntos">Ver mis movimientos</a>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!$pedidos): ?>
        <div class="empty-state">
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
