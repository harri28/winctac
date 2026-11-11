<?php
// Vinculación del padrón CRM con la cuenta web por DNI (registro, completar DNI y carga).

function cv_fila(int $n, string $dni, string $nombre, string $importe): array {
    return ['fila' => $n, 'codigo' => "C$n", 'dni_raw' => $dni, 'nombre' => $nombre, 'importe_raw' => $importe];
}
// Aplica una carga real con las filas dadas.
function cv_cargar(PDO $pdo, array $filas, string $huella, string $corte = '2026-10-29'): array {
    $p = crmPrepararCarga($filas);
    assertSame([], $p['errores'], 'filas de prueba válidas');
    return crmAplicarCarga($pdo, $p['validas'], [
        'origen' => 'archivo', 'referencia' => "$huella.xlsx", 'sha256' => hash('sha256', $huella),
        'fecha_corte' => $corte, 'admin_id' => null, 'errores' => [], 'advertencias' => $p['advertencias'],
    ], false);
}
function cv_registrar(PDO $pdo, string $nombre, string $apellidos, string $dni, string $email): int {
    $r = clienteRegistrar($pdo, ['nombre' => $nombre, 'apellidos' => $apellidos, 'dni' => $dni, 'email' => $email,
        'celular' => '999888777', 'password' => 'secreto1']);
    assertTrue($r['ok'], 'registro: ' . ($r['error'] ?? ''));
    return (int) $r['cliente']['id'];
}
function cv_crm(PDO $pdo, string $dni): array {
    $st = $pdo->prepare('SELECT * FROM crm_clientes WHERE dni = ?');
    $st->execute([$dni]);
    return $st->fetch() ?: [];
}
function cv_puntos(PDO $pdo, int $clienteId): int {
    return (int) $pdo->query("SELECT puntos_saldo FROM clientes WHERE id = $clienteId")->fetchColumn();
}

test('Vínculo: registro con DNI del padrón y nombre que coincide → por_validar, sin puntos', function () {
    limpiarBD(); $pdo = getDB();
    cv_cargar($pdo, [cv_fila(2, '41234567', 'LOPEZ GARCIA OTILIA', '181.70')], 'v1');
    $id = cv_registrar($pdo, 'Otilia', 'López García', '41234567', 'otilia@x.pe');

    assertSame('por_validar', crmEstadoCliente($pdo, $id));
    $c = cv_crm($pdo, '41234567');
    assertSame([$id, 'por_validar', 100], [$c['cliente_id'], $c['estado'], $c['coincidencia_nombre']]);
    assertSame(0, cv_puntos($pdo, $id));
    assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM puntos_movimientos')->fetchColumn());
    assertSame('retenido', $pdo->query('SELECT estado FROM crm_saldos')->fetchColumn());
    assertSame('Tienes compras registradas en nuestra tienda. Acércate con tu DNI para activarlas.', crmMensajeCliente($pdo, $id));

    $ev = $pdo->query("SELECT * FROM auditoria_eventos WHERE accion = 'crm_vinculo'")->fetchAll();
    assertSame(1, count($ev));
    assertSame([(int) $c['id'], null], [$ev[0]['entidad_id'], $ev[0]['admin_id']]);

    // Volver a vincular la misma cuenta no cambia nada
    assertSame('por_validar', crmVincularCliente($pdo, $id, '41234567', 'Otilia López García'));
    assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM auditoria_eventos WHERE accion = 'crm_vinculo'")->fetchColumn());
});

test('Vínculo: nombre distinto → en_revision', function () {
    limpiarBD(); $pdo = getDB();
    cv_cargar($pdo, [cv_fila(2, '41234567', 'LOPEZ GARCIA OTILIA', '181.70')], 'v1');
    $id = cv_registrar($pdo, 'Carlos', 'Pérez', '41234567', 'carlos@x.pe');

    assertSame('en_revision', crmEstadoCliente($pdo, $id));
    $c = cv_crm($pdo, '41234567');
    assertSame([$id, 'en_revision', 0], [$c['cliente_id'], $c['estado'], $c['coincidencia_nombre']]);
    assertSame(0, cv_puntos($pdo, $id));
    assertSame('Tienes compras registradas en nuestra tienda. Acércate con tu DNI para activarlas.', crmMensajeCliente($pdo, $id));
});

