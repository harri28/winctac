<?php
// Motor de cargas del CRM: mapeo de archivo, preparación y aplicación por instantáneas.

function fila(int $n, string $codigo, string $dni, string $nombre, string $importe): array {
    return ['fila' => $n, 'codigo' => $codigo, 'dni_raw' => $dni, 'nombre' => $nombre, 'importe_raw' => $importe];
}
function meta(string $huella, string $corte, array $extra = []): array {
    return array_merge([
        'origen' => 'archivo', 'referencia' => "$huella.xlsx", 'sha256' => hash('sha256', $huella),
        'fecha_corte' => $corte, 'admin_id' => null, 'errores' => [], 'advertencias' => [],
    ], $extra);
}
function contar(PDO $pdo, string $tabla): int {
    return (int) $pdo->query("SELECT COUNT(*) FROM $tabla")->fetchColumn();
}

test('Primera carga: tramos retenidos por el importe completo', function () {
    limpiarBD(); $pdo = getDB();
    $pdo->exec("UPDATE config SET fuente_compras_tienda = 'manual' WHERE id = 1");
    $adminId = crearAdmin();
    $p = crmPrepararCarga([fila(2, 'C1', '1234567', 'ACOSTA MUÑOZ RUBEN', '1237.40'), fila(3, 'C2', '41234567', 'OTILIA LOPEZ', '181.70')]);
    assertSame(1, count($p['advertencias']));                        // DNI completado
    assertSame([], $p['errores']);
    $r = crmAplicarCarga($pdo, $p['validas'], meta('h1', '2026-10-29', ['admin_id' => $adminId, 'advertencias' => $p['advertencias']]), false);
    assertSame([2, 1418], [$r['nuevos'], $r['puntos_generados']]);  // 1237 + 181
    assertSame([0, 0, 0, 0], [$r['aumentos'], $r['sin_cambios'], $r['disminuciones'], $r['acreditados_directo']]);
    assertSame(1419.1, $r['importe_total']);
    assertTrue(is_int($r['carga_id']) && $r['carga_id'] > 0, 'carga_id');
    assertSame('retenido', $pdo->query("SELECT estado FROM crm_saldos WHERE puntos = 1237")->fetchColumn());
    assertSame('crm', $pdo->query('SELECT fuente_compras_tienda FROM config WHERE id = 1')->fetchColumn());

    $c = $pdo->query("SELECT * FROM crm_clientes WHERE dni = '01234567'")->fetch();
    assertSame(['C1', 'ACOSTA MUÑOZ RUBEN', '1237.40', 'sin_cuenta', $r['carga_id'], null],
        [$c['crm_codigo'], $c['nombre_crm'], $c['importe_acumulado'], $c['estado'], $c['ultima_carga_id'], $c['cliente_id']]);
    assertSame('1237.40', $pdo->query("SELECT importe_delta FROM crm_saldos WHERE puntos = 1237")->fetchColumn());

    $carga = $pdo->query('SELECT * FROM crm_cargas')->fetch();
    assertSame([1, 'archivo', 'h1.xlsx', hash('sha256', 'h1'), '2026-10-29', '1.00', 2, 2, '1419.10', 1418, $adminId],
        [(int) $carga['tienda_id'], $carga['origen'], $carga['referencia'], $carga['sha256'], $carga['fecha_corte'], $carga['puntos_por_sol'],
         $carga['filas_leidas'], $carga['nuevos'], $carga['importe_total'], $carga['puntos_generados'], $carga['admin_id']]);
    assertSame(1, count(json_decode($carga['detalle'], true)['advertencias']));

    $ev = $pdo->query("SELECT * FROM auditoria_eventos WHERE accion = 'crm_carga'")->fetchAll();
    assertSame(1, count($ev));
    assertSame([$adminId, 'crm_carga', $r['carga_id']], [$ev[0]['admin_id'], $ev[0]['entidad'], $ev[0]['entidad_id']]);
    assertSame(0, contar($pdo, 'puntos_movimientos'));               // nada acreditado aún
});

