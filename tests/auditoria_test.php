<?php
// Auditoría del CRM: crmConciliacion (spec §7), crmPasivo y anonimizarCliente (spec §8).

function au_cargar(PDO $pdo, array $filas, string $huella, string $corte): array {
    $p = crmPrepararCarga(array_map(fn($f) => ['fila' => $f[0], 'codigo' => "C{$f[0]}", 'dni_raw' => $f[1], 'nombre' => $f[2], 'importe_raw' => $f[3]], $filas));
    assertSame([], $p['errores'], 'filas de prueba válidas');
    return crmAplicarCarga($pdo, $p['validas'], [
        'origen' => 'archivo', 'referencia' => "$huella.xlsx", 'sha256' => hash('sha256', $huella),
        'fecha_corte' => $corte, 'admin_id' => null, 'errores' => [], 'advertencias' => $p['advertencias'],
    ], false);
}
function au_registrar(PDO $pdo, string $nombre, string $apellidos, string $dni, string $email): int {
    $r = clienteRegistrar($pdo, ['nombre' => $nombre, 'apellidos' => $apellidos, 'dni' => $dni, 'email' => $email,
        'celular' => '999888777', 'password' => 'secreto1', 'direccion' => 'Av. Siempre Viva 123', 'distrito' => 'Iquitos']);
    assertTrue($r['ok'], 'registro: ' . ($r['error'] ?? ''));
    return (int) $r['cliente']['id'];
}
function au_crm(PDO $pdo, string $dni): array {
    $st = $pdo->prepare('SELECT * FROM crm_clientes WHERE dni = ?');
    $st->execute([$dni]);
    return $st->fetch() ?: [];
}
function au_valor(PDO $pdo, string $sql) {
    return $pdo->query($sql)->fetchColumn();
}
// Carga con dos DNI; el primero se registra y se valida (181 acreditados), el
// segundo queda sin cuenta (250 retenidos).
function au_escenario(PDO $pdo): array {
    $admin = crearAdmin('admin');
    au_cargar($pdo, [[2, '41234567', 'LOPEZ GARCIA OTILIA', '181.70'], [3, '42345678', 'RAMOS DIAZ JUAN', '250.50']], 'a1', '2026-10-29');
    $cliente = au_registrar($pdo, 'Otilia', 'Lopez Garcia', '41234567', 'otilia@x.pe');
    $crmId = (int) au_crm($pdo, '41234567')['id'];
    assertSame(181, crmValidar($pdo, $crmId, $admin, 'admin', 'DNI físico conforme'));
    return ['admin' => $admin, 'cliente' => $cliente, 'crm_id' => $crmId];
}
function au_okPorControl(array $conciliacion): array {
    return array_map(fn($c) => $c['ok'], $conciliacion);
}

test('Conciliación: tras carga, vínculo y validación los 4 controles están en verde', function () {
    limpiarBD(); $pdo = getDB();
    au_escenario($pdo);
    au_cargar($pdo, [[2, '41234567', 'LOPEZ GARCIA OTILIA', '300.00']], 'a2', '2026-11-30');   // acreditado al momento

    $c = crmConciliacion($pdo);
    assertSame(4, count($c));
    assertSame([true, true, true, true], au_okPorControl($c));
    foreach ($c as $control) {
        assertSame(['control', 'ok', 'diferencias'], array_slice(array_keys($control), 0, 3));
        assertTrue(is_string($control['control']) && $control['control'] !== '', 'nombre del control');
        assertSame([], $control['diferencias'], $control['control']);
    }
    // En el orden de la spec §7
    assertTrue(stripos($c[0]['control'], 'cliente') !== false, 'control 1: saldo por cliente');
    assertTrue(stripos($c[1]['control'], 'saldo_crm') !== false, 'control 2: tramos vs movimientos saldo_crm');
    assertTrue(stripos($c[2]['control'], 'carga') !== false, 'control 3: por carga');
    assertTrue(stripos($c[3]['control'], 'DNI') !== false, 'control 4: DNI y tramos únicos');
});