test('Vínculo: DNI que no está en el padrón → null, sin cambios', function () {
    limpiarBD(); $pdo = getDB();
    cv_cargar($pdo, [cv_fila(2, '41234567', 'LOPEZ GARCIA OTILIA', '181.70')], 'v1');
    $antes = cv_crm($pdo, '41234567');
    $id = cv_registrar($pdo, 'Ana', 'Rojas', '42345678', 'ana@x.pe');

    assertSame(null, crmVincularCliente($pdo, $id, '42345678', 'Ana Rojas'));
    assertSame(null, crmEstadoCliente($pdo, $id));
    assertSame(null, crmMensajeCliente($pdo, $id));
    assertSame($antes, cv_crm($pdo, '41234567'));
    assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM auditoria_eventos WHERE accion = 'crm_vinculo'")->fetchColumn());
});

test('Vínculo: carné de extranjería del padrón con DNI escrito "ce-001234567" → por_validar', function () {
    limpiarBD(); $pdo = getDB();
    cv_cargar($pdo, [cv_fila(2, 'CE001234567', 'SILVA MARIA ELENA', '50')], 'v1');
    $id = cv_registrar($pdo, 'María Elena', 'Silva', 'ce-001234567', 'maria@x.pe');

    assertSame('por_validar', crmEstadoCliente($pdo, $id));
    assertSame($id, cv_crm($pdo, 'CE001234567')['cliente_id']);
});

