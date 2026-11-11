<?php
// Validación en caja de clientes del CRM: crmValidar / crmRechazar / crmReabrir (spec §6.2).

function vc_cargar(PDO $pdo, array $filas, string $huella, string $corte): array {
    $p = crmPrepararCarga(array_map(fn($f) => ['fila' => $f[0], 'codigo' => "C{$f[0]}", 'dni_raw' => $f[1], 'nombre' => $f[2], 'importe_raw' => $f[3]], $filas));
    assertSame([], $p['errores'], 'filas de prueba válidas');
    return crmAplicarCarga($pdo, $p['validas'], [
        'origen' => 'archivo', 'referencia' => "$huella.xlsx", 'sha256' => hash('sha256', $huella),
        'fecha_corte' => $corte, 'admin_id' => null, 'errores' => [], 'advertencias' => $p['advertencias'],
    ], false);
}
function vc_registrar(PDO $pdo, string $nombre, string $apellidos, string $dni, string $email): int {
    $r = clienteRegistrar($pdo, ['nombre' => $nombre, 'apellidos' => $apellidos, 'dni' => $dni, 'email' => $email,
        'celular' => '999888777', 'password' => 'secreto1']);
    assertTrue($r['ok'], 'registro: ' . ($r['error'] ?? ''));
    return (int) $r['cliente']['id'];
}
function vc_crm(PDO $pdo, string $dni): array {
    $st = $pdo->prepare('SELECT * FROM crm_clientes WHERE dni = ?');
    $st->execute([$dni]);
    return $st->fetch() ?: [];
}
function vc_puntos(PDO $pdo, int $clienteId): int {
    return (int) $pdo->query("SELECT puntos_saldo FROM clientes WHERE id = $clienteId")->fetchColumn();
}
function vc_cuenta(PDO $pdo, string $sql): int {
    return (int) $pdo->query($sql)->fetchColumn();
}
// Padrón con DNI 41234567 (181.70) y cuenta web con nombre que coincide → por_validar.
function vc_porValidar(PDO $pdo): array {
    vc_cargar($pdo, [[2, '41234567', 'LOPEZ GARCIA OTILIA', '181.70']], 'v1', '2026-10-29');
    $cliente = vc_registrar($pdo, 'Otilia', 'Lopez Garcia', '41234567', 'otilia@x.pe');
    $crm = vc_crm($pdo, '41234567');
    assertSame('por_validar', $crm['estado']);
    return [(int) $crm['id'], $cliente];
}
// Mismo DNI pero cuenta con otro nombre → en_revision.
function vc_enRevision(PDO $pdo): array {
    vc_cargar($pdo, [[2, '41234567', 'LOPEZ GARCIA OTILIA', '181.70']], 'v1', '2026-10-29');
    $cliente = vc_registrar($pdo, 'Carlos', 'Perez', '41234567', 'carlos@x.pe');
    $crm = vc_crm($pdo, '41234567');
    assertSame('en_revision', $crm['estado']);
    return [(int) $crm['id'], $cliente];
}

