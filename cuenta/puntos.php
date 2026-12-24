<?php
// La auth debe resolverse ANTES de includes/header.php: ese archivo ya
// imprime HTML, así que un header('Location: ...') después fallaría en
// silencio (headers already sent) en vez de redirigir a login.
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth_cliente.php';
require_once __DIR__ . '/../config/database.php';

require_once __DIR__ . '/../includes/identidad.php';
require_once __DIR__ . '/../includes/crm.php';   // define crmVincularCliente(): completar DNI vincula con el padrón CRM
require_once __DIR__ . '/../includes/fidelizacion_api.php';

requireClienteAuth();

// Clientes registrados antes de que el DNI fuera obligatorio: lo completan
// aquí para acumular puntos también en la tienda física.
$dniMsg = '';
$dniError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['completar_dni'])) {
    $r = clienteAsignarDni(getDB(), clienteId(), $_POST['dni'] ?? '');
    if ($r['ok']) {
        $acreditados = $r['acreditados'];
        $dniMsg = 'DNI registrado. Desde ahora tus compras en tienda física también suman puntos.'
            . ($acreditados ? " Se acreditaron $acreditados puntos de compras anteriores." : '');
    } else {
        $dniError = $r['error'];
    }
}

$pageTitle  = 'Mis Puntos';
$currentPage = 'puntos';
require_once __DIR__ . '/../includes/header.php';

$pdo = getDB();

// Solo se muestra lo que devuelve el ERP: los puntos no se calculan aquí.
$clienteRow = $pdo->prepare('SELECT dni, codigo_erp FROM clientes WHERE id = ?');
$clienteRow->execute([clienteId()]);
$clienteRow = $clienteRow->fetch() ?: [];
$clienteDni = trim((string) ($clienteRow['dni'] ?? ''));
$codigoErp  = trim((string) ($clienteRow['codigo_erp'] ?? ''));

$kardex = $codigoErp !== '' ? fidKardex($pdo, $codigoErp) : null;

// Aviso del CRM (saldo pendiente de validar): solo el aviso, nunca montos del CRM
$avisoCrm = crmMensajeCliente($pdo, clienteId());
?>

