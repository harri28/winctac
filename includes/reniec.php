<?php
// Consulta de DNI en RENIEC a través de Factiliza (GET /v1/dni/info/{dni}).
// El token se lee de config.factiliza_token y nunca sale del servidor.
// Solo devuelve los campos que usa el formulario de registro.

function reniecConsultar(PDO $pdo, string $dni): array {
    $dni = preg_replace('/\D/', '', $dni);
    if (!preg_match('/^\d{8}$/', $dni)) {
        return ['ok' => false, 'error' => 'Ingresa un DNI de 8 dígitos.'];
    }

    $cfg = $pdo->prepare('SELECT factiliza_token FROM config WHERE id = ?');
    $cfg->execute([TIENDA_ID]);
    $token = trim((string) ($cfg->fetchColumn() ?: ''));
    if ($token === '') {
        return ['ok' => false, 'error' => 'La consulta de DNI no está disponible en este momento.'];
    }

    $ch = curl_init('https://api.factiliza.com/v1/dni/info/' . $dni);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_USERAGENT      => 'WINTAC-Web/1.0',
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Authorization: Bearer ' . $token],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        error_log('[reniec] sin conexión con Factiliza');
        return ['ok' => false, 'error' => 'No pudimos consultar el DNI en este momento. Completa tus datos a mano.'];
    }
    $json = json_decode($body, true);
    if ($code !== 200 || !is_array($json) || empty($json['success']) || !is_array($json['data'] ?? null)) {
        error_log('[reniec] Factiliza HTTP ' . $code);
        return ['ok' => false, 'error' => 'No encontramos ese DNI. Revisa el número o completa tus datos a mano.'];
    }

    $d = $json['data'];
    return [
        'ok'   => true,
        'data' => [
            'nombres'          => (string) ($d['nombres'] ?? ''),
            'apellido_paterno' => (string) ($d['apellido_paterno'] ?? ''),
            'apellido_materno' => (string) ($d['apellido_materno'] ?? ''),
            'fecha_nacimiento' => (string) ($d['fecha_nacimiento'] ?? ''),
        ],
    ];
}
