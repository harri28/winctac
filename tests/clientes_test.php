<?php
// Alta de clientes centralizada y DNI único.
function datosCliente(array $override = []): array {
    return array_merge([
        'nombre' => 'Juan', 'apellidos' => 'Perez', 'dni' => '41234567',
        'email' => 'juan@x.pe', 'celular' => '999888777', 'direccion' => 'Av. 1',
        'distrito' => 'Lima', 'ciudad' => 'Lima', 'password' => 'secreto1',
    ], $override);
}

test('Registrar dos veces el mismo DNI (con otro formato) falla', function () {
    limpiarBD(); $pdo = getDB();
    assertTrue(clienteRegistrar($pdo, datosCliente(['dni' => '41234567', 'email' => 'a@x.pe']))['ok']);
    $r = clienteRegistrar($pdo, datosCliente(['dni' => '41.234.567', 'email' => 'b@x.pe']));
    assertSame('Ya existe una cuenta con ese DNI. Inicia sesión o recupera tu acceso.', $r['error']);
});
test('Registrar con el mismo correo falla con el mensaje de correo', function () {
    limpiarBD(); $pdo = getDB();
    clienteRegistrar($pdo, datosCliente(['dni' => '41234567', 'email' => 'a@x.pe']));
    $r = clienteRegistrar($pdo, datosCliente(['dni' => '52345678', 'email' => 'a@x.pe']));
    assertSame('Ya existe una cuenta con ese correo electrónico.', $r['error']);
});
test('La BD rechaza DNI duplicado aunque se salte la validación', function () {
    limpiarBD(); $pdo = getDB();
    clienteRegistrar($pdo, datosCliente(['dni' => '41234567', 'email' => 'a@x.pe']));
    assertThrows(fn() => $pdo->exec("INSERT INTO clientes (nombre,email,password_hash,dni) VALUES ('X','c@x.pe','h','41234567')"), '23505');
});
test('Cuenta desactivada sigue reservando su DNI', function () {
    limpiarBD(); $pdo = getDB();
    $c = clienteRegistrar($pdo, datosCliente(['dni' => '41234567', 'email' => 'a@x.pe']))['cliente'];
    $pdo->exec("UPDATE clientes SET activo = FALSE WHERE id = {$c['id']}");
    assertSame(false, clienteRegistrar($pdo, datosCliente(['dni' => '41234567', 'email' => 'z@x.pe']))['ok']);
});
test('Asignar DNI ya usado por otra cuenta falla; varias cuentas sin DNI conviven', function () {
    limpiarBD(); $pdo = getDB();
    $pdo->exec("INSERT INTO clientes (nombre,email,password_hash,dni) VALUES ('A','a@x.pe','h',''),('B','b@x.pe','h','')");
    $a = (int) $pdo->query("SELECT id FROM clientes WHERE email='a@x.pe'")->fetchColumn();
    $b = (int) $pdo->query("SELECT id FROM clientes WHERE email='b@x.pe'")->fetchColumn();
    assertTrue(clienteAsignarDni($pdo, $a, '41234567')['ok']);
    $r = clienteAsignarDni($pdo, $b, '41.234.567');
    assertSame(false, $r['ok']);
    assertSame('Ese DNI ya está registrado en otra cuenta.', $r['error']);
});
test('Asignar DNI falla si la cuenta ya tiene uno', function () {
    limpiarBD(); $pdo = getDB();
    $c = clienteRegistrar($pdo, datosCliente())['cliente'];
    $r = clienteAsignarDni($pdo, (int) $c['id'], '52345678');
    assertSame('Tu cuenta ya tiene un DNI registrado.', $r['error']);
});
test('DNI de 7 dígitos tecleado en la web se rechaza (no se completa con ceros)', function () {
    limpiarBD();
    assertSame('Ingresa un DNI de 8 dígitos o un carné de extranjería válido.',
        clienteRegistrar(getDB(), datosCliente(['dni' => '1234567']))['error']);
});