test('Mismo archivo otra vez: rechazado', function () {
    limpiarBD(); $pdo = getDB();
    $p = crmPrepararCarga([fila(2, 'C1', '41234567', 'OTILIA LOPEZ', '181.70')]);
    crmAplicarCarga($pdo, $p['validas'], meta('h1', '2026-10-29'), false);
    assertThrows(fn() => crmAplicarCarga($pdo, $p['validas'], meta('h1', '2026-11-30'), false), 'ya se cargó');
    assertThrows(fn() => crmAplicarCarga($pdo, $p['validas'], meta('h1', '2026-11-30'), true), 'ya se cargó');
    assertSame(1, contar($pdo, 'crm_cargas'));
    assertSame(1, contar($pdo, 'crm_saldos'));
});

test('Corte igual o anterior: rechazado', function () {
    limpiarBD(); $pdo = getDB();
    $p = crmPrepararCarga([fila(2, 'C1', '41234567', 'OTILIA LOPEZ', '181.70')]);
    crmAplicarCarga($pdo, $p['validas'], meta('h1', '2026-10-29'), false);
    assertThrows(fn() => crmAplicarCarga($pdo, $p['validas'], meta('h2', '2026-10-29'), false), 'posterior');
    assertThrows(fn() => crmAplicarCarga($pdo, $p['validas'], meta('h3', '2026-10-01'), false), 'posterior');
    assertThrows(fn() => crmAplicarCarga($pdo, $p['validas'], meta('h4', '29/10/2026'), false), 'fecha de corte');
    assertSame(1, contar($pdo, 'crm_cargas'));
});

test('Importe mayor: tramo solo por la diferencia', function () {
    limpiarBD(); $pdo = getDB();
    $p1 = crmPrepararCarga([fila(2, 'C1', '1234567', 'ACOSTA MUÑOZ RUBEN', '1237.40'), fila(3, 'C2', '41234567', 'OTILIA LOPEZ', '181.70')]);
    crmAplicarCarga($pdo, $p1['validas'], meta('h1', '2026-10-29'), false);
    $p2 = crmPrepararCarga([fila(2, 'C1', '01234567', 'ACOSTA MUÑOZ RUBEN', '1300.00'), fila(3, 'C2', '41234567', 'OTILIA LOPEZ', '181.70')]);
    $r = crmAplicarCarga($pdo, $p2['validas'], meta('h2', '2026-11-30'), false);
    assertSame([0, 1, 1, 0, 62], [$r['nuevos'], $r['aumentos'], $r['sin_cambios'], $r['disminuciones'], $r['puntos_generados']]);
    $t = $pdo->query("SELECT importe_delta, puntos, estado FROM crm_saldos WHERE carga_id = {$r['carga_id']}")->fetchAll();
    assertSame([['importe_delta' => '62.60', 'puntos' => 62, 'estado' => 'retenido']], $t);
    $c = $pdo->query("SELECT importe_acumulado, ultima_carga_id FROM crm_clientes WHERE dni = '01234567'")->fetch();
    assertSame(['1300.00', $r['carga_id']], [$c['importe_acumulado'], $c['ultima_carga_id']]);
    assertSame(1237 + 62, (int) $pdo->query("SELECT SUM(s.puntos) FROM crm_saldos s JOIN crm_clientes c ON c.id = s.crm_cliente_id WHERE c.dni = '01234567'")->fetchColumn());
});

test('Importe menor: sin quitar puntos y con alerta', function () {
    limpiarBD(); $pdo = getDB();
    $p1 = crmPrepararCarga([fila(2, 'C1', '1234567', 'ACOSTA MUÑOZ RUBEN', '1237.40')]);
    crmAplicarCarga($pdo, $p1['validas'], meta('h1', '2026-10-29'), false);
    $p2 = crmPrepararCarga([fila(2, 'C1', '1234567', 'ACOSTA MUÑOZ RUBEN', '1000')]);
    $r = crmAplicarCarga($pdo, $p2['validas'], meta('h2', '2026-11-30'), false);
    assertSame([1, 0, 0], [$r['disminuciones'], $r['aumentos'], $r['puntos_generados']]);
    assertSame(1237, (int) $pdo->query('SELECT SUM(puntos) FROM crm_saldos')->fetchColumn());
    assertSame(1, contar($pdo, 'crm_saldos'));
    $c = $pdo->query("SELECT importe_acumulado, alerta FROM crm_clientes WHERE dni = '01234567'")->fetch();
    assertTrue($c['alerta'] !== '', 'alerta vacía');
    assertTrue(str_contains($c['alerta'], '1000.00'), 'la alerta debe citar el importe recibido');
    // La instantánea vigente no baja: sum(tramos) sigue igual al importe acumulado
    assertSame('1237.40', $c['importe_acumulado']);
    assertSame(1, (int) $pdo->query("SELECT disminuciones FROM crm_cargas WHERE id = {$r['carga_id']}")->fetchColumn());
});

