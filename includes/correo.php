<?php
// Correo transaccional de la tienda y códigos de verificación del registro.
//
// El envío usa el SMTP configurado en Configuración → Correo (SMTP) (config.smtp_*):
// conexión en texto plano, STARTTLS, AUTH LOGIN y DATA. Sin SMTP configurado,
// correoEnviar() devuelve error y el registro muestra el mensaje genérico.

// Envía un correo. Devuelve ['ok' => bool, 'error' => string].
function correoEnviar(string $para, string $asunto, string $texto): array {
    $st = getDB()->prepare('SELECT smtp_host, smtp_port, smtp_user, smtp_pass, smtp_from, smtp_from_nombre FROM config WHERE id = ?');
    $st->execute([TIENDA_ID]);
    $c = $st->fetch();
    if (!$c || trim($c['smtp_host']) === '' || trim($c['smtp_user']) === '' || $c['smtp_pass'] === '' || trim($c['smtp_from']) === '') {
        error_log('[correo] SMTP no configurado en Configuración');
        return ['ok' => false, 'error' => 'El envío de correos todavía no está configurado.'];
    }

    $host    = trim($c['smtp_host']);
    $puerto  = (int) $c['smtp_port'] ?: 587;
    $from    = preg_replace('/[\r\n]/', '', trim($c['smtp_from']));
    $nombre  = preg_replace('/[\r\n]/', '', trim((string) $c['smtp_from_nombre']));
    $destino = preg_replace('/[\r\n]/', '', $para);
    $dominio = preg_replace('/[^A-Za-z0-9.\-]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost') ?: 'localhost';

    $sock = @stream_socket_client("tcp://$host:$puerto", $errno, $errstr, 15);
    if (!$sock) {
        error_log("[correo] no se pudo conectar a $host:$puerto: $errstr ($errno)");
        return ['ok' => false, 'error' => 'No se pudo conectar con el servidor de correo.'];
    }
    stream_set_timeout($sock, 15);

    try {
        correoSmtpCmd($sock, null, [220]);                                  // saludo
        correoSmtpCmd($sock, "EHLO $dominio", [250]);
        correoSmtpCmd($sock, 'STARTTLS', [220]);
        if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('No se pudo activar TLS');
        }
        correoSmtpCmd($sock, "EHLO $dominio", [250]);
        correoSmtpCmd($sock, 'AUTH LOGIN', [334]);
        correoSmtpCmd($sock, base64_encode(trim($c['smtp_user'])), [334]);
        correoSmtpCmd($sock, base64_encode($c['smtp_pass']), [235]);       // no se registra la clave
        correoSmtpCmd($sock, "MAIL FROM:<$from>", [250]);
        correoSmtpCmd($sock, "RCPT TO:<$destino>", [250, 251]);
        correoSmtpCmd($sock, 'DATA', [354]);

        $cabeceras = [
            'From: ' . ($nombre !== '' ? '=?UTF-8?B?' . base64_encode($nombre) . '?= ' : '') . "<$from>",
            "To: $destino",
            'Subject: =?UTF-8?B?' . base64_encode($asunto) . '?=',
            'Date: ' . date('r'),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        $cuerpo  = chunk_split(base64_encode(str_replace(["\r\n", "\r"], "\n", $texto)), 76, "\r\n");
        $mensaje = implode("\r\n", $cabeceras) . "\r\n\r\n" . $cuerpo;
        correoSmtpCmd($sock, $mensaje . "\r\n.", [250]);                   // punto final de DATA
        fwrite($sock, "QUIT\r\n");
        fclose($sock);
        return ['ok' => true];
    } catch (RuntimeException $e) {
        error_log('[correo] fallo SMTP: ' . $e->getMessage());
        fclose($sock);
        return ['ok' => false, 'error' => 'No se pudo enviar el correo. Intenta más tarde.'];
    }
}

// Envía una línea (o null para solo leer) y valida el código de respuesta.
// Las respuestas del servidor no incluyen la clave: solo código y texto.
function correoSmtpCmd($sock, ?string $linea, array $codigosOk): void {
    if ($linea !== null) {
        fwrite($sock, $linea . "\r\n");
    }
    $resp = '';
    do {
        $parte = fgets($sock, 1024);
        if ($parte === false) {
            throw new RuntimeException('El servidor SMTP cerró la conexión');
        }
        $resp .= $parte;
    } while (isset($parte[3]) && $parte[3] === '-');   // "250-..." sigue; "250 ..." termina
    $codigo = (int) substr($parte, 0, 3);
    if (!in_array($codigo, $codigosOk, true)) {
        throw new RuntimeException("SMTP respondió $codigo: " . trim($resp));
    }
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
