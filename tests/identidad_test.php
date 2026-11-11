<?php
test('DNI de archivo: numérico corto se completa', function () {
    assertSame(['dni' => '01234567', 'completado' => true], crmNormalizarDniArchivo('1234567'));
    assertSame(['dni' => '00123456', 'completado' => true], crmNormalizarDniArchivo('123456'));
    assertSame(['dni' => '41234567', 'completado' => false], crmNormalizarDniArchivo('41234567'));
});
test('DNI de archivo: texto con ceros, espacios o puntos (Review Focus 1)', function () {
    foreach (['01234567', '0123 4567', '01.234.567', ' 1234567 '] as $v)
        assertSame('01234567', crmNormalizarDniArchivo($v)['dni'], $v);
});
test('DNI de archivo: inválidos', function () {
    assertSame(null, crmNormalizarDniArchivo('12345'));
    assertSame(null, crmNormalizarDniArchivo(''));
    assertSame(null, crmNormalizarDniArchivo('ABC'));
    assertSame(['dni' => 'CE0012345', 'completado' => false], crmNormalizarDniArchivo('ce-0012345'));
});
test('Coincidencia de nombre: orden mixto y tildes', function () {
    assertTrue(coincidenciaNombre('Rubén Lindor Acosta Muñoz', 'ACOSTA MUÑOZ RUBEN LINDOR')['coincide']);
    assertSame(100, coincidenciaNombre('Ruben Lindor Acosta Muñoz', 'ACOSTA MUNOZ RUBEN LINDOR')['puntaje']);
});
test('Coincidencia de nombre: insuficiente', function () {
    assertSame(false, coincidenciaNombre('Rubén Pérez', 'ACOSTA MUÑOZ RUBEN LINDOR')['coincide']); // 1 palabra
    assertSame(false, coincidenciaNombre('Rubén Acosta', 'ACOSTA MUÑOZ RUBEN LINDOR SEGUNDO')['coincide']); // 2/5 = 40%
});