test('Cliente validado: el aumento se acredita al momento', function () {
    limpiarBD(); $pdo = getDB();
    $adminId = crearAdmin();
    $cli = clienteRegistrar($pdo, ['nombre' => 'Otilia', 'apellidos' => 'Lopez', 'dni' => '41234567', 'email' => 'otilia@x.pe',
        'celular' => '999888777', 'password' => 'secreto1']);
    assertTrue($cli['ok'], 'registro');
    $clienteId = (int) $cli['cliente']['id'];
    $p1 = crmPrepararCarga([fila(2, 'C2', '41234567', 'OTILIA LOPEZ', '181.70'), fila(3, 'C3', '42234567', 'SIN CUENTA', '100')]);
    crmAplicarCarga($pdo, $p1['validas'], meta('h1', '2026-10-29'), false);
    $pdo->exec("UPDATE crm_clientes SET estado = 'validado', cliente_id = $clienteId WHERE dni = '41234567'");

    $p2 = crmPrepararCarga([fila(2, 'C2', '41234567', 'OTILIA LOPEZ', '300.00'), fila(3, 'C3', '42234567', 'SIN CUENTA', '150')]);
    $r = crmAplicarCarga($pdo, $p2['validas'], meta('h2', '2026-11-30', ['admin_id' => $adminId]), false);
    assertSame([2, 1, 118 + 50], [$r['aumentos'], $r['acreditados_directo'], $r['puntos_generados']]);
    assertSame(118, (int) $pdo->query("SELECT puntos_saldo FROM clientes WHERE id = $clienteId")->fetchColumn());

    $t = $pdo->query("SELECT s.* FROM crm_saldos s JOIN crm_clientes c ON c.id = s.crm_cliente_id
        WHERE c.dni = '41234567' AND s.carga_id = {$r['carga_id']}")->fetch();
    assertSame(['acreditado', 118], [$t['estado'], $t['puntos']]);
    $m = $pdo->query("SELECT * FROM puntos_movimientos")->fetchAll();
    assertSame(1, count($m));
    assertSame([$clienteId, 'saldo_crm', 118, $t['id'], $t['movimiento_id'], 'Saldo CRM al 2026-11-30', $adminId],
        [$m[0]['cliente_id'], $m[0]['tipo'], $m[0]['puntos'], $m[0]['crm_saldo_id'], $m[0]['id'], $m[0]['nota'], $m[0]['admin_id']]);
    // El tramo de la primera carga sigue retenido y el DNI sin cuenta no recibe nada
    assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM crm_saldos WHERE estado = 'retenido' AND carga_id <> {$r['carga_id']}")->fetchColumn());
    assertSame('retenido', $pdo->query("SELECT s.estado FROM crm_saldos s JOIN crm_clientes c ON c.id = s.crm_cliente_id
        WHERE c.dni = '42234567' AND s.carga_id = {$r['carga_id']}")->fetchColumn());
});

test('Acreditar un tramo: exige transacción y no acredita dos veces', function () {
    limpiarBD(); $pdo = getDB();
    $cli = clienteRegistrar($pdo, ['nombre' => 'Otilia', 'apellidos' => 'Lopez', 'dni' => '41234567', 'email' => 'otilia@x.pe',
        'celular' => '999888777', 'password' => 'secreto1']);
    $clienteId = (int) $cli['cliente']['id'];
    $p = crmPrepararCarga([fila(2, 'C2', '41234567', 'OTILIA LOPEZ', '181.70')]);
    crmAplicarCarga($pdo, $p['validas'], meta('h1', '2026-10-29'), false);
    $pdo->exec("UPDATE crm_clientes SET cliente_id = $clienteId WHERE dni = '41234567'");
    $saldoId = (int) $pdo->query('SELECT id FROM crm_saldos')->fetchColumn();

    assertThrows(fn() => crmAcreditarTramo($pdo, $saldoId, $clienteId, null), 'transacción');
    $pdo->beginTransaction();
    assertSame(181, crmAcreditarTramo($pdo, $saldoId, $clienteId, null));
    $pdo->commit();
    assertSame('Saldo CRM al 2026-10-29', $pdo->query('SELECT nota FROM puntos_movimientos')->fetchColumn());
    $pdo->beginTransaction();
    try {
        assertThrows(fn() => crmAcreditarTramo($pdo, $saldoId, $clienteId, null), 'retenido');
    } finally {
        $pdo->rollBack();
    }
    assertSame(181, (int) $pdo->query("SELECT puntos_saldo FROM clientes WHERE id = $clienteId")->fetchColumn());
    assertSame(1, contar($pdo, 'puntos_movimientos'));
});

test('Simular no deja rastro', function () {
    limpiarBD(); $pdo = getDB();
    $pdo->exec("UPDATE config SET fuente_compras_tienda = 'manual' WHERE id = 1");
    $p = crmPrepararCarga([fila(2, 'C1', '1234567', 'ACOSTA MUÑOZ RUBEN', '1237.40'), fila(3, 'C2', '41234567', 'OTILIA LOPEZ', '181.70')]);
    $r = crmAplicarCarga($pdo, $p['validas'], meta('h1', '2026-10-29'), true);
    assertSame([null, 2, 1418], [$r['carga_id'], $r['nuevos'], $r['puntos_generados']]);
    assertSame([0, 0, 0, 0], [contar($pdo, 'crm_cargas'), contar($pdo, 'crm_clientes'), contar($pdo, 'crm_saldos'), contar($pdo, 'auditoria_eventos')]);
    assertSame('manual', $pdo->query('SELECT fuente_compras_tienda FROM config WHERE id = 1')->fetchColumn());
    assertSame(false, $pdo->inTransaction());
    // La vista previa no bloquea la carga real del mismo archivo
    $r2 = crmAplicarCarga($pdo, $p['validas'], meta('h1', '2026-10-29'), false);
    assertSame(1418, $r2['puntos_generados']);
});

test('DNI duplicado en el archivo: error para ambas filas', function () {
    $p = crmPrepararCarga([fila(2, 'C1', '41234567', 'A B', '100'), fila(3, 'C2', '42234567', 'C D', '50'), fila(4, 'C3', '41.234.567', 'E F', '80')]);
    assertSame(['42234567'], array_map('strval', array_keys($p['validas'])));
    assertSame(2, count($p['errores']));
    assertTrue(str_contains($p['errores'][0], 'Fila 2') && str_contains($p['errores'][0], 'repetido'), $p['errores'][0]);
    assertTrue(str_contains($p['errores'][1], 'Fila 4') && str_contains($p['errores'][1], 'repetido'), $p['errores'][1]);
});

test('Filas inválidas: error de fila sin frenar las demás', function () {
    $p = crmPrepararCarga([
        fila(2, 'C1', '12345', 'A B', '100'),          // DNI de 5 dígitos
        fila(3, 'C2', '', 'A B', '100'),               // sin DNI
        fila(4, 'C3', '43234567', 'A B', '0'),         // importe 0
        fila(5, 'C4', '44234567', 'A B', '-5'),        // negativo
        fila(6, 'C5', '45234567', 'A B', 'abc'),       // no numérico
        fila(7, 'C6', '46234567.0', 'A B', '10.555'),  // número de Excel exportado con ".0"
    ]);
    assertSame(5, count($p['errores']));
    foreach ([2, 3, 4, 5, 6] as $i => $n) assertTrue(str_contains($p['errores'][$i], "Fila $n"), $p['errores'][$i]);
    assertSame(['46234567'], array_map('strval', array_keys($p['validas'])));
    assertSame(['codigo' => 'C6', 'nombre' => 'A B', 'importe' => 10.56, 'fila' => 7], $p['validas']['46234567']);
});

test('Importes con formato local (Review Focus 2)', function () {
    $p = crmPrepararCarga([fila(2, 'C1', '41234567', 'X Y', '1.234,50'), fila(3, 'C2', '42234567', 'Z W', 'S/ 1,234.50')]);
    assertSame([1234.5, 1234.5], array_column(array_values($p['validas']), 'importe'));
});

test('Vista previa vieja tras otra carga posterior (Review Focus 4)', function () {
    limpiarBD(); $pdo = getDB();
    $vieja = crmPrepararCarga([fila(2, 'C1', '41234567', 'OTILIA LOPEZ', '181.70')]);
    $prev = crmAplicarCarga($pdo, $vieja['validas'], meta('h1', '2026-11-15'), true);   // vista previa OK
    assertSame(1, $prev['nuevos']);
    $otra = crmPrepararCarga([fila(2, 'C1', '41234567', 'OTILIA LOPEZ', '200.00')]);
    crmAplicarCarga($pdo, $otra['validas'], meta('h2', '2026-11-30'), false);
    assertThrows(fn() => crmAplicarCarga($pdo, $vieja['validas'], meta('h1', '2026-11-15'), false), 'posterior');
    assertSame([1, 1, 1], [contar($pdo, 'crm_cargas'), contar($pdo, 'crm_clientes'), contar($pdo, 'crm_saldos')]);
    assertSame('200.00', $pdo->query('SELECT importe_acumulado FROM crm_clientes')->fetchColumn());
});

test('El aplicar espera el bloqueo de crm_cargas (Review Focus 4)', function () {
    limpiarBD(); $pdo = getDB();
    $otra = new PDO('pgsql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=selvadigital_test',
        getenv('DB_USER'), getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $otra->beginTransaction();
    $otra->exec('LOCK TABLE crm_cargas IN SHARE ROW EXCLUSIVE MODE');   // otra carga en curso
    $pdo->exec("SET lock_timeout = '300ms'");
    try {
        $p = crmPrepararCarga([fila(2, 'C1', '41234567', 'OTILIA LOPEZ', '181.70')]);
        assertThrows(fn() => crmAplicarCarga($pdo, $p['validas'], meta('h1', '2026-10-29'), false), '55P03');
        assertSame(false, $pdo->inTransaction());
    } finally {
        $pdo->exec('SET lock_timeout = 0');
        $otra->rollBack();
        $otra = null;
    }
    assertSame(0, contar($pdo, 'crm_cargas'));
});

test('Programa de puntos inactivo: carga rechazada', function () {
    limpiarBD(); $pdo = getDB();
    $pdo->exec('UPDATE config SET puntos_activo = FALSE WHERE id = 1');
    $p = crmPrepararCarga([fila(2, 'C1', '41234567', 'OTILIA LOPEZ', '181.70')]);
    assertThrows(fn() => crmAplicarCarga($pdo, $p['validas'], meta('h1', '2026-10-29'), false), 'desactivado');
    assertSame([0, 0], [contar($pdo, 'crm_cargas'), contar($pdo, 'crm_clientes')]);
});

test('Mapear archivo: encabezados del CRM y columnas faltantes', function () {
    $m = crmMapearArchivo([
        ['Reporte de clientes'],
        ['Codigo', 'DNI', 'NOMBRE Y APELLIDOS', 'Importe S/'],
        ['100200300', '1234567', 'ACOSTA MUÑOZ RUBEN', '1237.4'],
        ['', '', '', ''],
        ['100200301', '41234567', 'OTILIA LOPEZ', '181.7'],
    ]);
    assertSame(null, $m['error']);
    assertSame([
        ['fila' => 3, 'codigo' => '100200300', 'dni_raw' => '1234567', 'nombre' => 'ACOSTA MUÑOZ RUBEN', 'importe_raw' => '1237.4'],
        ['fila' => 5, 'codigo' => '100200301', 'dni_raw' => '41234567', 'nombre' => 'OTILIA LOPEZ', 'importe_raw' => '181.7'],
    ], $m['filas']);

    $alt = crmMapearArchivo([['Nro. Documento', 'Nombre', 'Monto total', 'Cod. Cliente'], ['41234567', 'X Y', '10', 'K1']]);
    assertSame(null, $alt['error']);
    assertSame(['fila' => 2, 'codigo' => 'K1', 'dni_raw' => '41234567', 'nombre' => 'X Y', 'importe_raw' => '10'], $alt['filas'][0]);

    $sinImporte = crmMapearArchivo([['DNI', 'Nombre'], ['41234567', 'X Y']]);
    assertSame([], $sinImporte['filas']);
    assertTrue(is_string($sinImporte['error']) && str_contains($sinImporte['error'], 'Importe'), (string) $sinImporte['error']);
    $sinDni = crmMapearArchivo([['Codigo', 'Nombre', 'Importe'], ['1', 'X', '10']]);
    assertTrue(is_string($sinDni['error']) && str_contains($sinDni['error'], 'DNI'), (string) $sinDni['error']);
});
