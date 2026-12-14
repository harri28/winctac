<?php
// ============================================================
// Cliente de la API de fidelización (ERP FOXSOFT).
//
// Rutas según la documentación v1.0 (07/12/2026), relativas a la URL base:
//   POST /api/prueba/puntos/usuarios/validar   → { "DNI": "..." }
//   POST /api/prueba/puntos/kardex             → { "CodigoCliente": "..." }
// La documentación no define la autenticación: el token se envía como
// "Authorization: Bearer <token>", igual que en la integración de productos.
//
// Esta pantalla solo usa operaciones de lectura. Registro, login y cambio de
// contraseña NO se exponen aquí.
// ============================================================

// Llama a una ruta de la API de fidelización. Devuelve siempre la misma forma:
// ok, http, segundos, error, data (el JSON decodificado, o [] si falló).
function fidApiLlamar(string $base, string $token, string $ruta, array $cuerpo): array {
    $url = rtrim($base, '/') . $ruta;
    $inicio = microtime(true);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($cuerpo, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    $seg = round(microtime(true) - $inicio, 2);

    $fallo = fn (int $http, string $msg) => ['ok' => false, 'http' => $http, 'segundos' => $seg, 'error' => $msg, 'data' => []];

    if ($body === false) return $fallo(0, 'No se pudo conectar con la API de fidelización (' . $err . ')');

    $json = json_decode($body, true);
    if ($code < 200 || $code >= 300) {
        $detalle = is_array($json) ? (string) ($json['Mensaje'] ?? $json['mensaje'] ?? $json['error'] ?? '') : '';
        if ($detalle === '') $detalle = mb_substr(trim(strip_tags($body)), 0, 200);
        return $fallo($code, 'La API respondió HTTP ' . $code . ($detalle !== '' ? ': ' . $detalle : ''));
    }
    if (!is_array($json)) return $fallo($code, 'La API respondió HTTP ' . $code . ' pero no devolvió JSON válido');

    return ['ok' => true, 'http' => $code, 'segundos' => $seg, 'error' => '', 'data' => $json];
}

// Campo de una respuesta de la API. La documentación usa mayúscula inicial
// (Resultado, CodigoCliente) pero el servidor real responde en minúscula.
function fidCampo(array $a, string $clave) {
    foreach ([$clave, lcfirst($clave)] as $k) {
        if (array_key_exists($k, $a)) return $a[$k];
    }
    return null;
}

// Registra al cliente en el ERP (API 02). Si el ERP no acepta el registro, no se
// debe crear la cuenta local. Devuelve ok, codigo (CodigoCliente), puntos de
// bienvenida y mensaje, o el error.
function fidRegistrarCliente(PDO $pdo, array $d): array {
    $cfg = $pdo->prepare('SELECT fidelizacion_api_url, fidelizacion_api_token FROM config WHERE id = ?');
    $cfg->execute([TIENDA_ID]);
    $c = $cfg->fetch() ?: [];
    if (empty($c['fidelizacion_api_url']) || empty($c['fidelizacion_api_token'])) {
        return ['ok' => false, 'error' => 'El registro no está disponible en este momento. Intenta más tarde.'];
    }

    $r = fidApiLlamar($c['fidelizacion_api_url'], $c['fidelizacion_api_token'], '/api/prueba/puntos/usuarios/registro', [
        'DNI'             => $d['dni'],
        'Nombre'          => $d['nombre'],
        'ApellidoPaterno' => $d['apellido_paterno'],
        'ApellidoMaterno' => $d['apellido_materno'],
        'FechaNacimiento' => $d['fecha_nacimiento'],
        'Correo'          => $d['email'],
        'Contrasena'      => $d['password'],
    ]);
    if (!$r['ok']) {
        // El detalle técnico va al registro del servidor; al cliente solo un mensaje general.
        error_log('[fidelizacion] registro rechazado o fallido: ' . $r['error']);
        return ['ok' => false, 'error' => 'No pudimos completar tu registro en este momento. Revisa tus datos e intenta de nuevo.'];
    }

    $res = $r['data'];
    if (!filter_var(fidCampo($res, 'Resultado'), FILTER_VALIDATE_BOOLEAN)) {
        return ['ok' => false, 'error' => (string) (fidCampo($res, 'Mensaje') ?: 'El registro fue rechazado.')];
    }
    return [
        'ok'      => true,
        'codigo'  => trim((string) fidCampo($res, 'CodigoCliente')),
        'puntos'  => (int) (fidCampo($res, 'Puntos') ?? 0),
        'mensaje' => (string) (fidCampo($res, 'Mensaje') ?? ''),
    ];
}

// Configuración de la API (URL base y token) guardada por el admin. Null si falta algo.
function fidConfig(PDO $pdo): ?array {
    $cfg = $pdo->prepare('SELECT fidelizacion_api_url, fidelizacion_api_token FROM config WHERE id = ?');
    $cfg->execute([TIENDA_ID]);
    $c = $cfg->fetch() ?: [];
    if (empty($c['fidelizacion_api_url']) || empty($c['fidelizacion_api_token'])) return null;
    return ['url' => $c['fidelizacion_api_url'], 'token' => $c['fidelizacion_api_token']];
}

// Valida un DNI en el ERP (API 01). Devuelve ok, registrado (bool) y codigo (CodigoCliente).
// El servidor real responde "registrado"; la documentación usa "Resultado" con la lógica
// inversa (true = no registrado). Se aceptan las dos formas.
function fidValidarDni(PDO $pdo, string $dni): array {
    $c = fidConfig($pdo);
    if (!$c) return ['ok' => false, 'error' => 'API de fidelización sin configurar.'];

    $r = fidApiLlamar($c['url'], $c['token'], '/api/prueba/puntos/usuarios/validar', ['DNI' => $dni]);
    if (!$r['ok']) return ['ok' => false, 'error' => $r['error']];

    $d = $r['data'];
    $registrado = fidCampo($d, 'registrado');
    if ($registrado === null) {
        $resultado = fidCampo($d, 'Resultado');
        $registrado = $resultado === null ? false : !filter_var($resultado, FILTER_VALIDATE_BOOLEAN);
    }
    return [
        'ok'         => true,
        'registrado' => filter_var($registrado, FILTER_VALIDATE_BOOLEAN),
        'codigo'     => trim((string) (fidCampo($d, 'codigoCliente') ?? fidCampo($d, 'CodigoCliente') ?? '')),
    ];
}

// Valida código de cliente y contraseña en el ERP (API 03). Solo se usa para el ingreso con DNI.
function fidLoginErp(PDO $pdo, string $codigo, string $pass): array {
    $c = fidConfig($pdo);
    if (!$c) return ['ok' => false, 'error' => 'API de fidelización sin configurar.'];

    $r = fidApiLlamar($c['url'], $c['token'], '/api/prueba/puntos/usuarios/login', ['CodigoCliente' => $codigo, 'Contrasena' => $pass]);
    if (!$r['ok']) return ['ok' => false, 'error' => $r['error']];

    $ok = filter_var(fidCampo($r['data'], 'Resultado'), FILTER_VALIDATE_BOOLEAN);
    return ['ok' => $ok, 'error' => $ok ? '' : (string) (fidCampo($r['data'], 'Mensaje') ?? 'Credenciales incorrectas.')];
}

// Kardex de puntos del cliente en el ERP (API 05). El ERP manda: se muestra tal cual.
// Devuelve ok y data (lista de movimientos; lista vacía = respuesta vacía).
function fidKardex(PDO $pdo, string $codigo): array {
    $c = fidConfig($pdo);
    if (!$c) return ['ok' => false, 'error' => 'API de fidelización sin configurar.', 'data' => []];

    $r = fidApiLlamar($c['url'], $c['token'], '/api/prueba/puntos/kardex', ['CodigoCliente' => $codigo]);
    if (!$r['ok']) return ['ok' => false, 'error' => $r['error'], 'data' => []];

    $d = $r['data'];
    if (!(empty($d) || isset($d[0]))) return ['ok' => false, 'error' => 'La respuesta del ERP no tiene el formato esperado.', 'data' => []];
    return ['ok' => true, 'error' => '', 'data' => array_values($d)];
}
