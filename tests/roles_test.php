<?php
// Roles del admin y bitácora (auditoria_eventos)

test('registrarEvento inserta una fila con detalle JSON decodificable', function () {
    limpiarBD();
    $pdo = getDB();
    $adminId = crearAdmin('admin');
    registrarEvento($pdo, $adminId, 'usuario_crear', 'admin_usuarios', 42, ['email' => 'a@b.c', 'rol' => 'cajero']);
    $f = $pdo->query('SELECT * FROM auditoria_eventos')->fetch(PDO::FETCH_ASSOC);
    assertSame('usuario_crear', $f['accion']);
    assertSame('admin_usuarios', $f['entidad']);
    assertSame(42, (int) $f['entidad_id']);
    assertSame($adminId, (int) $f['admin_id']);
    assertSame(TIENDA_ID, (int) $f['tienda_id']);
    assertSame(['email' => 'a@b.c', 'rol' => 'cajero'], json_decode($f['detalle'], true));
});

test('registrarEvento acepta admin y entidad nulos y detalle vacío', function () {
    limpiarBD();
    $pdo = getDB();
    registrarEvento($pdo, null, 'x', 'clientes', null);
    $f = $pdo->query('SELECT * FROM auditoria_eventos')->fetch(PDO::FETCH_ASSOC);
    assertSame(null, $f['admin_id']);
    assertSame(null, $f['entidad_id']);
    assertSame([], json_decode($f['detalle'], true));
});

test('admin_usuarios.rol rechaza valores fuera de admin/cajero (23514)', function () {
    $pdo = getDB();
    assertThrows(function () use ($pdo) {
        $pdo->prepare("INSERT INTO admin_usuarios (tienda_id, nombre, email, password_hash, rol) VALUES (1, 'X', 'gerente@test.local', 'h', 'gerente')")->execute();
    }, '23514');
});

test('un admin creado sin rol queda como admin', function () {
    $pdo = getDB();
    $st = $pdo->prepare("INSERT INTO admin_usuarios (tienda_id, nombre, email, password_hash) VALUES (1, 'Sin rol', 'sinrol@test.local', 'h') RETURNING rol");
    $st->execute();
    assertSame('admin', $st->fetchColumn());
});