test('Vínculo: completar DNI en Mis puntos también vincula', function () {
    limpiarBD(); $pdo = getDB();
    cv_cargar($pdo, [cv_fila(2, '41234567', 'LOPEZ GARCIA OTILIA', '181.70')], 'v1');
    $id = (int) $pdo->query("INSERT INTO clientes (nombre, apellidos, dni, email, celular, password_hash)
        VALUES ('Otilia', 'Lopez Garcia', '', 'otilia@x.pe', '999888777', 'x') RETURNING id")->fetchColumn();
    assertSame(null, crmEstadoCliente($pdo, $id));

    $r = clienteAsignarDni($pdo, $id, '41234567');
    assertTrue($r['ok'], 'asignar DNI');
    assertSame('por_validar', crmEstadoCliente($pdo, $id));
    assertSame(0, cv_puntos($pdo, $id));
});

test('Vínculo: DNI validado de una cuenta anonimizada → la nueva cuenta se vincula sin recibir lo acreditado', function () {
    limpiarBD(); $pdo = getDB();
    $adminId = crearAdmin();
    cv_cargar($pdo, [cv_fila(2, '41234567', 'LOPEZ GARCIA OTILIA', '181.70')], 'v1');
    $viejo = cv_registrar($pdo, 'Otilia', 'Lopez Garcia', '41234567', 'otilia@x.pe');
    $crm = cv_crm($pdo, '41234567');

    // Validación (Task 7 la expone en caja): se acreditan los tramos retenidos
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE crm_clientes SET estado = 'validado', validado_por = ?, validado_at = NOW() WHERE id = ?")->execute([$adminId, $crm['id']]);
        foreach ($pdo->query("SELECT id FROM crm_saldos WHERE estado = 'retenido'")->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            crmAcreditarTramo($pdo, (int) $sid, $viejo, $adminId);
        }
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
    assertSame(181, cv_puntos($pdo, $viejo));
    $tramosAntes = $pdo->query('SELECT id, estado, movimiento_id FROM crm_saldos ORDER BY id')->fetchAll();

    // Anonimización simulada (anonimizarCliente() llega en Task 8)
    $pdo->prepare("UPDATE clientes SET dni = '', activo = FALSE WHERE id = ?")->execute([$viejo]);

    $nuevo = cv_registrar($pdo, 'Otilia', 'Lopez Garcia', '41234567', 'otilia2@x.pe');
    assertSame('validado', crmEstadoCliente($pdo, $nuevo));
    assertSame(null, crmEstadoCliente($pdo, $viejo));
    assertSame(null, crmMensajeCliente($pdo, $nuevo));     // ya validado: sin aviso
    $c = cv_crm($pdo, '41234567');
    assertSame([$nuevo, 'validado', $adminId], [$c['cliente_id'], $c['estado'], $c['validado_por']]);
    assertSame(0, cv_puntos($pdo, $nuevo));
    assertSame($tramosAntes, $pdo->query('SELECT id, estado, movimiento_id FROM crm_saldos ORDER BY id')->fetchAll());
    assertSame([$viejo], array_map('intval', $pdo->query("SELECT cliente_id FROM puntos_movimientos WHERE tipo = 'saldo_crm'")->fetchAll(PDO::FETCH_COLUMN)));
    assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM puntos_movimientos WHERE cliente_id = $nuevo")->fetchColumn());
});

test('Vínculo: la cuenta ya existía antes de la carga → la carga la vincula sin acreditar', function () {
    limpiarBD(); $pdo = getDB();
    $coincide = cv_registrar($pdo, 'Otilia', 'Lopez Garcia', '41234567', 'otilia@x.pe');
    $distinto = cv_registrar($pdo, 'Carlos', 'Perez', '42345678', 'carlos@x.pe');
    $filas = [
        cv_fila(2, '41234567', 'LOPEZ GARCIA OTILIA', '181.70'),
        cv_fila(3, '42345678', 'RAMOS QUISPE JUANA', '90'),
        cv_fila(4, '43456789', 'SIN CUENTA WEB', '10'),
    ];

    // La vista previa calcula el vínculo pero no lo guarda
    $p = crmPrepararCarga($filas);
    $sim = crmAplicarCarga($pdo, $p['validas'], ['origen' => 'archivo', 'referencia' => 'v1.xlsx', 'sha256' => hash('sha256', 'v1'),
        'fecha_corte' => '2026-10-29', 'admin_id' => null, 'errores' => [], 'advertencias' => []], true);
    assertSame(2, $sim['vinculados']);
    assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM crm_clientes')->fetchColumn());

    $r = cv_cargar($pdo, $filas, 'v1');
    assertSame([3, 2], [$r['nuevos'], $r['vinculados']]);
    assertSame('por_validar', crmEstadoCliente($pdo, $coincide));
    assertSame('en_revision', crmEstadoCliente($pdo, $distinto));
    assertSame([$coincide, 100], [cv_crm($pdo, '41234567')['cliente_id'], cv_crm($pdo, '41234567')['coincidencia_nombre']]);
    assertSame(['sin_cuenta', null], [cv_crm($pdo, '43456789')['estado'], cv_crm($pdo, '43456789')['cliente_id']]);
    assertSame([0, 0], [cv_puntos($pdo, $coincide), cv_puntos($pdo, $distinto)]);
    assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM puntos_movimientos')->fetchColumn());
    assertSame(3, (int) $pdo->query("SELECT COUNT(*) FROM crm_saldos WHERE estado = 'retenido'")->fetchColumn());
    assertSame(0, $r['acreditados_directo']);
});

test('Vínculo: una fila ya vinculada a otra cuenta no se reasigna', function () {
    limpiarBD(); $pdo = getDB();
    cv_cargar($pdo, [cv_fila(2, '41234567', 'LOPEZ GARCIA OTILIA', '181.70')], 'v1');
    $a = cv_registrar($pdo, 'Otilia', 'Lopez Garcia', '41234567', 'otilia@x.pe');
    $b = (int) $pdo->query("INSERT INTO clientes (nombre, apellidos, dni, email, celular, password_hash)
        VALUES ('Otro', 'Cliente', '', 'otro@x.pe', '999888777', 'x') RETURNING id")->fetchColumn();
    assertSame(null, crmVincularCliente($pdo, $b, '41234567', 'Otro Cliente'));
    assertSame([$a, 'por_validar'], [cv_crm($pdo, '41234567')['cliente_id'], cv_crm($pdo, '41234567')['estado']]);
});