test('Validación: cajero valida por_validar → acredita todos los tramos retenidos', function () {
    limpiarBD(); $pdo = getDB();
    $cajero = crearAdmin('cajero');
    [$crmId, $cliente] = vc_porValidar($pdo);
    vc_cargar($pdo, [[2, '41234567', 'LOPEZ GARCIA OTILIA', '300.00']], 'v2', '2026-11-30');   // segundo tramo: 118
    assertSame(2, vc_cuenta($pdo, "SELECT COUNT(*) FROM crm_saldos WHERE estado = 'retenido'"));

    $puntos = crmValidar($pdo, $crmId, $cajero, 'cajero', 'DNI físico conforme');
    assertSame(299, $puntos);
    assertSame(299, vc_puntos($pdo, $cliente));
    assertTrue(!$pdo->inTransaction(), 'sin transacción abierta');

    $c = vc_crm($pdo, '41234567');
    assertSame(['validado', $cajero], [$c['estado'], $c['validado_por']]);
    assertTrue($c['validado_at'] !== null, 'validado_at');
    assertTrue(str_contains($c['nota_validacion'], 'DNI físico conforme'), 'nota guardada');

    $tramos = $pdo->query('SELECT id, estado, movimiento_id FROM crm_saldos ORDER BY id')->fetchAll();
    $movs = $pdo->query("SELECT id, cliente_id, puntos, admin_id, crm_saldo_id FROM puntos_movimientos WHERE tipo = 'saldo_crm' ORDER BY crm_saldo_id")->fetchAll();
    assertSame(2, count($movs));
    foreach ($tramos as $i => $t) {
        assertSame('acreditado', $t['estado']);
        assertSame([$t['id'], $t['movimiento_id'], $cliente, $cajero],
            [$movs[$i]['crm_saldo_id'], $movs[$i]['id'], $movs[$i]['cliente_id'], $movs[$i]['admin_id']]);
    }
    assertSame([181, 118], array_map(fn($m) => (int) $m['puntos'], $movs));

    $ev = $pdo->query("SELECT * FROM auditoria_eventos WHERE accion = 'crm_validar'")->fetchAll();
    assertSame(1, count($ev));
    assertSame([$cajero, 'crm_cliente', $crmId], [$ev[0]['admin_id'], $ev[0]['entidad'], $ev[0]['entidad_id']]);
    $d = json_decode($ev[0]['detalle'], true);
    assertSame([$cliente, 'cajero', 'por_validar', 2, 299, 'DNI físico conforme'],
        [$d['cliente_id'], $d['rol'], $d['estado_anterior'], $d['tramos'], $d['puntos'], $d['nota']]);

    // Ya validado: una carga posterior se acredita al momento
    vc_cargar($pdo, [[2, '41234567', 'LOPEZ GARCIA OTILIA', '310.00']], 'v3', '2026-12-31');
    assertSame(309, vc_puntos($pdo, $cliente));
});

test('Validación: cajero no puede validar en_revision; el admin sí', function () {
    limpiarBD(); $pdo = getDB();
    $cajero = crearAdmin('cajero');
    $admin = crearAdmin('admin');
    [$crmId, $cliente] = vc_enRevision($pdo);

    assertThrows(fn() => crmValidar($pdo, $crmId, $cajero, 'cajero'), 'solo un administrador');
    assertTrue(!$pdo->inTransaction(), 'rollback tras el error');
    assertSame('en_revision', vc_crm($pdo, '41234567')['estado']);
    assertSame(0, vc_puntos($pdo, $cliente));
    assertSame(0, vc_cuenta($pdo, "SELECT COUNT(*) FROM puntos_movimientos"));
    assertSame(0, vc_cuenta($pdo, "SELECT COUNT(*) FROM auditoria_eventos WHERE accion = 'crm_validar'"));

    assertSame(181, crmValidar($pdo, $crmId, $admin, 'admin', 'Revisado: apellido de casada'));
    assertSame(['validado', $admin], [vc_crm($pdo, '41234567')['estado'], vc_crm($pdo, '41234567')['validado_por']]);
    assertSame(181, vc_puntos($pdo, $cliente));
    $d = json_decode($pdo->query("SELECT detalle FROM auditoria_eventos WHERE accion = 'crm_validar'")->fetchColumn(), true);
    assertSame(['admin', 'en_revision'], [$d['rol'], $d['estado_anterior']]);
});

test('Validación: validar dos veces → la segunda lanza y no duplica puntos', function () {
    limpiarBD(); $pdo = getDB();
    $cajero = crearAdmin('cajero');
    $admin = crearAdmin('admin');
    [$crmId, $cliente] = vc_porValidar($pdo);

    assertSame(181, crmValidar($pdo, $crmId, $cajero, 'cajero'));
    assertThrows(fn() => crmValidar($pdo, $crmId, $cajero, 'cajero'), 'ya fue validado');
    assertThrows(fn() => crmValidar($pdo, $crmId, $admin, 'admin'), 'ya fue validado');
    assertSame(181, vc_puntos($pdo, $cliente));
    assertSame(1, vc_cuenta($pdo, "SELECT COUNT(*) FROM puntos_movimientos WHERE tipo = 'saldo_crm'"));
    assertSame(1, vc_cuenta($pdo, "SELECT COUNT(*) FROM auditoria_eventos WHERE accion = 'crm_validar'"));
});