test('Conciliación: saldo de un cliente alterado a mano → control 1 en rojo y nombra al cliente', function () {
    limpiarBD(); $pdo = getDB();
    ['cliente' => $cliente] = au_escenario($pdo);
    $pdo->exec("UPDATE clientes SET puntos_saldo = puntos_saldo + 5 WHERE id = $cliente");

    $c = crmConciliacion($pdo);
    assertSame([false, true, true, true], au_okPorControl($c));
    assertSame(1, count($c[0]['diferencias']));
    $d = $c[0]['diferencias'][0];
    assertSame([$cliente, 186, 181, 5], [$d['cliente_id'], $d['saldo'], $d['suma_movimientos'], $d['diferencia']]);
    assertTrue(str_contains($d['cliente'], 'Otilia'), 'la diferencia nombra al cliente');
});

test('Conciliación: movimiento saldo_crm, puntos de carga y tramo duplicado alterados → controles 2, 3 y 4 en rojo', function () {
    limpiarBD(); $pdo = getDB();
    ['cliente' => $cliente, 'admin' => $admin] = au_escenario($pdo);

    // 2: el movimiento saldo_crm no cuadra con su tramo (el saldo del cliente sí sigue sus movimientos)
    $pdo->exec("UPDATE puntos_movimientos SET puntos = puntos + 3 WHERE tipo = 'saldo_crm'");
    $pdo->exec("UPDATE clientes SET puntos_saldo = puntos_saldo + 3 WHERE id = $cliente");
    $c = crmConciliacion($pdo);
    assertSame([true, false, true, true], au_okPorControl($c));
    $d = $c[1]['diferencias'][0];
    assertSame([181, 184], [$d['puntos_tramo'], $d['puntos_movimiento']]);

    // 3: puntos_generados de la carga distinto de la suma de sus tramos
    $pdo->exec('UPDATE crm_cargas SET puntos_generados = puntos_generados + 7');
    $c = crmConciliacion($pdo);
    assertSame([true, false, false, true], au_okPorControl($c));
    $d = $c[2]['diferencias'][0];
    assertSame([438, 431], [$d['puntos_generados'], $d['suma_tramos']]);

    // 4: un segundo movimiento apuntando al mismo tramo, y un DNI repetido con otro formato
    $saldoId = (int) au_valor($pdo, "SELECT id FROM crm_saldos WHERE estado = 'acreditado'");
    $pdo->prepare("INSERT INTO puntos_movimientos (cliente_id, tipo, puntos, nota, admin_id, crm_saldo_id) VALUES (?, 'ajuste_admin', 0, 'x', ?, ?)")
        ->execute([$cliente, $admin, $saldoId]);
    $pdo->prepare("INSERT INTO clientes (nombre, dni, email, password_hash) VALUES ('Copia', '41.234.567', 'copia@x.pe', 'x')")->execute();
    $c = crmConciliacion($pdo);
    assertSame(false, $c[3]['ok']);
    $tipos = array_column($c[3]['diferencias'], 'tipo');
    sort($tipos);
    assertSame(['dni_repetido', 'tramo_repetido'], $tipos);
});

