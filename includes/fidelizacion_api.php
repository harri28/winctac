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
        CURLOPT_USERAGENT      => 'WINTAC-Web/1.0',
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
        $res = $fallo($code, 'La API respondió HTTP ' . $code . ($detalle !== '' ? ': ' . $detalle : ''));
        $res['data'] = is_array($json) ? $json : [];
        return $res;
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

// Registra al cliente en el ERP (API 02). Éxito = HTTP 2xx sin Resultado=false y con código de cliente.
// Si el ERP no acepta, no se crea la cuenta local. Devuelve ok, codigo, puntos y mensaje, o el error.
function fidRegistrarCliente(PDO $pdo, array $d): array {
    $c = fidConfig($pdo);
    if (!$c) return ['ok' => false, 'error' => 'El registro no está disponible en este momento. Intenta más tarde.'];

    $r = fidApiLlamar($c['url'], $c['token'], '/api/prueba/puntos/usuarios/registro', [
        'DNI'             => $d['dni'],
        'Nombre'          => $d['nombre'],
        'ApellidoPaterno' => $d['apellido_paterno'],
        'ApellidoMaterno' => $d['apellido_materno'],
        'FechaNacimiento' => $d['fecha_nacimiento'],
        'Correo'          => $d['email'],
        'Celular'         => $d['celular'] ?? '',
        'Contrasena'      => $d['password'],
    ]);
    if (!$r['ok']) {
        // El detalle técnico (400 de validación, 429, etc.) va al registro del servidor.
        error_log('[fidelizacion] registro fallido HTTP ' . $r['http'] . ': ' . $r['error']);
        return ['ok' => false, 'error' => 'No pudimos completar tu registro en este momento. Revisa tus datos e intenta de nuevo.'];
    }
    fidRegistrarFormato('registro', $r);

    $res = $r['data'];
    $resultado = fidCampo($res, 'Resultado');
    if ($resultado !== null && !filter_var($resultado, FILTER_VALIDATE_BOOLEAN)) {
        return ['ok' => false, 'error' => (string) (fidCampo($res, 'Mensaje') ?: 'El registro fue rechazado.')];
    }
    $codigo = trim((string) (fidCampo($res, 'CodigoCliente') ?? ''));
    if ($codigo === '') {
        error_log('[fidelizacion] registro 2xx sin código de cliente');
        return ['ok' => false, 'error' => 'No pudimos completar tu registro en este momento. Intenta de nuevo.'];
    }
    return [
        'ok'      => true,
        'codigo'  => $codigo,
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

// Formato de una respuesta 2xx: solo claves, sin valores (no se registran datos personales).
function fidRegistrarFormato(string $operacion, array $r): void {
    error_log("[fidelizacion] $operacion HTTP {$r['http']} claves: " . implode(',', array_keys($r['data'] ?? [])));
}

// Valida código de cliente y contraseña en el ERP (API 03). Solo para el ingreso con DNI.
// estado: 'ok' = correcto · 'credenciales' = incorrecto (cuenta como intento fallido) ·
// 'error' = red, servidor o límite de peticiones (no cuenta como intento).
function fidLoginErp(PDO $pdo, string $codigo, string $pass): array {
    $c = fidConfig($pdo);
    if (!$c) return ['estado' => 'error', 'error' => 'API de fidelización sin configurar.'];

    $r = fidApiLlamar($c['url'], $c['token'], '/api/prueba/puntos/usuarios/login', ['CodigoCliente' => $codigo, 'Contrasena' => $pass]);
    if (!$r['ok']) {
        if ($r['http'] === 401 && array_key_exists('error', $r['data'])) {
            // Contraseña incorrecta: el servidor responde {"error": "Usuario o contraseña incorrectos."}.
            return ['estado' => 'credenciales', 'error' => (string) $r['data']['error']];
        }
        if ($r['http'] === 401) {
            // Token de servicio inválido o vencido: {"exito": false, "mensaje": "La sesión no es válida..."}.
            error_log('[fidelizacion] token de fidelización inválido (login)');
        }
        return ['estado' => 'error', 'error' => $r['error']];
    }
    fidRegistrarFormato('login', $r);
    $resultado = fidCampo($r['data'], 'Resultado');
    if ($resultado !== null && !filter_var($resultado, FILTER_VALIDATE_BOOLEAN)) {
        return ['estado' => 'credenciales', 'error' => (string) (fidCampo($r['data'], 'Mensaje') ?? 'Credenciales incorrectas.')];
    }
    return ['estado' => 'ok', 'error' => ''];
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

// Cambio de contraseña en el ERP (API 04). El código de cliente sale de la sesión, nunca del formulario.
// Devuelve ok, mensaje (el que da la API) y http.
function fidCambiarContrasena(PDO $pdo, string $codigo, string $actual, string $nueva): array {
    $c = fidConfig($pdo);
    if (!$c) return ['ok' => false, 'mensaje' => 'El cambio de contraseña no está disponible en este momento.', 'http' => 0];

    $r = fidApiLlamar($c['url'], $c['token'], '/api/prueba/puntos/usuarios/cambiar-contrasena', [
        'CodigoCliente'    => $codigo,
        'ContrasenaActual' => $actual,
        'ContrasenaNueva'  => $nueva,
    ]);
    if (!$r['ok']) {
        error_log('[fidelizacion] cambio de contraseña HTTP ' . $r['http'] . ': ' . $r['error']);
        $msg = null;
        if ($r['http'] === 401 && array_key_exists('error', $r['data'])) {
            // Contraseña actual incorrecta.
            return ['ok' => false, 'mensaje' => 'La contraseña actual no es correcta.', 'http' => 401];
        }
        if ($r['http'] === 401) {
            // Token de servicio inválido o vencido: mensaje genérico, sin texto del servidor.
            error_log('[fidelizacion] token de fidelización inválido (cambio de contraseña)');
            return ['ok' => false, 'mensaje' => 'No pudimos cambiar tu contraseña. Intenta más tarde.', 'http' => 401];
        }
        $msg = fidCampo($r['data'], 'mensaje') ?? fidCampo($r['data'], 'Mensaje') ?? fidCampo($r['data'], 'error');
        if ($msg === null && isset($r['data']['errors']) && is_array($r['data']['errors'])) {
            $primero = reset($r['data']['errors']);
            $msg = is_array($primero) ? ($primero[0] ?? null) : $primero;
        }
        return ['ok' => false, 'mensaje' => (string) ($msg ?: 'No pudimos cambiar tu contraseña. Intenta más tarde.'), 'http' => $r['http']];
    }
    $resultado = fidCampo($r['data'], 'Resultado');
    $ok = $resultado === null || filter_var($resultado, FILTER_VALIDATE_BOOLEAN);
    return [
        'ok'      => $ok,
        'mensaje' => (string) (fidCampo($r['data'], 'Mensaje') ?? fidCampo($r['data'], 'mensaje') ?? ($ok ? 'Contraseña actualizada correctamente.' : 'No pudimos cambiar tu contraseña.')),
        'http'    => $r['http'],
    ];
}

// Formato del kardex (lo usan cuenta/puntos.php y programa-puntos.php).
// Campo del kardex (la API real puede traer el mismo nombre en distinta forma).
function kardexCampo(array $m, string ...$claves) {
    foreach ($claves as $k) {
        if (array_key_exists($k, $m)) return $m[$k];
    }
    return null;
}
// Fecha de vencimiento: solo la fecha (el ERP la envía con hora 00:00:00).
function kardexSoloFecha($v): string {
    if (!$v) return '';
    $t = strtotime((string) $v);
    return $t ? date('d/m/Y', $t) : (string) $v;
}
// Concepto con nombre legible; si no se conoce, se muestra el código tal cual.
function kardexConcepto($codigo): string {
    $conceptos = ['01' => 'Bienvenida'];
    $codigo = (string) ($codigo ?? '');
    return $conceptos[$codigo] ?? $codigo;
}
function kardexFecha($v) {
    if (!$v) return '';
    $t = strtotime((string) $v);
    return $t ? date('d/m/Y H:i', $t) : (string) $v;
}