test('Validación: sin cuenta, rechazado, inexistente o rol que no corresponde → excepción', function () {
    limpiarBD(); $pdo = getDB();
    $cajero = crearAdmin('cajero');
    $admin = crearAdmin('admin');
    vc_cargar($pdo, [[2, '41234567', 'LOPEZ GARCIA OTILIA', '181.70'], [3, '42345678', 'RAMOS QUISPE JUANA', '90']], 'v1', '2026-10-29');
    $sinCuenta = (int) vc_crm($pdo, '42345678')['id'];
    assertThrows(fn() => crmValidar($pdo, $sinCuenta, $admin, 'admin'), 'registrarse');
    assertThrows(fn() => crmValidar($pdo, 999999, $admin, 'admin'), 'no encontrado');

    vc_registrar($pdo, 'Otilia', 'Lopez Garcia', '41234567', 'otilia@x.pe');
    $crmId = (int) vc_crm($pdo, '41234567')['id'];
    // El rol declarado debe ser el del usuario
    assertThrows(fn() => crmValidar($pdo, $crmId, $cajero, 'admin'), 'permiso');
    assertThrows(fn() => crmValidar($pdo, $crmId, $admin, 'gerente'), 'permiso');

    crmRechazar($pdo, $crmId, $admin, 'admin', 'No trajo DNI');
    assertThrows(fn() => crmValidar($pdo, $crmId, $admin, 'admin'), 'reabrir');
    assertThrows(fn() => crmValidar($pdo, $crmId, $cajero, 'cajero'), 'reabrir');
    assertSame(0, vc_cuenta($pdo, 'SELECT COUNT(*) FROM puntos_movimientos'));
    assertTrue(!$pdo->inTransaction(), 'sin transacción abierta');
});

test('Validación: la cuenta vinculada ya no conserva el DNI (anonimizada) → no se acredita', function () {
    limpiarBD(); $pdo = getDB();
    $cajero = crearAdmin('cajero');
    [$crmId, $cliente] = vc_porValidar($pdo);
    $pdo->prepare("UPDATE clientes SET dni = '', activo = FALSE WHERE id = ?")->execute([$cliente]);

    assertThrows(fn() => crmValidar($pdo, $crmId, $cajero, 'cajero'), 'ya no tiene este DNI');
    assertSame('por_validar', vc_crm($pdo, '41234567')['estado']);
    assertSame(0, vc_puntos($pdo, $cliente));
    assertSame('retenido', $pdo->query('SELECT estado FROM crm_saldos')->fetchColumn());
});

