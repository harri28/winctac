<?php
// Correo transaccional de la tienda y códigos de verificación del registro.
//
// El envío real (SMTP de Brevo) todavía NO está configurado: correoEnviar() devuelve
// error hasta que se configuren los datos SMTP. Mientras tanto, el flujo de registro
// queda listo y se prueba cuando el servidor de correo esté activo.

// Envía un correo. Devuelve ['ok' => bool, 'error' => string].
function correoEnviar(string $para, string $asunto, string $texto): array {
    // PENDIENTE: conexión SMTP a smtp-relay.brevo.com:587 con los datos guardados en Configuración.
    error_log('[correo] envío pendiente de configurar (destino ' . substr($para, 0, 3) . '***)');
    return ['ok' => false, 'error' => 'El envío de correos todavía no está configurado.'];
}

// Genera un código de 6 dígitos, lo guarda cifrado y lo envía al correo.
// Límite: un código por minuto y por correo.
function verificacionCorreoEnviar(PDO $pdo, string $email, string $nombre): array {
    $reciente = $pdo->prepare("SELECT COUNT(*) FROM verificaciones_correo WHERE tienda_id = ? AND email = ? AND created_at > NOW() - INTERVAL '60 seconds'");
    $reciente->execute([TIENDA_ID, $email]);
    if ((int) $reciente->fetchColumn() > 0) {
        return ['ok' => false, 'error' => 'Espera un minuto antes de pedir otro código.'];
    }

    $codigo = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $pdo->prepare("INSERT INTO verificaciones_correo (tienda_id, email, codigo_hash, expira_at) VALUES (?, ?, ?, NOW() + INTERVAL '10 minutes')")
        ->execute([TIENDA_ID, $email, password_hash($codigo, PASSWORD_DEFAULT)]);

    $envio = correoEnviar(
        $email,
        'Tu código de verificación - WIN TAC',
        "Hola " . ($nombre !== '' ? $nombre : '') . ",\n\nTu código de verificación es: $codigo\n\nVence en 10 minutos.\nSi no solicitaste este código, ignora este correo."
    );
    if (!$envio['ok']) {
        return ['ok' => false, 'error' => 'No pudimos enviar el código a tu correo. Intenta más tarde.'];
    }
    return ['ok' => true];
}

// Comprueba el código ingresado. Máximo 5 intentos por código; vence a los 10 minutos.
function verificacionCorreoConfirmar(PDO $pdo, string $email, string $codigo): array {
    $st = $pdo->prepare("SELECT id, codigo_hash, intentos FROM verificaciones_correo
        WHERE tienda_id = ? AND email = ? AND usado_at IS NULL AND expira_at > NOW()
        ORDER BY id DESC LIMIT 1");
    $st->execute([TIENDA_ID, $email]);
    $fila = $st->fetch();
    if (!$fila) {
        return ['ok' => false, 'error' => 'El código venció o no existe. Pide uno nuevo.'];
    }
    if ((int) $fila['intentos'] >= 5) {
        return ['ok' => false, 'error' => 'Demasiados intentos. Pide un código nuevo.'];
    }
    if (!preg_match('/^\d{6}$/', $codigo) || !password_verify($codigo, $fila['codigo_hash'])) {
        $pdo->prepare('UPDATE verificaciones_correo SET intentos = intentos + 1 WHERE id = ?')->execute([$fila['id']]);
        return ['ok' => false, 'error' => 'El código no es correcto.'];
    }
    $pdo->prepare('UPDATE verificaciones_correo SET usado_at = NOW() WHERE id = ?')->execute([$fila['id']]);
    return ['ok' => true];
}
