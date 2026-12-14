<?php
// ============================================================
// IDENTIDAD — Funciones puras: DNI de archivo y coincidencia de nombre
// ============================================================
require_once __DIR__ . '/puntos.php';

// DNI tal como viene en el archivo del CRM. Los numéricos de 6–7 dígitos
// (Excel pierde el cero inicial) se completan a 8. Devuelve null si es inválido.
function crmNormalizarDniArchivo(string $raw): ?array {
    $dni = normalizarDocumento($raw);
    $completado = false;
    if (preg_match('/^\d{6,7}$/', $dni)) {
        $dni = str_pad($dni, 8, '0', STR_PAD_LEFT);
        $completado = true;
    }
    if (!documentoValido($dni)) return null;
    return ['dni' => $dni, 'completado' => $completado];
}

// Palabras únicas del nombre: mayúsculas, sin tildes, solo alfanuméricos.
function nombrePalabras(string $nombre): array {
    $n = mb_strtoupper($nombre, 'UTF-8');
    $n = strtr($n, [
        'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A',
        'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
        'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
        'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O',
        'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U',
        'Ñ' => 'N',
    ]);
    $n = preg_replace('/[^A-Z0-9]+/', ' ', $n);
    $palabras = preg_split('/\s+/', trim($n), -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_unique($palabras));
}

// Coincide si comparten al menos 2 palabras y cubren >= 60% de las del CRM.
function coincidenciaNombre(string $nombreWeb, string $nombreCrm): array {
    $web = nombrePalabras($nombreWeb);
    $crm = nombrePalabras($nombreCrm);
    if (!$crm) return ['puntaje' => 0, 'coincide' => false];
    $compartidas = count(array_intersect($web, $crm));
    $puntaje = (int) round($compartidas / count($crm) * 100);
    return ['puntaje' => $puntaje, 'coincide' => $compartidas >= 2 && $puntaje >= 60];
}

// ============================================================
// ALTA DE CLIENTES — validación + BD centralizadas (web y CRM)
// ============================================================
const CLIENTE_ERR_DNI_DUP   = 'Ya existe una cuenta con ese DNI. Inicia sesión o recupera tu acceso.';
const CLIENTE_ERR_EMAIL_DUP = 'Ya existe una cuenta con ese correo electrónico.';

// Traduce una violación de unicidad (23505) al mensaje que corresponde.
function clienteErrorUnico(PDOException $e): ?string {
    if ((string) $e->getCode() !== '23505') return null;
    return stripos($e->getMessage(), 'clientes_dni_unico') !== false ? CLIENTE_ERR_DNI_DUP : CLIENTE_ERR_EMAIL_DUP;
}

// Validación de los datos de una cuenta web, reutilizable ANTES de hablar con el ERP.
// Devuelve null si todo está bien, o el mensaje de error del primer problema.
// Mismas reglas que clienteRegistrar(). $d: nombre, dni, email, celular, password (y password2).
function clienteValidarDatos(array $d): ?string {
    $nombre  = trim($d['nombre'] ?? '');
    $dni     = normalizarDocumento($d['dni'] ?? '');
    $email   = trim($d['email'] ?? '');
    $celular = preg_replace('/[\s.\-()]+/', '', (string) ($d['celular'] ?? ''));
    $pass    = $d['password'] ?? '';

    if (!$nombre || !$dni || !$email || !$celular || !$pass) {
        return 'Completa todos los campos requeridos.';
    }
    if (!documentoValido($dni)) {
        return 'Ingresa un DNI de 8 dígitos o un carné de extranjería válido.';
    }
    if (!preg_match('/^\+?\d{9,15}$/', $celular)) {
        return 'Ingresa un número de celular válido.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'El correo electrónico no es válido.';
    }
    if (strlen($pass) < 6) {
        return 'La contraseña debe tener al menos 6 caracteres.';
    }
    if (isset($d['password2']) && $pass !== $d['password2']) {
        return 'Las contraseñas no coinciden.';
    }
    return null;
}