test('Pasivo: retenidos y disponibles cuadran con los tramos; soles según la recompensa monto vigente', function () {
    limpiarBD(); $pdo = getDB();
    $pdo->exec('TRUNCATE puntos_recompensas RESTART IDENTITY CASCADE');
    ['cliente' => $cliente] = au_escenario($pdo);

    $p = crmPasivo($pdo);
    assertSame(['puntos_retenidos' => 250, 'puntos_disponibles' => 181, 'soles_por_punto' => null, 'soles_retenidos' => null, 'soles_disponibles' => null], $p);

    $ins = $pdo->prepare('INSERT INTO puntos_recompensas (nombre, tipo, valor, costo_puntos, activo) VALUES (?, ?, ?, ?, ?)');
    $ins->execute(['S/ 10 de descuento', 'monto', 10, 100, 't']);
    $ins->execute(['S/ 5 de descuento', 'monto', 5, 100, 't']);
    $ins->execute(['Inactiva más generosa', 'monto', 50, 100, 'f']);
    $ins->execute(['20% de descuento', 'porcentaje', 20, 10, 't']);
    $p = crmPasivo($pdo);
    assertSame(['puntos_retenidos' => 250, 'puntos_disponibles' => 181, 'soles_por_punto' => 0.1, 'soles_retenidos' => 25.0, 'soles_disponibles' => 18.1], $p);

    // Un canje descuenta lo disponible (los puntos de otro origen se consideran gastados primero)
    $pdo->exec("INSERT INTO puntos_movimientos (cliente_id, tipo, puntos, pedido_id, nota) VALUES ($cliente, 'ganado', 40, NULL, 'web')");
    $pdo->exec("INSERT INTO puntos_movimientos (cliente_id, tipo, puntos, nota) VALUES ($cliente, 'canjeado', -100, 'Canje')");
    $pdo->exec("UPDATE clientes SET puntos_saldo = puntos_saldo - 60 WHERE id = $cliente");
    $p = crmPasivo($pdo);
    assertSame([250, 121, 12.1], [$p['puntos_retenidos'], $p['puntos_disponibles'], $p['soles_disponibles']]);
});

test('Anonimizar: datos personales vacíos, cuenta inactiva, movimientos intactos y evento en la bitácora', function () {
    limpiarBD(); $pdo = getDB();
    ['cliente' => $cliente, 'admin' => $admin, 'crm_id' => $crmId] = au_escenario($pdo);
    $movsAntes = $pdo->query("SELECT * FROM puntos_movimientos WHERE cliente_id = $cliente ORDER BY id")->fetchAll();
    $tramosAntes = $pdo->query('SELECT * FROM crm_saldos ORDER BY id')->fetchAll();
    $hashAntes = au_valor($pdo, "SELECT password_hash FROM clientes WHERE id = $cliente");

    anonimizarCliente($pdo, $cliente, $admin);
    assertTrue(!$pdo->inTransaction(), 'sin transacción abierta');

    $c = $pdo->query("SELECT * FROM clientes WHERE id = $cliente")->fetch();
    assertSame(['Cliente anonimizado', '', '', '', '', '', "anonimizado-$cliente@invalid.local", false, 181],
        [$c['nombre'], $c['apellidos'], $c['celular'], $c['direccion'], $c['distrito'], $c['dni'], $c['email'], $c['activo'], $c['puntos_saldo']]);
    assertTrue($c['password_hash'] !== $hashAntes && !password_verify('secreto1', $c['password_hash']), 'contraseña reemplazada');
    assertSame($movsAntes, $pdo->query("SELECT * FROM puntos_movimientos WHERE cliente_id = $cliente ORDER BY id")->fetchAll());
    assertSame($tramosAntes, $pdo->query('SELECT * FROM crm_saldos ORDER BY id')->fetchAll(), 'crm_saldos sin tocar');

    // La fila del padrón se desvincula y pierde la validación (queda constancia en la nota)
    $crm = au_crm($pdo, '41234567');
    assertSame([null, 'sin_cuenta', null, null], [$crm['cliente_id'], $crm['estado'], $crm['validado_por'], $crm['validado_at']]);
    assertTrue(str_contains($crm['nota_validacion'], 'DNI físico conforme'), 'historial previo conservado');
    assertTrue(str_contains($crm['nota_validacion'], 'Cuenta anonimizada el '), 'línea de anonimización');

    $ev = $pdo->query("SELECT * FROM auditoria_eventos WHERE accion = 'cliente_anonimizar'")->fetchAll();
    assertSame(1, count($ev));
    assertSame([$admin, 'cliente', $cliente], [$ev[0]['admin_id'], $ev[0]['entidad'], $ev[0]['entidad_id']]);
    assertTrue(!str_contains($ev[0]['detalle'], '41234567') && !str_contains($ev[0]['detalle'], 'otilia'), 'la bitácora no guarda los datos borrados');
    $evCrm = $pdo->query("SELECT * FROM auditoria_eventos WHERE accion = 'crm_desvincular'")->fetchAll();
    assertSame(1, count($evCrm));
    assertSame([$admin, 'crm_cliente', $crmId], [$evCrm[0]['admin_id'], $evCrm[0]['entidad'], $evCrm[0]['entidad_id']]);
    $d = json_decode($evCrm[0]['detalle'], true);
    assertSame([$cliente, 'validado', $admin], [$d['cliente_anterior'], $d['estado_anterior'], $d['validado_por_anterior']]);

    assertSame([true, true, true, true], au_okPorControl(crmConciliacion($pdo)));
});

