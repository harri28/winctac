<?php
// Programa de puntos (público). Dos formularios:
//  - "validar": indica si un DNI está afiliado (sin mostrar datos del cliente).
//  - "puntos": con solo el DNI muestra el kardex de puntos que devuelve el ERP.
// Cada consulta cuenta como intento para frenar la búsqueda masiva de DNI.
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/fidelizacion_api.php';

$resultado = null;        // validar: true = afiliado, false = no afiliado
$error = '';
$puntos = null;           // consulta de puntos: null = sin consulta
$errorPuntos = '';
$movimientos = [];
$dniPuntos = '';

// Límite de consultas (por IP): comparte el mismo contador para las dos consultas.
function programaPuntosLimite(PDO $pdo, string $clave): ?string {
    $b = loginBloqueado($pdo, $clave);
    return $b ? 'Demasiadas consultas. Intenta de nuevo en ' . ceil($b / 60) . ' minuto(s).' : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = ($_POST['accion'] ?? 'validar') === 'puntos' ? 'puntos' : 'validar';
    $dni    = preg_replace('/\D/', '', (string) ($_POST['dni'] ?? ''));
    $pdo    = getDB();
    $clave  = loginClave('consulta-dni:' . ($_SERVER['REMOTE_ADDR'] ?? ''));

    if ($accion === 'validar') {
        if (!preg_match('/^\d{8}$/', $dni)) {
            $error = 'Ingresa un DNI de 8 dígitos.';
        } elseif ($msg = programaPuntosLimite($pdo, $clave)) {
            $error = $msg;
        } else {
            registrarIntentoFallido($pdo, $clave);
            $v = fidValidarDni($pdo, $dni);
            if ($v['ok']) $resultado = (bool) $v['registrado'];
            else $error = 'No pudimos consultar en este momento. Intenta más tarde.';
        }
    } else {
        $dniPuntos = $dni;
        if (!preg_match('/^\d{8}$/', $dni)) {
            $errorPuntos = 'Ingresa un DNI de 8 dígitos.';
        } elseif ($msg = programaPuntosLimite($pdo, $clave)) {
            $errorPuntos = $msg;
        } else {
            registrarIntentoFallido($pdo, $clave);
            $v = fidValidarDni($pdo, $dni);
            if (!$v['ok']) {
                $errorPuntos = 'No pudimos consultar en este momento. Intenta más tarde.';
            } elseif (!$v['registrado'] || $v['codigo'] === '') {
                $puntos = false;   // no afiliado
            } else {
                $k = fidKardex($pdo, $v['codigo']);
                if ($k['ok']) {
                    $puntos = true;
                    $movimientos = $k['data'];
                } else {
                    $errorPuntos = 'No pudimos cargar tus puntos en este momento. Intenta más tarde.';
                }
            }
        }
    }
}

