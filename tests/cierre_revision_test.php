<?php
// Revisión final del módulo CRM: sesión de cuentas inactivas, fuente única al
// registrarse y normalización del celular.
require_once dirname(__DIR__) . '/includes/auth_cliente.php';

function fx_cliente(PDO $pdo, array $override = []): array {
    $r = clienteRegistrar($pdo, array_merge([
        'nombre' => 'Rosa', 'apellidos' => 'Quispe', 'dni' => '41234567',
        'email' => 'rosa@x.pe', 'celular' => '999888777', 'password' => 'secreto1',
    ], $override));
    if (!$r['ok']) throw new RuntimeException('fx_cliente: ' . $r['error']);
    return $r['cliente'];
}
function fx_valor(PDO $pdo, string $sql) {
    return $pdo->query($sql)->fetchColumn();
}
function fx_compraPendiente(PDO $pdo, string $dni, string $comp = 'B001-000123', string $monto = '80.00'): int {
    $r = registrarCompraTienda($pdo, ['dni' => $dni, 'comprobante' => $comp, 'fecha' => date('Y-m-d'), 'monto' => $monto], 'manual', null);
    if (!$r['ok'] || $r['estado'] !== 'pendiente') throw new RuntimeException('fx_compraPendiente: ' . ($r['error'] ?? $r['estado']));
    return (int) $r['id'];
}

test('Cierre #1: anonimizada → clienteAsignarDni falla y no escribe nada', function () {
    limpiarBD(); $pdo = getDB();
    $c = fx_cliente($pdo);
    $id = (int) $c['id'];
    anonimizarCliente($pdo, $id, crearAdmin('admin'));
    $compra = fx_compraPendiente($pdo, '52345678');
    $movs = (int) fx_valor($pdo, 'SELECT COUNT(*) FROM puntos_movimientos');

    $r = clienteAsignarDni($pdo, $id, '52345678');
    assertSame(false, $r['ok']);
    assertSame('Esta cuenta está desactivada: no se puede registrar un DNI.', $r['error']);
    assertSame('', fx_valor($pdo, "SELECT dni FROM clientes WHERE id = $id"));
    assertSame($movs, (int) fx_valor($pdo, 'SELECT COUNT(*) FROM puntos_movimientos'));
    assertSame('pendiente', fx_valor($pdo, "SELECT estado FROM compras_tienda WHERE id = $compra"));
    assertSame(0, (int) fx_valor($pdo, "SELECT puntos_saldo FROM clientes WHERE id = $id"));
});

test('Cierre #1: la sesión de una cuenta inactiva o inexistente se cierra', function () {
    limpiarBD(); $pdo = getDB();
    $c = fx_cliente($pdo);
    $id = (int) $c['id'];
    $_SESSION = [];
    loginCliente($c);
    assertSame(true, clienteCuentaActiva($id, true));
    assertSame(true, clienteLogueado(true));

    anonimizarCliente($pdo, $id, crearAdmin('admin'));
    assertSame(false, clienteCuentaActiva($id, true));
    assertSame(false, clienteLogueado(true));
    assertTrue(!isset($_SESSION['cliente_id']), 'la sesión se cerró');
    assertSame(0, clienteId());

    // Desactivada a mano e inexistente
    $otro = fx_cliente($pdo, ['dni' => '52345678', 'email' => 'otro@x.pe']);
    $pdo->exec("UPDATE clientes SET activo = FALSE WHERE id = {$otro['id']}");
    loginCliente($otro);
    assertSame(false, clienteLogueado(true));
    $_SESSION['cliente_id'] = 999999;
    assertSame(false, clienteLogueado(true));
    assertTrue(!isset($_SESSION['cliente_id']), 'inexistente: sesión cerrada');
    $_SESSION = [];
});