<div class="page-wrapper">
    <div class="container">
        <div class="cuenta-layout">
            <?php $cuentaActiva = 'puntos'; require __DIR__ . '/../includes/cuenta_sidebar.php'; ?>
            <div class="cuenta-main">
        <div class="section-header" style="margin-bottom:24px">
            <h2 class="section-title"><i class="fas fa-star"></i> Mis Puntos</h2>
        </div>

        <?php if ($avisoCrm): ?>
        <div class="alert" style="background:var(--primary-bg);color:var(--text);border-left:4px solid var(--primary);margin-bottom:24px">
            <i class="fas fa-store" style="color:var(--primary)"></i> <?= htmlspecialchars($avisoCrm) ?>
        </div>
        <?php endif; ?>
        <?php if ($dniMsg): ?><div class="alert alert-success"><?= htmlspecialchars($dniMsg) ?></div><?php endif; ?>
        <?php if (!$clienteDni): ?>
        <div class="card" style="margin-bottom:24px;border-left:4px solid var(--primary)">
            <div class="card-title"><i class="fas fa-id-card"></i> Completa tu DNI</div>
            <p style="font-size:.85rem;color:var(--text-muted);margin-bottom:12px">
                Registra tu DNI para acumular puntos también cuando compres en nuestra tienda física. Si ya compraste antes identificándote con él, esos puntos se acreditarán ahora.
            </p>
            <?php if ($dniError): ?><div class="alert alert-error"><?= htmlspecialchars($dniError) ?></div><?php endif; ?>
            <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap">
                <input type="hidden" name="completar_dni" value="1">
                <input type="text" name="dni" class="form-control" maxlength="15" inputmode="numeric" placeholder="DNI (8 dígitos)" style="max-width:220px" required>
                <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Guardar DNI</button>
            </form>
        </div>
        <?php endif; ?>

        <?php
            // Saldo actual: suma de la columna Saldo de todos los movimientos.
            $saldoActual = null;
            if ($kardex && $kardex['ok'] && !empty($kardex['data'])) {
                $saldoActual = 0;
                foreach ($kardex['data'] as $movSaldo) {
                    $saldoActual += (int) (kardexCampo($movSaldo, 'Saldo', 'saldo') ?? 0);
                }
            }
        ?>
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:14px">
            <h3 style="margin:0"><i class="fas fa-history"></i> Movimientos de puntos</h3>
            <?php if ($saldoActual !== null && $saldoActual !== ''): ?>
            <div style="background:#fef9c3;color:#713f12;border:1px solid #fde68a;border-radius:999px;padding:8px 16px;font-weight:600;font-size:.92rem">
                Tu saldo actual es de <strong style="font-size:1.05rem"><?= htmlspecialchars((string) $saldoActual) ?></strong> puntos
            </div>
            <?php endif; ?>
        </div>

        <?php if ($codigoErp === ''): ?>
        <div class="empty-state" style="padding:40px">
            <i class="fas fa-star"></i>
            <h3>Tu cuenta aún no está vinculada al programa de puntos</h3>
        </div>

        <?php elseif (!$kardex['ok']): ?>
        <div class="alert alert-error">No pudimos cargar tus puntos en este momento. Intenta más tarde.</div>

        <?php elseif (!$kardex['data']): ?>
        <div class="empty-state" style="padding:40px">
            <i class="fas fa-history"></i>
            <h3>Respuesta vacía</h3>
            <p>El programa de puntos no tiene movimientos registrados para tu cuenta.</p>
        </div>

        <?php else: ?>
        <?php
            // Paginación: 15 movimientos por página. Los totales siguen usando todos los movimientos.
            $porPagina  = 15;
            $movsTodos  = $kardex['data'];
            $totalPag   = max(1, (int) ceil(count($movsTodos) / $porPagina));
            $pagina     = min(max(1, (int) ($_GET['pagina'] ?? 1)), $totalPag);
            $movsPagina = array_slice($movsTodos, ($pagina - 1) * $porPagina, $porPagina);
        ?>
        <div class="card">
            <table class="data-table kardex-tabla">
                <thead>
                    <tr>
                        <th>Fecha</th><th>Concepto</th><th>Campaña</th><th>Vence</th><th>Voucher</th>
                        <th style="text-align:right">Puntos</th><th style="text-align:right;white-space:nowrap">En dinero</th><th style="text-align:right">Consumido</th><th style="text-align:right">Saldo</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($movsPagina as $m): ?>
                <tr>
                    <td data-label="Fecha" style="white-space:nowrap"><?= htmlspecialchars(kardexFecha(kardexCampo($m, 'FechaRegistro', 'fechaRegistro'))) ?></td>
                    <td data-label="Concepto"><?= htmlspecialchars(kardexConcepto(kardexCampo($m, 'CodigoConcepto', 'codigoConcepto'))) ?></td>
                    <td data-label="Campaña"><?= htmlspecialchars((string) (kardexCampo($m, 'CodigoCampaña', 'CodigoCampana', 'codigoCampana') ?? '')) ?></td>
                    <td data-label="Vence" style="white-space:nowrap"><?= htmlspecialchars(kardexSoloFecha(kardexCampo($m, 'FechaVencimiento', 'fechaVencimiento'))) ?></td>
                    <td data-label="Voucher"><?= htmlspecialchars((string) (kardexCampo($m, 'Voucher', 'voucher') ?? '')) ?></td>
                    <td data-label="Puntos" style="font-weight:700;text-align:right"><?= htmlspecialchars((string) (kardexCampo($m, 'Puntos', 'puntos') ?? '')) ?></td>
                    <?php
                        $enDinero = kardexCampo($m, 'EnDinero', 'enDinero');
                        $enDineroTxt = ($enDinero === null || $enDinero === '') ? '' : 'S/ ' . number_format((float) $enDinero, 2);
                    ?>
                    <td data-label="En dinero" style="text-align:right"><?= htmlspecialchars($enDineroTxt) ?></td>
                    <td data-label="Consumido" style="text-align:right"><?= htmlspecialchars((string) (kardexCampo($m, 'Consumido', 'consumido') ?? '')) ?></td>
                    <td data-label="Saldo" style="font-weight:700;text-align:right"><?= htmlspecialchars((string) (kardexCampo($m, 'Saldo', 'saldo') ?? '')) ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPag > 1): ?>
        <nav aria-label="Páginas de movimientos" style="display:flex;gap:6px;justify-content:center;flex-wrap:wrap;margin-top:14px">
            <?php for ($i = 1; $i <= $totalPag; $i++): ?>
            <a href="<?= htmlspecialchars(strtok($_SERVER['REQUEST_URI'], '?')) ?>?pagina=<?= $i ?>"
               style="min-width:36px;height:36px;display:inline-flex;align-items:center;justify-content:center;border-radius:8px;border:1px solid var(--border);font-weight:700;text-decoration:none;<?= $i === $pagina ? 'background:var(--primary);color:#fff;border-color:var(--primary)' : 'background:#fff;color:var(--text)' ?>"><?= $i ?></a>
            <?php endfor; ?>
        </nav>
        <?php endif; ?>

        <?php
            // Totales: suma de Puntos y de Saldo de todos los movimientos.
            $totPuntos = 0;
            $totSaldo  = 0;
            foreach ($kardex['data'] as $mt) {
                $totPuntos += (int) (kardexCampo($mt, 'Puntos', 'puntos') ?? 0);
                $totSaldo  += (int) (kardexCampo($mt, 'Saldo', 'saldo') ?? 0);
            }
        ?>
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-top:14px;padding:14px 18px;background:#fef9c3;border:1px solid #fde68a;border-radius:var(--radius);color:#713f12;font-weight:700">
            <span>Total</span>
            <span>Puntos: <?= $totPuntos ?> &nbsp;·&nbsp; Saldo: <?= $totSaldo ?></span>
        </div>
        <?php endif; ?>
    </div>
    </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