$pageTitle   = 'Programa de puntos';
$currentPage = 'puntos';
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-wrapper">
    <div class="container">
        <div style="max-width:1100px;margin:0 auto">

            <!-- Formulario principal: registro y validación de DNI -->
            <div class="auth-card" style="max-width:none">
                <div class="auth-title"><i class="fas fa-star" style="color:var(--primary)"></i> Regístrate para recibir puntos</div>
                <div class="auth-sub">Acumula puntos con tus compras en nuestra tienda física, identificándote con tu DNI, y canjéalos en tienda.</div>

                <div style="text-align:center;margin:18px 0 24px">
                    <a href="<?= BASE_URL ?>/cuenta/registro" class="btn btn-primary btn-lg"><i class="fas fa-user-plus"></i> Crear cuenta</a>
                </div>

                <div style="border-top:1px solid var(--border);padding-top:20px">
                    <div style="font-weight:600;margin-bottom:8px">¿Ya estás registrado? Valida tu DNI</div>

                    <?php if ($error): ?>
                    <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
                    <?php endif; ?>
                    <?php if ($resultado === true): ?>
                    <div class="alert alert-success">Ya estás registrado en el programa de puntos. Consulta tus puntos abajo.</div>
                    <?php elseif ($resultado === false): ?>
                    <div class="alert" style="background:var(--primary-bg);color:var(--text);border-left:4px solid var(--primary)">
                        Aún no estás registrado en el programa de puntos. Crea tu cuenta para afiliarte.
                    </div>
                    <?php endif; ?>

                    <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap"
                          onsubmit="const b=this.querySelector('button'); b.disabled=true; b.innerHTML='<i class=&quot;fas fa-spinner fa-spin&quot;></i> Validando…';">
                        <input type="hidden" name="accion" value="validar">
                        <input type="text" name="dni" class="form-control" maxlength="8" inputmode="numeric" placeholder="DNI (8 dígitos)" required
                               value="<?= htmlspecialchars(($_POST['accion'] ?? '') === 'validar' ? ($_POST['dni'] ?? '') : '') ?>" style="flex:1;min-width:180px">
                        <button type="submit" class="btn btn-secondary"><i class="fas fa-check"></i> Validar</button>
                    </form>
                </div>
            </div>

            <!-- Consulta de puntos: solo con el DNI -->
            <div class="auth-card" style="max-width:none;margin-top:20px;padding:20px">
                <div style="font-weight:700;margin-bottom:4px"><i class="fas fa-search" style="color:var(--primary)"></i> Consulta tus puntos</div>
                <div style="font-size:.85rem;color:var(--text-muted);margin-bottom:12px">Ingresa tu DNI para ver tus movimientos de puntos.</div>

                <?php if ($errorPuntos): ?>
                <div class="alert alert-error"><?= htmlspecialchars($errorPuntos) ?></div>
                <?php endif; ?>

                <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap"
                      onsubmit="const b=this.querySelector('button'); b.disabled=true; b.innerHTML='<i class=&quot;fas fa-spinner fa-spin&quot;></i> Consultando…';">
                    <input type="hidden" name="accion" value="puntos">
                    <input type="text" name="dni" class="form-control" maxlength="8" inputmode="numeric" placeholder="DNI (8 dígitos)" required
                           value="<?= htmlspecialchars($dniPuntos) ?>" style="flex:1;min-width:180px">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Consultar</button>
                </form>

                <?php if ($puntos === false): ?>
                <div class="alert" style="margin-top:16px;background:var(--primary-bg);color:var(--text);border-left:4px solid var(--primary)">
                    Este DNI no está registrado en el programa de puntos.
                </div>
                <?php elseif ($puntos === true && !$movimientos): ?>
                <div class="empty-state" style="padding:24px">
                    <h3>Respuesta vacía</h3>
                    <p>No hay movimientos de puntos registrados para este DNI.</p>
                </div>
                <?php elseif ($puntos === true): ?>
                <div style="margin-top:16px">
                    <table class="data-table kardex-tabla">
                        <thead>
                            <tr>
                                <th>Fecha</th><th>Concepto</th><th>Campaña</th><th>Vence</th><th>Voucher</th>
                                <th>Puntos</th><th>En dinero</th><th>Consumido</th><th>Saldo</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($movimientos as $m): ?>
                        <tr>
                            <td data-label="Fecha" style="white-space:nowrap"><?= htmlspecialchars(kardexFecha(kardexCampo($m, 'FechaRegistro', 'fechaRegistro'))) ?></td>
                            <td data-label="Concepto"><?= htmlspecialchars(kardexConcepto(kardexCampo($m, 'CodigoConcepto', 'codigoConcepto'))) ?></td>
                            <td data-label="Campaña"><?= htmlspecialchars((string) (kardexCampo($m, 'CodigoCampaña', 'CodigoCampana', 'codigoCampana') ?? '')) ?></td>
                            <td data-label="Vence" style="white-space:nowrap"><?= htmlspecialchars(kardexSoloFecha(kardexCampo($m, 'FechaVencimiento', 'fechaVencimiento'))) ?></td>
                            <td data-label="Voucher"><?= htmlspecialchars((string) (kardexCampo($m, 'Voucher', 'voucher') ?? '')) ?></td>
                            <td data-label="Puntos" style="font-weight:700"><?= htmlspecialchars((string) (kardexCampo($m, 'Puntos', 'puntos') ?? '')) ?></td>
                            <td data-label="En dinero"><?= htmlspecialchars((string) (kardexCampo($m, 'EnDinero', 'enDinero') ?? '')) ?></td>
                            <td data-label="Consumido"><?= htmlspecialchars((string) (kardexCampo($m, 'Consumido', 'consumido') ?? '')) ?></td>
                            <td data-label="Saldo" style="font-weight:700"><?= htmlspecialchars((string) (kardexCampo($m, 'Saldo', 'saldo') ?? '')) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>

        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