test('Validación concurrente (Review Focus 3): B espera el bloqueo de A, falla; tras A, B ve validado', function () {
    limpiarBD(); $pdo = getDB();
    $cajeroA = crearAdmin('cajero');
    $cajeroB = crearAdmin('cajero');
    [$crmId, $cliente] = vc_porValidar($pdo);
    vc_cargar($pdo, [[2, '41234567', 'LOPEZ GARCIA OTILIA', '300.00']], 'v2', '2026-11-30');
    $tramos = vc_cuenta($pdo, 'SELECT COUNT(*) FROM crm_saldos');
    assertSame(2, $tramos);

    $b = new PDO('pgsql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=selvadigital_test',
        getenv('DB_USER'), getenv('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    assertSame('selvadigital_test', $b->query('SELECT current_database()')->fetchColumn());
    $b->exec("SET lock_timeout = '1s'");

    try {
        // A: caja 1 tiene la fila bloqueada (validación en curso)
        $pdo->beginTransaction();
        $pdo->prepare('SELECT id FROM crm_clientes WHERE id = ? FOR UPDATE')->execute([$crmId]);

        // B: caja 2 intenta validar a la misma persona → espera el bloqueo y vence (55P03)
        assertThrows(fn() => crmValidar($b, $crmId, $cajeroB, 'cajero'), '55P03');
        assertTrue(!$b->inTransaction(), 'B hizo rollback');

        // A termina su validación dentro de la misma transacción y confirma
        assertSame(299, crmValidar($pdo, $crmId, $cajeroA, 'cajero'));
        assertTrue($pdo->inTransaction(), 'crmValidar no confirma una transacción ajena');
        $pdo->commit();

        // B reintenta: ya está validado
        assertThrows(fn() => crmValidar($b, $crmId, $cajeroB, 'cajero'), 'ya fue validado');
        assertTrue(!$b->inTransaction(), 'B sin transacción abierta');
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($b->inTransaction()) $b->rollBack();
        $b = null;
    }

    assertSame($tramos, vc_cuenta($pdo, "SELECT COUNT(*) FROM puntos_movimientos WHERE tipo = 'saldo_crm'"));
    assertSame(299, vc_puntos($pdo, $cliente));
    $ev = $pdo->query("SELECT admin_id FROM auditoria_eventos WHERE accion = 'crm_validar'")->fetchAll(PDO::FETCH_COLUMN);
    assertSame([$cajeroA], array_map('intval', $ev));
});

test('Rechazo: nota obligatoria; cajero solo desde por_validar; tramos siguen retenidos', function () {
    limpiarBD(); $pdo = getDB();
    $cajero = crearAdmin('cajero');
    [$crmId, $cliente] = vc_porValidar($pdo);

    assertThrows(fn() => crmRechazar($pdo, $crmId, $cajero, 'cajero', ''), 'motivo');
    assertThrows(fn() => crmRechazar($pdo, $crmId, $cajero, 'cajero', "   \n "), 'motivo');
    assertSame('por_validar', vc_crm($pdo, '41234567')['estado']);

    crmRechazar($pdo, $crmId, $cajero, 'cajero', 'El DNI físico es de otra persona');
    $c = vc_crm($pdo, '41234567');
    assertSame(['rechazado', $cliente], [$c['estado'], $c['cliente_id']]);
    assertTrue(str_contains($c['nota_validacion'], 'El DNI físico es de otra persona'), 'nota guardada');
    assertSame('retenido', $pdo->query('SELECT estado FROM crm_saldos')->fetchColumn());
    assertSame(0, vc_puntos($pdo, $cliente));
    $ev = $pdo->query("SELECT * FROM auditoria_eventos WHERE accion = 'crm_rechazar'")->fetchAll();
    assertSame(1, count($ev));
    $d = json_decode($ev[0]['detalle'], true);
    assertSame([$cajero, $crmId, 'cajero', 'por_validar', 'El DNI físico es de otra persona'],
        [$ev[0]['admin_id'], $ev[0]['entidad_id'], $d['rol'], $d['estado_anterior'], $d['nota']]);

    // Ya rechazado: no se rechaza de nuevo
    assertThrows(fn() => crmRechazar($pdo, $crmId, $cajero, 'cajero', 'otra vez'), 'rechazado');
});

test('Rechazo: cajero no puede rechazar en_revision; el admin sí', function () {
    limpiarBD(); $pdo = getDB();
    $cajero = crearAdmin('cajero');
    $admin = crearAdmin('admin');
    [$crmId] = vc_enRevision($pdo);

    assertThrows(fn() => crmRechazar($pdo, $crmId, $cajero, 'cajero', 'No coincide'), 'solo un administrador');
    assertSame('en_revision', vc_crm($pdo, '41234567')['estado']);
    crmRechazar($pdo, $crmId, $admin, 'admin', 'No coincide el nombre');
    assertSame('rechazado', vc_crm($pdo, '41234567')['estado']);
});

test('Reabrir: solo admin, solo rechazado → en_revision, con nota; luego el admin valida', function () {
    limpiarBD(); $pdo = getDB();
    $cajero = crearAdmin('cajero');
    $admin = crearAdmin('admin');
    [$crmId, $cliente] = vc_porValidar($pdo);

    assertThrows(fn() => crmReabrir($pdo, $crmId, $admin, 'Revisar'), 'rechazado');     // aún por_validar
    crmRechazar($pdo, $crmId, $cajero, 'cajero', 'No trajo DNI');

    assertThrows(fn() => crmReabrir($pdo, $crmId, $cajero, 'Revisar'), 'permiso');
    assertThrows(fn() => crmReabrir($pdo, $crmId, $admin, ' '), 'motivo');
    assertSame('rechazado', vc_crm($pdo, '41234567')['estado']);

    crmReabrir($pdo, $crmId, $admin, 'Volvió con su DNI');
    $c = vc_crm($pdo, '41234567');
    assertSame('en_revision', $c['estado']);
    assertTrue(str_contains($c['nota_validacion'], 'No trajo DNI') && str_contains($c['nota_validacion'], 'Volvió con su DNI'), 'historial de notas');
    $ev = $pdo->query("SELECT * FROM auditoria_eventos WHERE accion = 'crm_reabrir'")->fetchAll();
    assertSame(1, count($ev));
    assertSame([$admin, $crmId, 'Volvió con su DNI'], [$ev[0]['admin_id'], $ev[0]['entidad_id'], json_decode($ev[0]['detalle'], true)['nota']]);

    // en_revision: el cajero ya no puede; el admin valida
    assertThrows(fn() => crmValidar($pdo, $crmId, $cajero, 'cajero'), 'solo un administrador');
    assertSame(181, crmValidar($pdo, $crmId, $admin, 'admin'));
    assertSame(181, vc_puntos($pdo, $cliente));
    assertThrows(fn() => crmReabrir($pdo, $crmId, $admin, 'otra'), 'rechazado');
});
