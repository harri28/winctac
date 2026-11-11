<?php
// Task 5: fuente única de compras de tienda.
const CT_MSG_CRM = 'Las compras de tienda llegan desde el CRM: el registro manual está deshabilitado.';

function ct_compra(string $comp = 'B001-000001'): array {
    return ['dni' => '12345678', 'comprobante' => $comp, 'fecha' => date('Y-m-d'), 'monto' => '50.00'];
}

test('compras tienda: con fuente crm se rechaza y no inserta', function () {
    limpiarBD();
    $pdo = getDB();
    $pdo->exec("UPDATE config SET fuente_compras_tienda = 'crm' WHERE id = 1");
    $r = registrarCompraTienda($pdo, ct_compra(), 'manual', null);
    assertSame(false, $r['ok']);
    assertSame(CT_MSG_CRM, $r['error']);
    assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM compras_tienda')->fetchColumn());
    $r = registrarCompraTienda($pdo, ct_compra('B001-000002'), 'api', null);
    assertSame(CT_MSG_CRM, $r['error']);
});

test('compras tienda: con fuente manual sigue funcionando', function () {
    limpiarBD();
    $pdo = getDB();
    $pdo->exec("UPDATE config SET fuente_compras_tienda = 'manual' WHERE id = 1");
    $r = registrarCompraTienda($pdo, ct_compra(), 'manual', null);
    assertTrue($r['ok'], 'debería registrar');
    assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM compras_tienda')->fetchColumn());
});