test('Anonimizar: un nuevo registro con el DNI anterior vincula sin validar y no cobra lo ya acreditado', function () {
    limpiarBD(); $pdo = getDB();
    ['cliente' => $viejo, 'admin' => $admin] = au_escenario($pdo);
    $tramosAntes = $pdo->query('SELECT id, estado, movimiento_id FROM crm_saldos ORDER BY id')->fetchAll();
    anonimizarCliente($pdo, $viejo, $admin);

    $nuevo = au_registrar($pdo, 'Otilia', 'Lopez Garcia', '41234567', 'otilia@x.pe');   // mismo correo: quedó libre
    assertSame('por_validar', crmEstadoCliente($pdo, $nuevo));
    assertSame(null, crmEstadoCliente($pdo, $viejo));
    assertSame(0, (int) au_valor($pdo, "SELECT puntos_saldo FROM clientes WHERE id = $nuevo"));
    assertSame($tramosAntes, $pdo->query('SELECT id, estado, movimiento_id FROM crm_saldos ORDER BY id')->fetchAll());

    $r = au_cargar($pdo, [[2, '41234567', 'LOPEZ GARCIA OTILIA', '300.00']], 'a2', '2026-11-30');
    assertSame([1, 0, 118], [$r['aumentos'], $r['acreditados_directo'], $r['puntos_generados']]);
    assertSame('retenido', au_valor($pdo, "SELECT estado FROM crm_saldos WHERE carga_id = {$r['carga_id']}"));
    assertSame([0, 181], [(int) au_valor($pdo, "SELECT puntos_saldo FROM clientes WHERE id = $nuevo"),
                          (int) au_valor($pdo, "SELECT puntos_saldo FROM clientes WHERE id = $viejo")]);
    assertSame([true, true, true, true], au_okPorControl(crmConciliacion($pdo)));

    // Con otro nombre, la cuenta nueva queda en revisión
    limpiarBD();
    ['cliente' => $viejo, 'admin' => $admin] = au_escenario($pdo);
    anonimizarCliente($pdo, $viejo, $admin);
    $otro = au_registrar($pdo, 'Carlos', 'Perez', '41234567', 'carlos@x.pe');
    assertSame('en_revision', crmEstadoCliente($pdo, $otro));
    assertSame(0, (int) au_valor($pdo, "SELECT puntos_saldo FROM clientes WHERE id = $otro"));
});

test('Anonimizar: cliente inexistente, ya anonimizado o usuario sin rol admin → excepción sin cambios', function () {
    limpiarBD(); $pdo = getDB();
    ['cliente' => $cliente, 'admin' => $admin] = au_escenario($pdo);
    $cajero = crearAdmin('cajero');

    assertThrows(fn() => anonimizarCliente($pdo, 999999, $admin), 'no encontrad');
    assertThrows(fn() => anonimizarCliente($pdo, $cliente, $cajero), 'permiso');
    assertTrue(!$pdo->inTransaction(), 'rollback tras el error');
    assertSame('41234567', au_valor($pdo, "SELECT dni FROM clientes WHERE id = $cliente"));
    assertSame('validado', au_crm($pdo, '41234567')['estado']);
    assertSame(0, (int) au_valor($pdo, "SELECT COUNT(*) FROM auditoria_eventos WHERE accion IN ('cliente_anonimizar', 'crm_desvincular')"));

    anonimizarCliente($pdo, $cliente, $admin);
    assertThrows(fn() => anonimizarCliente($pdo, $cliente, $admin), 'ya fue anonimizada');
    assertSame(1, (int) au_valor($pdo, "SELECT COUNT(*) FROM auditoria_eventos WHERE accion = 'cliente_anonimizar'"));
});