// Crea la cuenta web. $d: nombre, apellidos, dni, email, celular, direccion,
// distrito, ciudad, password (y opcional password2, que debe coincidir).
// Devuelve ['ok'=>true,'cliente'=>fila] o ['ok'=>false,'error'=>mensaje].
function clienteRegistrar(PDO $pdo, array $d): array {
    $nombre    = trim($d['nombre'] ?? '');
    $apellidos = trim($d['apellidos'] ?? '');
    $dni       = normalizarDocumento($d['dni'] ?? '');
    $email     = trim($d['email'] ?? '');
    // "987-654-321", "(01) 987 6543": se quitan espacios, guiones, puntos y paréntesis
    $celular   = preg_replace('/[\s.\-()]+/', '', (string) ($d['celular'] ?? ''));
    $direccion = trim($d['direccion'] ?? '');
    $distrito  = trim($d['distrito'] ?? '');
    $ciudad    = trim($d['ciudad'] ?? 'Lima');
    $pass      = $d['password'] ?? '';

    $errorDatos = clienteValidarDatos($d);
    if ($errorDatos !== null) {
        return ['ok' => false, 'error' => $errorDatos];
    }

    $existe = $pdo->prepare('SELECT 1 FROM clientes WHERE email = ?');
    $existe->execute([$email]);
    if ($existe->fetch()) return ['ok' => false, 'error' => CLIENTE_ERR_EMAIL_DUP];
    $existeDni = $pdo->prepare("SELECT 1 FROM clientes WHERE UPPER(regexp_replace(dni, '[\s.\-]', '', 'g')) = ?");
    $existeDni->execute([$dni]);
    if ($existeDni->fetch()) return ['ok' => false, 'error' => CLIENTE_ERR_DNI_DUP];

    // Apellidos separados (formulario de registro). Si no vienen, queda el campo único "apellidos".
    $apPaterno = trim((string) ($d['apellido_paterno'] ?? ''));
    $apMaterno = trim((string) ($d['apellido_materno'] ?? ''));
    if ($apPaterno !== '') $apellidos = trim($apPaterno . ' ' . $apMaterno);
    $fechaNac  = $d['fecha_nacimiento'] ?? null;
    $codigoErp = $d['codigo_erp'] ?? null;

    try {
        $ins = $pdo->prepare('
            INSERT INTO clientes (nombre, apellidos, dni, email, celular, direccion, distrito, ciudad, password_hash,
                                  apellido_paterno, apellido_materno, fecha_nacimiento, codigo_erp)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING *
        ');
        $ins->execute([$nombre, $apellidos, $dni, $email, $celular, $direccion, $distrito, $ciudad, password_hash($pass, PASSWORD_DEFAULT),
                       $apPaterno ?: null, $apMaterno ?: null, $fechaNac ?: null, $codigoErp ?: null]);
        $cliente = $ins->fetch();
    } catch (PDOException $e) {
        $msg = clienteErrorUnico($e);
        if ($msg === null) throw $e;
        return ['ok' => false, 'error' => $msg];
    }

    // Compras previas en tienda física con este DNI: se acreditan al afiliarse
    acreditarComprasPendientes($pdo, (int) $cliente['id'], $dni);
    if (function_exists('crmVincularCliente')) {
        crmVincularCliente($pdo, (int) $cliente['id'], $dni, trim($nombre . ' ' . $apellidos));
    }
    return ['ok' => true, 'cliente' => $cliente];
}

// "Crear cuenta" al pagar (api crear_pedido): mismo alta que el registro, con su
// DNI normalizado y único, compras previas y vínculo con el padrón CRM.
// $c: email, password, nombre, apellidos, celular, dni (como los envía checkout.php).
function clienteRegistrarCheckout(PDO $pdo, array $c): array {
    if (trim((string) ($c['email'] ?? '')) === '' || strlen((string) ($c['password'] ?? '')) < 6) {
        return ['ok' => false, 'error' => 'Datos de cuenta inválidos.'];
    }
    return clienteRegistrar($pdo, [
        'nombre'    => (string) ($c['nombre'] ?? ''),
        'apellidos' => (string) ($c['apellidos'] ?? ''),
        'dni'       => (string) ($c['dni'] ?? ''),
        'email'     => (string) ($c['email'] ?? ''),
        'celular'   => (string) ($c['celular'] ?? ''),
        'password'  => (string) ($c['password'] ?? ''),
    ]);
}

// Completa el DNI de una cuenta que no lo tiene. Mismo contrato que clienteRegistrar();
// en caso de éxito añade 'acreditados' (puntos acreditados por compras previas).
function clienteAsignarDni(PDO $pdo, int $clienteId, string $dni): array {
    $dni = normalizarDocumento($dni);
    $actual = $pdo->prepare('SELECT * FROM clientes WHERE id = ?');
    $actual->execute([$clienteId]);
    $fila = $actual->fetch();
    if (!$fila) return ['ok' => false, 'error' => 'Cuenta no encontrada.'];
    if ($fila['activo'] !== true) {
        return ['ok' => false, 'error' => 'Esta cuenta está desactivada: no se puede registrar un DNI.'];
    }
    if (trim((string) $fila['dni']) !== '') {
        return ['ok' => false, 'error' => 'Tu cuenta ya tiene un DNI registrado.'];
    }
    if (!documentoValido($dni)) {
        return ['ok' => false, 'error' => 'Ingresa un DNI de 8 dígitos o un carné de extranjería válido.'];
    }
    $otro = $pdo->prepare("SELECT 1 FROM clientes WHERE UPPER(regexp_replace(dni, '[\s.\-]', '', 'g')) = ? AND id <> ?");
    $otro->execute([$dni, $clienteId]);
    if ($otro->fetchColumn()) return ['ok' => false, 'error' => 'Ese DNI ya está registrado en otra cuenta.'];

    try {
        $pdo->prepare('UPDATE clientes SET dni = ? WHERE id = ?')->execute([$dni, $clienteId]);
    } catch (PDOException $e) {
        if (clienteErrorUnico($e) === null) throw $e;
        return ['ok' => false, 'error' => 'Ese DNI ya está registrado en otra cuenta.'];
    }
    $acreditados = acreditarComprasPendientes($pdo, $clienteId, $dni);
    if (function_exists('crmVincularCliente')) {
        crmVincularCliente($pdo, $clienteId, $dni, trim($fila['nombre'] . ' ' . ($fila['apellidos'] ?? '')));
    }
    $fila['dni'] = $dni;
    return ['ok' => true, 'cliente' => $fila, 'acreditados' => (int) $acreditados];
}

// Activa o desactiva una cuenta desde el panel (admin/api.php toggle_cliente).
// Una cuenta anonimizada (anonimizarCliente) no se puede reactivar.
function clienteCambiarActivo(PDO $pdo, int $clienteId, bool $activo): array {
    $st = $pdo->prepare('SELECT email FROM clientes WHERE id = ?');
    $st->execute([$clienteId]);
    $email = $st->fetchColumn();
    if ($email === false) return ['ok' => false, 'error' => 'Cliente no encontrado.'];
    if ($activo && preg_match('/^anonimizado-\d+@invalid\.local$/i', (string) $email)) {
        return ['ok' => false, 'error' => 'Esta cuenta fue anonimizada: no se puede reactivar.'];
    }
    $pdo->prepare('UPDATE clientes SET activo = ? WHERE id = ?')->execute([$activo ? 't' : 'f', $clienteId]);
    return ['ok' => true];
}

// Pedido de eliminación del titular (spec §8): borra los datos personales de la
// cuenta y la desactiva. Los movimientos de puntos se conservan. Las filas del
// padrón CRM vinculadas (de cualquier tienda) se desvinculan y pierden la
// validación: vuelven a `sin_cuenta` con constancia en nota_validacion y en la
// bitácora. crm_saldos no se toca: lo acreditado sigue pagado a esta cuenta, así
// que si la persona vuelve a registrarse con su DNI no lo cobra de nuevo y lo
// retenido o futuro espera una validación nueva. Solo un usuario `admin`.
// Lanza RuntimeException (mensaje para el panel) si no procede.
function anonimizarCliente(PDO $pdo, int $clienteId, int $adminId): void {
    $propia = !$pdo->inTransaction();
    if ($propia) $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT rol FROM admin_usuarios WHERE id = ? AND tienda_id = ? AND activo = TRUE');
        $st->execute([$adminId, TIENDA_ID]);
        if ($st->fetchColumn() !== 'admin') throw new RuntimeException('No tienes permiso: solo un administrador puede anonimizar una cuenta.');

        // Espera a una carga del CRM en curso (que puede acreditar a esta cuenta)
        $pdo->exec('LOCK TABLE crm_cargas IN SHARE MODE');
        $st = $pdo->prepare('SELECT id, email, puntos_saldo FROM clientes WHERE id = ? FOR UPDATE');
        $st->execute([$clienteId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) throw new RuntimeException('Cliente no encontrado.');
        $emailAnonimo = "anonimizado-$clienteId@invalid.local";
        if ($c['email'] === $emailAnonimo) throw new RuntimeException('Esta cuenta ya fue anonimizada.');

        $pdo->prepare("UPDATE clientes SET nombre = 'Cliente anonimizado', apellidos = '', celular = '', direccion = '', distrito = '',
                dni = '', email = ?, password_hash = ?, activo = FALSE WHERE id = ?")
            ->execute([$emailAnonimo, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $clienteId]);

        $ahora = $pdo->query("SELECT to_char(NOW(), 'YYYY-MM-DD HH24:MI')")->fetchColumn();
        $st = $pdo->prepare('SELECT id, tienda_id, estado, validado_por, validado_at, nota_validacion
            FROM crm_clientes WHERE cliente_id = ? ORDER BY id FOR UPDATE');
        $st->execute([$clienteId]);
        $filas = $st->fetchAll(PDO::FETCH_ASSOC);
        $upd = $pdo->prepare("UPDATE crm_clientes SET cliente_id = NULL, estado = 'sin_cuenta', coincidencia_nombre = NULL,
                validado_por = NULL, validado_at = NULL, nota_validacion = ?, updated_at = NOW() WHERE id = ?");
        // Evento en la bitácora de la tienda de cada fila
        $ev = $pdo->prepare("INSERT INTO auditoria_eventos (tienda_id, admin_id, accion, entidad, entidad_id, detalle)
            VALUES (?, ?, 'crm_desvincular', 'crm_cliente', ?, ?)");
        foreach ($filas as $f) {
            $validadoPor = $f['validado_por'] === null ? null : (int) $f['validado_por'];
            $linea = sprintf('Cuenta anonimizada el %s por admin #%d: la cuenta #%d se desvinculó (estado anterior %s%s).',
                $ahora, $adminId, $clienteId, $f['estado'],
                $validadoPor ? "; validado por admin #$validadoPor el " . $f['validado_at'] : '');
            $upd->execute([trim($f['nota_validacion'] . "\n" . $linea), $f['id']]);
            $ev->execute([(int) $f['tienda_id'], $adminId, (int) $f['id'], json_encode([
                'motivo' => 'anonimizacion', 'cliente_anterior' => $clienteId, 'estado_anterior' => $f['estado'],
                'validado_por_anterior' => $validadoPor, 'validado_at_anterior' => $f['validado_at'],
            ], JSON_UNESCAPED_UNICODE)]);
        }

        // Sin datos personales: solo ids y saldo
        registrarEvento($pdo, $adminId, 'cliente_anonimizar', 'cliente', $clienteId, [
            'crm_clientes' => array_map(fn($f) => (int) $f['id'], $filas), 'puntos_saldo' => (int) $c['puntos_saldo'],
        ]);

        if ($propia) $pdo->commit();
    } catch (Throwable $e) {
        if ($propia && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Bitácora (solo inserción). $detalle se guarda como JSON.
function registrarEvento(PDO $pdo, ?int $adminId, string $accion, string $entidad, ?int $entidadId, array $detalle = []): void {
    $pdo->prepare('INSERT INTO auditoria_eventos (tienda_id, admin_id, accion, entidad, entidad_id, detalle) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([TIENDA_ID, $adminId, $accion, $entidad, $entidadId, json_encode($detalle, JSON_UNESCAPED_UNICODE)]);
}