test('Cierre #1: una cuenta anonimizada no se puede reactivar; una desactivada normal sí', function () {
    limpiarBD(); $pdo = getDB();
    $c = fx_cliente($pdo);
    $id = (int) $c['id'];
    anonimizarCliente($pdo, $id, crearAdmin('admin'));
    $r = clienteCambiarActivo($pdo, $id, true);
    assertSame(false, $r['ok']);
    assertSame('Esta cuenta fue anonimizada: no se puede reactivar.', $r['error']);
    assertSame(false, fx_valor($pdo, "SELECT activo FROM clientes WHERE id = $id"));
    assertSame(true, clienteCambiarActivo($pdo, $id, false)['ok'], 'desactivar sigue permitido');

    $otro = fx_cliente($pdo, ['dni' => '52345678', 'email' => 'otro@x.pe']);
    assertSame(true, clienteCambiarActivo($pdo, (int) $otro['id'], false)['ok']);
    assertSame(false, fx_valor($pdo, "SELECT activo FROM clientes WHERE id = {$otro['id']}"));
    assertSame(true, clienteCambiarActivo($pdo, (int) $otro['id'], true)['ok']);
    assertSame(true, fx_valor($pdo, "SELECT activo FROM clientes WHERE id = {$otro['id']}"));
    assertSame('Cliente no encontrado.', clienteCambiarActivo($pdo, 999999, true)['error']);
});

test('Cierre #2: con fuente crm, registrarse no acredita compras pendientes (siguen pendientes)', function () {
    limpiarBD(); $pdo = getDB();
    $compra = fx_compraPendiente($pdo, '41234567');
    $pdo->exec("UPDATE config SET fuente_compras_tienda = 'crm' WHERE id = 1");
    $c = fx_cliente($pdo);
    assertSame(0, acreditarComprasPendientes($pdo, (int) $c['id'], '41234567'));
    assertSame('pendiente', fx_valor($pdo, "SELECT estado FROM compras_tienda WHERE id = $compra"));
    assertSame(0, (int) fx_valor($pdo, "SELECT puntos_saldo FROM clientes WHERE id = {$c['id']}"));
    assertSame(0, (int) fx_valor($pdo, 'SELECT COUNT(*) FROM puntos_movimientos'));

    // Completar el DNI en Mis puntos tampoco acredita
    $pdo->exec("INSERT INTO clientes (nombre, email, password_hash, dni) VALUES ('Sin', 'sin@x.pe', 'h', '')");
    $sin = (int) fx_valor($pdo, "SELECT id FROM clientes WHERE email = 'sin@x.pe'");
    $pdo->exec("UPDATE config SET fuente_compras_tienda = 'manual' WHERE id = 1");
    $compra2 = fx_compraPendiente($pdo, '52345678', 'B001-000124');
    $pdo->exec("UPDATE config SET fuente_compras_tienda = 'crm' WHERE id = 1");
    $r = clienteAsignarDni($pdo, $sin, '52345678');
    assertSame([true, 0], [$r['ok'], $r['acreditados']]);
    assertSame('pendiente', fx_valor($pdo, "SELECT estado FROM compras_tienda WHERE id = $compra2"));
});

test('Cierre #2: con fuente manual, registrarse acredita las compras pendientes', function () {
    limpiarBD(); $pdo = getDB();
    $compra = fx_compraPendiente($pdo, '41234567');
    $c = fx_cliente($pdo);
    assertSame('otorgado', fx_valor($pdo, "SELECT estado FROM compras_tienda WHERE id = $compra"));
    assertSame(80, (int) fx_valor($pdo, "SELECT puntos_saldo FROM clientes WHERE id = {$c['id']}"));
});

test('Cierre #3: el celular con guiones, puntos, espacios o paréntesis se acepta y se guarda normalizado', function () {
    limpiarBD(); $pdo = getDB();
    $casos = ['987-654-321' => '987654321', '987.654.321' => '987654321', '(01) 987 6543' => '019876543', '+51 987-654-321' => '+51987654321'];
    $n = 0;
    foreach ($casos as $entrada => $guardado) {
        $n++;
        $c = fx_cliente($pdo, ['dni' => sprintf('4123456%d', $n), 'email' => "cel$n@x.pe", 'celular' => $entrada]);
        assertSame($guardado, $c['celular'], $entrada);
    }
    foreach (['98-76', 'abc987654321', '987654321x'] as $malo) {
        $r = clienteRegistrar($pdo, ['nombre' => 'X', 'dni' => '50000001', 'email' => 'malo@x.pe', 'celular' => $malo, 'password' => 'secreto1']);
        assertSame('Ingresa un número de celular válido.', $r['error'], $malo);
    }
});
