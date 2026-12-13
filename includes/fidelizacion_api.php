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
