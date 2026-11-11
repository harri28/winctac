<?php
// ============================================================
// CRM — Padrón de clientes del CRM y saldo inicial de puntos por DNI
// (spec docs/superpowers/specs/2026-11-11-clientes-crm-puntos-design.md)
//
// Cada carga (archivo hoy, API mañana) es una instantánea del importe
// acumulado por DNI a una fecha de corte. Se otorgan puntos solo por la
// diferencia frente a la instantánea vigente, como tramos de crm_saldos que
// quedan `retenido` hasta validar la identidad (o se acreditan al momento si
// el DNI ya está `validado`). Toda consulta filtra por TIENDA_ID.
// ============================================================
require_once __DIR__ . '/identidad.php';
require_once __DIR__ . '/erp_sync.php';

// ── Lectura del archivo ──────────────────────────────────────

// Recibe las filas crudas de erpLeerArchivo() y ubica las columnas por su
// encabezado. Devuelve ['filas' => [[fila, codigo, dni_raw, nombre, importe_raw]],
// 'error' => ?string]. `fila` es el número de fila del archivo (1 = primera).
function crmMapearArchivo(array $filasCrudas): array {
    $reglas = [
        'codigo'  => '/^(codigo|cod cliente)$/',
        'dni'     => '/^(dni|documento|nro documento)$/',
        'nombre'  => '/^nombre/',
        'importe' => '/^(importe|monto|total)/',
    ];
    $etiquetas = ['dni' => 'DNI', 'nombre' => 'Nombre', 'importe' => 'Importe'];

    $idxEnc = null;
    $mapa = [];
    foreach (array_slice($filasCrudas, 0, 20, true) as $i => $fila) {
        $m = [];
        foreach ($fila as $col => $celda) {
            $h = erpNormalizar((string) $celda);
            if ($h === '') continue;
            foreach ($reglas as $campo => $patron) {
                if (!isset($m[$campo]) && preg_match($patron, $h)) { $m[$campo] = $col; break; }
            }
        }
        if (isset($m['dni'])) { $idxEnc = $i; $mapa = $m; break; }
    }
    if ($idxEnc === null) {
        return ['filas' => [], 'error' => 'No se encontró la columna "DNI" en las primeras filas del archivo.'];
    }
    $faltan = array_values(array_diff_key($etiquetas, $mapa));
    if ($faltan) {
        return ['filas' => [], 'error' => 'Faltan columnas en el archivo: ' . implode(', ', $faltan) . '.'];
    }

    $filas = [];
    foreach ($filasCrudas as $i => $fila) {
        if ($i <= $idxEnc) continue;
        $v = fn(string $campo) => isset($mapa[$campo]) ? trim((string) ($fila[$mapa[$campo]] ?? '')) : '';
        $item = ['fila' => $i + 1, 'codigo' => $v('codigo'), 'dni_raw' => $v('dni'), 'nombre' => $v('nombre'), 'importe_raw' => $v('importe')];
        if ($item['codigo'] === '' && $item['dni_raw'] === '' && $item['nombre'] === '' && $item['importe_raw'] === '') continue;
        $filas[] = $item;
    }
    return ['filas' => $filas, 'error' => null];
}

// ── Validación por fila (pura, sin BD) ───────────────────────

// Devuelve ['validas' => [dni => [codigo, nombre, importe, fila]], 'errores' => [..], 'advertencias' => [..]].
// Ojo: PHP convierte las claves numéricas ("41234567") en int; usar (string) $dni.
// Un DNI repetido en el archivo es error en todas sus filas (no se adivina cuál vale).
function crmPrepararCarga(array $filas): array {
    $res = ['validas' => [], 'errores' => [], 'advertencias' => []];

    $norm = [];
    $porDni = [];
    foreach ($filas as $k => $f) {
        $raw = trim((string) ($f['dni_raw'] ?? ''));
        // Número de Excel exportado como "41234567.0"
        if (preg_match('/^\d+\.0+$/', $raw)) $raw = preg_replace('/\.0+$/', '', $raw);
        $norm[$k] = $raw === '' ? null : crmNormalizarDniArchivo($raw);
        if ($norm[$k] !== null) $porDni[$norm[$k]['dni']][] = (int) ($f['fila'] ?? 0);
    }

    foreach ($filas as $k => $f) {
        $n = (int) ($f['fila'] ?? 0);
        $raw = trim((string) ($f['dni_raw'] ?? ''));
        $d = $norm[$k];
        if ($d === null) {
            $res['errores'][] = $raw === '' ? "Fila $n: sin DNI" : "Fila $n: DNI \"$raw\" inválido (debe tener 8 dígitos, o 9 a 12 caracteres si es carné de extranjería)";
            continue;
        }
        $dni = $d['dni'];
        if (count($porDni[$dni]) > 1) {
            $res['errores'][] = "Fila $n: DNI $dni repetido en el archivo (filas " . implode(', ', $porDni[$dni]) . '); no se cargó ninguna';
            continue;
        }
        $importe = erpNumero($f['importe_raw'] ?? null);
        if ($importe === null || round($importe, 2) <= 0) {
            $res['errores'][] = "Fila $n (DNI $dni): importe \"" . trim((string) ($f['importe_raw'] ?? '')) . '" inválido; debe ser un número mayor que 0';
            continue;
        }
        $nombre = mb_substr(trim((string) ($f['nombre'] ?? '')), 0, 200);
        if ($d['completado']) $res['advertencias'][] = "Fila $n: DNI $raw completado con ceros a $dni";
        if ($nombre === '') $res['advertencias'][] = "Fila $n (DNI $dni): sin nombre";
        $res['validas'][$dni] = [
            'codigo'  => mb_substr(trim((string) ($f['codigo'] ?? '')), 0, 50),
            'nombre'  => $nombre,
            'importe' => round($importe, 2),
            'fila'    => $n,
        ];
    }
    return $res;
}

// ── Aplicar una carga ────────────────────────────────────────

// Importe en céntimos (entero exacto) para comparar y calcular puntos sin
// errores de coma flotante.
function crmCentimos($importe): int {
    return (int) round((float) $importe * 100);
}

// Puntos de un tramo = floor(importe_delta × puntos_por_sol), en aritmética entera.
function crmPuntosTramo(int $deltaCentimos, int $ratioCentimos): int {
    return intdiv($deltaCentimos * $ratioCentimos, 10000);
}

// $validas: salida de crmPrepararCarga()['validas'].
// $meta: origen ('archivo'|'api'), referencia, sha256, fecha_corte (Y-m-d), admin_id,
//        errores y advertencias (listas de texto, se guardan en el detalle).
// $simular = true calcula todo dentro de la transacción y hace rollback (vista previa).
// Lanza RuntimeException (mensaje para el admin) si la carga no procede.
function crmAplicarCarga(PDO $pdo, array $validas, array $meta, bool $simular): array {
    $origen = (string) ($meta['origen'] ?? 'archivo');
    $sha256 = strtolower(trim((string) ($meta['sha256'] ?? '')));
    $corte  = (string) ($meta['fecha_corte'] ?? '');
    $adminId = isset($meta['admin_id']) ? (int) $meta['admin_id'] : null;
    $errores = array_values($meta['errores'] ?? []);
    $advertencias = array_values($meta['advertencias'] ?? []);

    if (!in_array($origen, ['archivo', 'api'], true)) throw new RuntimeException('Origen de carga no válido.');
    if (!preg_match('/^[0-9a-f]{64}$/', $sha256)) throw new RuntimeException('Falta la huella (sha256) del archivo.');
    $dt = DateTime::createFromFormat('!Y-m-d', $corte);
    if (!$dt || $dt->format('Y-m-d') !== $corte) throw new RuntimeException('Indica una fecha de corte válida.');
    if (!$validas) throw new RuntimeException('El archivo no tiene filas válidas para cargar.');

    // Revalidar las filas: pueden venir de la sesión (vista previa) o de la API.
    $filas = [];
    foreach ($validas as $dni => $v) {
        $dni = (string) $dni;
        $cent = crmCentimos($v['importe'] ?? 0);
        if (!documentoValido($dni) || $cent <= 0) throw new RuntimeException("Fila con DNI o importe inválido ($dni): vuelve a generar la vista previa.");
        $filas[$dni] = ['codigo' => (string) ($v['codigo'] ?? ''), 'nombre' => (string) ($v['nombre'] ?? ''), 'centimos' => $cent];
    }

    $res = [
        'carga_id' => null, 'nuevos' => 0, 'aumentos' => 0, 'sin_cambios' => 0, 'disminuciones' => 0,
        'acreditados_directo' => 0, 'vinculados' => 0, 'importe_total' => 0.0, 'puntos_generados' => 0,
    ];
    $disminuidos = [];

    $pdo->beginTransaction();
    try {
        // Serializa las cargas de todas las tiendas: la huella y el corte se
        // comprueban aquí, ya con el bloqueo, para que una vista previa vieja
        // no se aplique tras otra carga posterior.
        $pdo->exec('LOCK TABLE crm_cargas IN SHARE ROW EXCLUSIVE MODE');

        $cfg = $pdo->prepare('SELECT puntos_activo, puntos_por_sol FROM config WHERE id = ?');
        $cfg->execute([TIENDA_ID]);
        $cfg = $cfg->fetch();
        if (!$cfg || !$cfg['puntos_activo']) {
            throw new RuntimeException('El programa de puntos está desactivado: actívalo antes de cargar el CRM.');
        }
        $ratioCent = crmCentimos($cfg['puntos_por_sol']);
        if ($ratioCent <= 0) throw new RuntimeException('Los puntos por sol deben ser mayores que 0 para cargar el CRM.');

        $st = $pdo->prepare('SELECT created_at FROM crm_cargas WHERE tienda_id = ? AND sha256 = ?');
        $st->execute([TIENDA_ID, $sha256]);
        if ($cuando = $st->fetchColumn()) {
            throw new RuntimeException('Este archivo ya se cargó antes (misma huella, ' . date('d/m/Y H:i', strtotime($cuando)) . ').');
        }
        $st = $pdo->prepare('SELECT MAX(fecha_corte) FROM crm_cargas WHERE tienda_id = ?');
        $st->execute([TIENDA_ID]);
        $ultimo = $st->fetchColumn();
        if ($ultimo && $corte <= $ultimo) {
            throw new RuntimeException('La fecha de corte debe ser posterior a la de la última carga ('
                . date('d/m/Y', strtotime($ultimo)) . ').');
        }

        $ins = $pdo->prepare('INSERT INTO crm_cargas (tienda_id, origen, referencia, sha256, fecha_corte, puntos_por_sol, admin_id, detalle)
            VALUES (?, ?, ?, ?, ?, ?, ?, \'\') RETURNING id');
        $ins->execute([TIENDA_ID, $origen, mb_substr((string) ($meta['referencia'] ?? ''), 0, 200), $sha256, $corte, $cfg['puntos_por_sol'], $adminId]);
        $cargaId = (int) $ins->fetchColumn();

        // Padrón vigente de la tienda, bloqueado contra validaciones simultáneas
        $existentes = [];
        $st = $pdo->prepare('SELECT id, dni, crm_codigo, nombre_crm, importe_acumulado, cliente_id, estado
            FROM crm_clientes WHERE tienda_id = ? FOR UPDATE');
        $st->execute([TIENDA_ID]);
        foreach ($st as $c) $existentes[$c['dni']] = $c;

        $insCliente = $pdo->prepare('INSERT INTO crm_clientes (tienda_id, dni, crm_codigo, nombre_crm, importe_acumulado, ultima_carga_id,
            cliente_id, estado, coincidencia_nombre) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id');
        // DNI nuevo en el padrón cuya cuenta web ya existe (se registró antes de la carga)
        $buscarCuenta = $pdo->prepare('SELECT id, nombre, apellidos FROM clientes WHERE dni = ?');
        $updImporte = $pdo->prepare('UPDATE crm_clientes SET crm_codigo = ?, nombre_crm = ?, importe_acumulado = ?, ultima_carga_id = ?, updated_at = NOW()
            WHERE id = ? AND tienda_id = ?');
        $updDatos = $pdo->prepare('UPDATE crm_clientes SET crm_codigo = ?, nombre_crm = ?, updated_at = NOW() WHERE id = ? AND tienda_id = ?');
        $updAlerta = $pdo->prepare('UPDATE crm_clientes SET crm_codigo = ?, nombre_crm = ?, alerta = ?, updated_at = NOW() WHERE id = ? AND tienda_id = ?');
        $insTramo = $pdo->prepare('INSERT INTO crm_saldos (crm_cliente_id, carga_id, importe_delta, puntos) VALUES (?, ?, ?, ?) RETURNING id');

        $totalCent = 0;
        foreach ($filas as $dni => $f) {
            $dni = (string) $dni;
            $totalCent += $f['centimos'];
            $importe = number_format($f['centimos'] / 100, 2, '.', '');
            $c = $existentes[$dni] ?? null;

            if (!$c) {
                $buscarCuenta->execute([$dni]);
                $cuenta = $buscarCuenta->fetch();
                $v = $cuenta ? crmEstadoPorNombre(trim($cuenta['nombre'] . ' ' . ($cuenta['apellidos'] ?? '')), $f['nombre'])
                             : ['estado' => 'sin_cuenta', 'puntaje' => null];
                $insCliente->execute([TIENDA_ID, $dni, $f['codigo'], $f['nombre'], $importe, $cargaId,
                    $cuenta ? (int) $cuenta['id'] : null, $v['estado'], $v['puntaje']]);
                $crmClienteId = (int) $insCliente->fetchColumn();
                $res['nuevos']++;
                if ($cuenta) {
                    // Vinculada, pero los tramos siguen retenidos hasta validar la identidad
                    $res['vinculados']++;
                    registrarEvento($pdo, $adminId, 'crm_vinculo', 'crm_cliente', $crmClienteId, [
                        'cliente_id' => (int) $cuenta['id'], 'estado' => $v['estado'], 'coincidencia' => $v['puntaje'],
                        'origen' => 'carga', 'carga_id' => $cargaId,
                    ]);
                }
                $delta = $f['centimos'];
            } else {
                $crmClienteId = (int) $c['id'];
                $vigente = crmCentimos($c['importe_acumulado']);
                $delta = $f['centimos'] - $vigente;
                if ($delta === 0) {
                    if ($f['codigo'] !== $c['crm_codigo'] || $f['nombre'] !== $c['nombre_crm']) {
                        $updDatos->execute([$f['codigo'], $f['nombre'], $crmClienteId, TIENDA_ID]);
                    }
                    $res['sin_cambios']++;
                    continue;
                }
                if ($delta < 0) {
                    // No se quitan puntos ni baja la instantánea vigente (la suma de
                    // tramos sigue igual al importe acumulado): queda para revisión.
                    $alerta = sprintf('Importe menor en la carga #%d (corte %s): S/ %s recibido frente a S/ %s vigente. No se quitaron puntos; revisar y ajustar con motivo si corresponde.',
                        $cargaId, $corte, $importe, number_format($vigente / 100, 2, '.', ''));
                    $updAlerta->execute([$f['codigo'], $f['nombre'], $alerta, $crmClienteId, TIENDA_ID]);
                    $res['disminuciones']++;
                    if (count($disminuidos) < 1000) $disminuidos[] = ['dni' => $dni, 'vigente' => $vigente / 100, 'recibido' => $f['centimos'] / 100];
                    continue;
                }
                $updImporte->execute([$f['codigo'], $f['nombre'], $importe, $cargaId, $crmClienteId, TIENDA_ID]);
                $res['aumentos']++;
            }

            $puntos = crmPuntosTramo($delta, $ratioCent);
            $insTramo->execute([$crmClienteId, $cargaId, number_format($delta / 100, 2, '.', ''), $puntos]);
            $saldoId = (int) $insTramo->fetchColumn();
            $res['puntos_generados'] += $puntos;

            // Identidad ya verificada: el tramo nuevo se acredita al momento
            if ($c && $c['estado'] === 'validado' && $c['cliente_id']) {
                crmAcreditarTramo($pdo, $saldoId, (int) $c['cliente_id'], $adminId);
                $res['acreditados_directo']++;
            }
        }
        $res['importe_total'] = round($totalCent / 100, 2);

        $detalle = [
            'errores' => array_slice($errores, 0, 1000),
            'advertencias' => array_slice($advertencias, 0, 1000),
            'disminuciones' => $disminuidos,
        ];
        $pdo->prepare('UPDATE crm_cargas SET filas_leidas = ?, filas_validas = ?, nuevos = ?, aumentos = ?, sin_cambios = ?, disminuciones = ?,
            errores = ?, importe_total = ?, puntos_generados = ?, detalle = ? WHERE id = ? AND tienda_id = ?')
            ->execute([(int) ($meta['filas_leidas'] ?? count($filas) + count($errores)), count($filas), $res['nuevos'], $res['aumentos'],
                $res['sin_cambios'], $res['disminuciones'], count($errores), number_format($res['importe_total'], 2, '.', ''),
                $res['puntos_generados'], json_encode($detalle, JSON_UNESCAPED_UNICODE), $cargaId, TIENDA_ID]);

        // Desde la primera carga, las compras de tienda solo llegan por el CRM
        $pdo->prepare("UPDATE config SET fuente_compras_tienda = 'crm' WHERE id = ?")->execute([TIENDA_ID]);

        registrarEvento($pdo, $adminId, 'crm_carga', 'crm_carga', $cargaId, [
            'origen' => $origen, 'referencia' => (string) ($meta['referencia'] ?? ''), 'sha256' => $sha256, 'fecha_corte' => $corte,
            'nuevos' => $res['nuevos'], 'aumentos' => $res['aumentos'], 'sin_cambios' => $res['sin_cambios'],
            'disminuciones' => $res['disminuciones'], 'errores' => count($errores), 'acreditados_directo' => $res['acreditados_directo'],
            'vinculados' => $res['vinculados'],
            'importe_total' => $res['importe_total'], 'puntos_generados' => $res['puntos_generados'],
        ]);

        if ($simular) {
            $pdo->rollBack();
        } else {
            $pdo->commit();
            $res['carga_id'] = $cargaId;
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $res;
}

// Acredita un tramo `retenido` a la cuenta vinculada: movimiento saldo_crm,
// tramo `acreditado` y saldo del cliente. No abre transacción: la abre el
// llamador (carga o validación) para que todo quede en una sola.
function crmAcreditarTramo(PDO $pdo, int $saldoId, int $clienteId, ?int $adminId): int {
    if (!$pdo->inTransaction()) throw new RuntimeException('crmAcreditarTramo requiere una transacción abierta.');

    $st = $pdo->prepare('SELECT s.id, s.puntos, s.estado, cc.cliente_id, cg.fecha_corte
        FROM crm_saldos s
        JOIN crm_clientes cc ON cc.id = s.crm_cliente_id
        JOIN crm_cargas cg ON cg.id = s.carga_id
        WHERE s.id = ? AND cc.tienda_id = ? AND cg.tienda_id = ?
        FOR UPDATE OF s');
    $st->execute([$saldoId, TIENDA_ID, TIENDA_ID]);
    $t = $st->fetch();
    if (!$t) throw new RuntimeException('Tramo de saldo CRM no encontrado.');
    if ($t['estado'] !== 'retenido') throw new RuntimeException('El tramo de saldo CRM ya no está retenido (estado: ' . $t['estado'] . ').');
    if ((int) $t['cliente_id'] !== $clienteId) throw new RuntimeException('El tramo de saldo CRM no corresponde a esa cuenta.');

    $puntos = (int) $t['puntos'];
    $mov = $pdo->prepare("INSERT INTO puntos_movimientos (cliente_id, tipo, puntos, nota, admin_id, crm_saldo_id)
        VALUES (?, 'saldo_crm', ?, ?, ?, ?) RETURNING id");
    $mov->execute([$clienteId, $puntos, 'Saldo CRM al ' . $t['fecha_corte'], $adminId, $saldoId]);
    $movId = (int) $mov->fetchColumn();

    $pdo->prepare("UPDATE crm_saldos SET estado = 'acreditado', movimiento_id = ? WHERE id = ?")->execute([$movId, $saldoId]);
    $pdo->prepare('UPDATE clientes SET puntos_saldo = puntos_saldo + ? WHERE id = ?')->execute([$puntos, $clienteId]);
    return $puntos;
}

// ── Vínculo con la cuenta web (registro y "completar DNI") ───

// Único texto que ve el cliente mientras su saldo CRM espera validación:
// nunca montos ni puntos (spec 4.7 y 6.3).
const CRM_MSG_CLIENTE = 'Tienes compras registradas en nuestra tienda. Acércate con tu DNI para activarlas.';

// Estado al vincular: por_validar si el nombre coincide (6.2), si no en_revision.
function crmEstadoPorNombre(string $nombreWeb, string $nombreCrm): array {
    $c = coincidenciaNombre($nombreWeb, $nombreCrm);
    return ['estado' => $c['coincide'] ? 'por_validar' : 'en_revision', 'puntaje' => $c['puntaje']];
}

// Vincula la cuenta $clienteId con su fila del padrón (mismo DNI normalizado, TIENDA_ID).
//  - sin_cuenta → guarda cliente_id y coincidencia, pasa a por_validar / en_revision.
//  - fila de otra cuenta que ya no conserva ese DNI (titular anonimizado), en
//    cualquier estado → se revincula como un vínculo nuevo (por_validar /
//    en_revision según el nombre) y se borra la validación anterior, que queda en
//    nota_validacion y en la bitácora: nadie verificó aún a la persona nueva. Los
//    tramos no se tocan: lo acreditado sigue en la cuenta anterior y lo futuro
//    queda retenido hasta volver a validar.
//  - ya vinculada a esta misma cuenta → no cambia nada.
// Devuelve el estado de la fila vinculada a esta cuenta, o null si el DNI no está
// en el padrón (o su fila pertenece a otra cuenta). Nada se acredita aquí.
function crmVincularCliente(PDO $pdo, int $clienteId, string $dni, string $nombreWeb): ?string {
    $dni = normalizarDocumento($dni);
    if (!documentoValido($dni)) return null;

    $propia = !$pdo->inTransaction();
    if ($propia) $pdo->beginTransaction();
    try {
        // Espera a una carga en curso (SHARE ROW EXCLUSIVE): o la carga ve esta
        // cuenta y la vincula, o aquí se ve la fila nueva del padrón.
        $pdo->exec("LOCK TABLE crm_cargas IN SHARE MODE");
        $st = $pdo->prepare("SELECT cc.id, cc.estado, cc.cliente_id, cc.nombre_crm, cc.validado_por, cc.validado_at, cc.nota_validacion,
                cl.dni AS dni_cuenta
            FROM crm_clientes cc LEFT JOIN clientes cl ON cl.id = cc.cliente_id
            WHERE cc.tienda_id = ? AND cc.dni = ? FOR UPDATE OF cc");
        $st->execute([TIENDA_ID, $dni]);
        $c = $st->fetch();

        $estado = null;
        if ($c && (int) $c["cliente_id"] === $clienteId) {
            $estado = $c["estado"];
        } elseif ($c && $c["cliente_id"] === null && $c["estado"] === "sin_cuenta") {
            $v = crmEstadoPorNombre($nombreWeb, $c["nombre_crm"]);
            $pdo->prepare("UPDATE crm_clientes SET cliente_id = ?, coincidencia_nombre = ?, estado = ?, updated_at = NOW()
                WHERE id = ? AND tienda_id = ?")->execute([$clienteId, $v["puntaje"], $v["estado"], $c["id"], TIENDA_ID]);
            registrarEvento($pdo, null, "crm_vinculo", "crm_cliente", (int) $c["id"], [
                "cliente_id" => $clienteId, "estado" => $v["estado"], "coincidencia" => $v["puntaje"], "origen" => "cuenta",
            ]);
            $estado = $v["estado"];
        } elseif ($c && ($c["cliente_id"] === null || normalizarDocumento((string) $c["dni_cuenta"]) !== $dni)) {
            // Revinculación: la cuenta anterior ya no tiene este DNI (anonimizada)
            $v = crmEstadoPorNombre($nombreWeb, $c["nombre_crm"]);
            $anterior = $c["cliente_id"] === null ? null : (int) $c["cliente_id"];
            $validadoPor = $c["validado_por"] === null ? null : (int) $c["validado_por"];
            $nota = sprintf("[%s] Revinculado a la cuenta #%d (antes: %s, estado %s; validado por %s el %s). Requiere validar de nuevo.",
                date("Y-m-d H:i"), $clienteId, $anterior ? "cuenta #$anterior" : "sin cuenta", $c["estado"],
                $validadoPor ? "admin #$validadoPor" : "nadie", $c["validado_at"] ?? "—");
            $pdo->prepare("UPDATE crm_clientes SET cliente_id = ?, coincidencia_nombre = ?, estado = ?, validado_por = NULL, validado_at = NULL,
                nota_validacion = ?, updated_at = NOW() WHERE id = ? AND tienda_id = ?")
                ->execute([$clienteId, $v["puntaje"], $v["estado"], trim($c["nota_validacion"] . "\n" . $nota), $c["id"], TIENDA_ID]);
            registrarEvento($pdo, null, "crm_vinculo", "crm_cliente", (int) $c["id"], [
                "cliente_id" => $clienteId, "estado" => $v["estado"], "coincidencia" => $v["puntaje"], "origen" => "cuenta",
                "revalidacion" => true, "cliente_anterior" => $anterior, "estado_anterior" => $c["estado"],
                "validado_por_anterior" => $validadoPor, "validado_at_anterior" => $c["validado_at"],
            ]);
            $estado = $v["estado"];
        }

        if ($propia) $pdo->commit();
        return $estado;
    } catch (Throwable $e) {
        if ($propia && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Estado CRM de la cuenta (null si no está vinculada a ninguna fila del padrón).
function crmEstadoCliente(PDO $pdo, int $clienteId): ?string {
    $st = $pdo->prepare('SELECT estado FROM crm_clientes WHERE tienda_id = ? AND cliente_id = ? ORDER BY id LIMIT 1');
    $st->execute([TIENDA_ID, $clienteId]);
    $e = $st->fetchColumn();
    return $e === false ? null : (string) $e;
}

// Aviso para el cliente mientras su saldo CRM espera validación; null en otro caso.
function crmMensajeCliente(PDO $pdo, int $clienteId): ?string {
    return in_array(crmEstadoCliente($pdo, $clienteId), ['por_validar', 'en_revision'], true) ? CRM_MSG_CLIENTE : null;
}

// ── Validación en caja (spec 6.2) ────────────────────────────
//
// por_validar ──(cajero o admin ve el DNI físico)──► validado | rechazado
// en_revision ──(solo admin)───────────────────────► validado | rechazado
// rechazado   ──(solo admin, con motivo)───────────► en_revision
//
// Cada función bloquea la fila del padrón (SELECT … FOR UPDATE) dentro de una
// transacción, así dos cajas que validan a la misma persona a la vez se
// serializan: la segunda ve `validado` y falla. Si el llamador ya abrió una
// transacción se usa la suya (no se confirma aquí). Los errores son
// RuntimeException con un mensaje para mostrar en el panel.

// Etiqueta y colores (fondo, texto) de cada estado, para el panel.
const CRM_ESTADOS = [
    'sin_cuenta'  => ['Sin cuenta',  '#f1f5f9', '#475569'],
    'por_validar' => ['Por validar', '#fef9c3', '#854d0e'],
    'en_revision' => ['En revisión', '#ffedd5', '#9a3412'],
    'validado'    => ['Validado',    '#dcfce7', '#166534'],
    'rechazado'   => ['Rechazado',   '#fee2e2', '#991b1b'],
];

// Rol del usuario activo $adminId de la tienda (null si no existe o está inactivo).
function crmRolUsuario(PDO $pdo, int $adminId): ?string {
    $st = $pdo->prepare('SELECT rol FROM admin_usuarios WHERE id = ? AND tienda_id = ? AND activo = TRUE');
    $st->execute([$adminId, TIENDA_ID]);
    $rol = $st->fetchColumn();
    return $rol === false ? null : (string) $rol;
}

// Exige que $adminId sea un usuario activo de la tienda con el rol $rol.
function crmExigirRol(PDO $pdo, int $adminId, string $rol): void {
    if (!in_array($rol, ['admin', 'cajero'], true) || crmRolUsuario($pdo, $adminId) !== $rol) {
        throw new RuntimeException('No tienes permiso para esta acción.');
    }
}

// Fila del padrón (con el DNI de la cuenta vinculada), bloqueada para la transacción en curso.
function crmBloquearFila(PDO $pdo, int $crmClienteId): array {
    $st = $pdo->prepare('SELECT cc.id, cc.dni, cc.estado, cc.cliente_id, cc.validado_at, cc.nota_validacion, cl.dni AS dni_cuenta
        FROM crm_clientes cc LEFT JOIN clientes cl ON cl.id = cc.cliente_id
        WHERE cc.id = ? AND cc.tienda_id = ? FOR UPDATE OF cc');
    $st->execute([$crmClienteId, TIENDA_ID]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new RuntimeException('Cliente del CRM no encontrado.');
    return $c;
}

// Validar y rechazar: cajero solo desde por_validar; admin también desde en_revision.
function crmExigirEstadoRevisable(array $c, string $rol): void {
    $permitidos = $rol === 'admin' ? ['por_validar', 'en_revision'] : ['por_validar'];
    if (in_array($c['estado'], $permitidos, true)) return;
    switch ($c['estado']) {
        case 'validado':
            throw new RuntimeException('Este cliente ya fue validado'
                . ($c['validado_at'] ? ' el ' . date('d/m/Y H:i', strtotime($c['validado_at'])) : '') . '.');
        case 'sin_cuenta':
            throw new RuntimeException('Esta persona aún no tiene cuenta en la tienda web: debe registrarse con su DNI antes de validarla.');
        case 'en_revision':
            throw new RuntimeException('El nombre de la cuenta web no coincide con el del CRM: solo un administrador puede revisarlo.');
        case 'rechazado':
            throw new RuntimeException('Este cliente ya fue rechazado: un administrador debe reabrirlo para revisarlo de nuevo.');
    }
    throw new RuntimeException('Estado del cliente del CRM no válido para esta acción (' . $c['estado'] . ').');
}

// Agrega una línea fechada al historial de nota_validacion (nada se borra).
// La hora sale de la BD, igual que validado_at (las zonas de PHP y PostgreSQL pueden diferir).
function crmAnotar(PDO $pdo, string $historial, string $accion, string $rol, int $adminId, string $nota): string {
    $ahora = $pdo->query("SELECT to_char(NOW(), 'YYYY-MM-DD HH24:MI')")->fetchColumn();
    $linea = sprintf('[%s] %s por %s #%d%s', $ahora, $accion, $rol, $adminId, $nota !== '' ? ': ' . $nota : '');
    return trim($historial . "\n" . $linea);
}

function crmLimpiarNota(string $nota): string {
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $nota)), 0, 500);
}

// Valida la identidad (DNI físico visto en caja) y acredita a la cuenta vinculada
// todos los tramos `retenido`. Devuelve los puntos acreditados.
function crmValidar(PDO $pdo, int $crmClienteId, int $adminId, string $rol, string $nota = ''): int {
    $nota = crmLimpiarNota($nota);
    $propia = !$pdo->inTransaction();
    if ($propia) $pdo->beginTransaction();
    try {
        crmExigirRol($pdo, $adminId, $rol);
        $c = crmBloquearFila($pdo, $crmClienteId);
        crmExigirEstadoRevisable($c, $rol);
        if ($c['cliente_id'] === null) throw new RuntimeException('El cliente del CRM no tiene una cuenta web vinculada.');
        $clienteId = (int) $c['cliente_id'];
        // La cuenta que recibe los puntos debe seguir siendo la titular de este DNI
        if (normalizarDocumento((string) $c['dni_cuenta']) !== $c['dni']) {
            throw new RuntimeException('La cuenta web vinculada ya no tiene este DNI (fue anonimizada o cambiada): no se puede liberar el saldo.');
        }

        $st = $pdo->prepare("SELECT id FROM crm_saldos WHERE crm_cliente_id = ? AND estado = 'retenido' ORDER BY id");
        $st->execute([$crmClienteId]);
        $tramos = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $puntos = 0;
        foreach ($tramos as $saldoId) $puntos += crmAcreditarTramo($pdo, $saldoId, $clienteId, $adminId);

        $pdo->prepare("UPDATE crm_clientes SET estado = 'validado', validado_por = ?, validado_at = NOW(), nota_validacion = ?, updated_at = NOW()
            WHERE id = ? AND tienda_id = ?")
            ->execute([$adminId, crmAnotar($pdo, (string) $c['nota_validacion'], 'Validado', $rol, $adminId, $nota), $crmClienteId, TIENDA_ID]);
        registrarEvento($pdo, $adminId, 'crm_validar', 'crm_cliente', $crmClienteId, [
            'cliente_id' => $clienteId, 'rol' => $rol, 'estado_anterior' => $c['estado'],
            'tramos' => count($tramos), 'puntos' => $puntos, 'nota' => $nota,
        ]);

        if ($propia) $pdo->commit();
        return $puntos;
    } catch (Throwable $e) {
        if ($propia && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Rechaza la validación (el DNI físico no corresponde, no lo trajo, …). Los tramos
// siguen retenidos; solo un admin puede reabrir. La nota es obligatoria.
function crmRechazar(PDO $pdo, int $crmClienteId, int $adminId, string $rol, string $nota): void {
    $nota = crmLimpiarNota($nota);
    if ($nota === '') throw new RuntimeException('Indica el motivo del rechazo.');
    $propia = !$pdo->inTransaction();
    if ($propia) $pdo->beginTransaction();
    try {
        crmExigirRol($pdo, $adminId, $rol);
        $c = crmBloquearFila($pdo, $crmClienteId);
        crmExigirEstadoRevisable($c, $rol);

        $pdo->prepare("UPDATE crm_clientes SET estado = 'rechazado', nota_validacion = ?, updated_at = NOW() WHERE id = ? AND tienda_id = ?")
            ->execute([crmAnotar($pdo, (string) $c['nota_validacion'], 'Rechazado', $rol, $adminId, $nota), $crmClienteId, TIENDA_ID]);
        registrarEvento($pdo, $adminId, 'crm_rechazar', 'crm_cliente', $crmClienteId, [
            'cliente_id' => $c['cliente_id'] === null ? null : (int) $c['cliente_id'], 'rol' => $rol,
            'estado_anterior' => $c['estado'], 'nota' => $nota,
        ]);

        if ($propia) $pdo->commit();
    } catch (Throwable $e) {
        if ($propia && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Solo admin: un `rechazado` vuelve a `en_revision` con motivo obligatorio.
function crmReabrir(PDO $pdo, int $crmClienteId, int $adminId, string $nota): void {
    $nota = crmLimpiarNota($nota);
    if ($nota === '') throw new RuntimeException('Indica el motivo para reabrir.');
    $propia = !$pdo->inTransaction();
    if ($propia) $pdo->beginTransaction();
    try {
        if (crmRolUsuario($pdo, $adminId) !== 'admin') {
            throw new RuntimeException('No tienes permiso: solo un administrador puede reabrir un cliente rechazado.');
        }
        $c = crmBloquearFila($pdo, $crmClienteId);
        if ($c['estado'] !== 'rechazado') throw new RuntimeException('Solo se puede reabrir un cliente rechazado.');

        $pdo->prepare("UPDATE crm_clientes SET estado = 'en_revision', nota_validacion = ?, updated_at = NOW() WHERE id = ? AND tienda_id = ?")
            ->execute([crmAnotar($pdo, (string) $c['nota_validacion'], 'Reabierto', 'admin', $adminId, $nota), $crmClienteId, TIENDA_ID]);
        registrarEvento($pdo, $adminId, 'crm_reabrir', 'crm_cliente', $crmClienteId, [
            'cliente_id' => $c['cliente_id'] === null ? null : (int) $c['cliente_id'], 'nota' => $nota,
        ]);

        if ($propia) $pdo->commit();
    } catch (Throwable $e) {
        if ($propia && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// ── Auditoría: conciliación y pasivo (spec §7) ──────────────
//
// Los cuatro controles, en el orden de la spec. Cada uno devuelve
// ['control' => nombre, 'ok' => bool, 'diferencias' => [filas], 'resumen' => texto].
// `clientes` y `puntos_movimientos` son globales (sin tienda); los tramos y las
// cargas se filtran por TIENDA_ID.
function crmConciliacion(PDO $pdo): array {
    $controles = [];

    // 1. Por cliente: saldo = suma de sus movimientos
    $dif = [];
    $st = $pdo->query('SELECT c.id, c.nombre, c.apellidos, c.email, c.puntos_saldo, COALESCE(m.suma, 0) AS suma
        FROM clientes c
        LEFT JOIN (SELECT cliente_id, SUM(puntos) AS suma FROM puntos_movimientos GROUP BY cliente_id) m ON m.cliente_id = c.id
        WHERE c.puntos_saldo <> COALESCE(m.suma, 0)
        ORDER BY c.id');
    foreach ($st as $r) {
        $dif[] = [
            'cliente_id' => (int) $r['id'],
            'cliente' => trim($r['nombre'] . ' ' . $r['apellidos']) . ' <' . $r['email'] . '>',
            'saldo' => (int) $r['puntos_saldo'], 'suma_movimientos' => (int) $r['suma'],
            'diferencia' => (int) $r['puntos_saldo'] - (int) $r['suma'],
        ];
    }
    $n = (int) $pdo->query('SELECT COUNT(*) FROM clientes')->fetchColumn();
    $controles[] = ['control' => 'Saldo de cada cliente = suma de sus movimientos de puntos', 'ok' => !$dif, 'diferencias' => $dif,
        'resumen' => number_format($n) . ' cuenta(s) revisada(s), ' . count($dif) . ' con diferencia.'];

    // 2. Puntos de tramos acreditados = movimientos saldo_crm (tramo por tramo)
    $dif = [];
    $st = $pdo->prepare("SELECT s.id, cc.dni, s.estado, s.puntos, s.movimiento_id, m.id AS mov_id, m.puntos AS mov_puntos
        FROM crm_saldos s
        JOIN crm_clientes cc ON cc.id = s.crm_cliente_id
        LEFT JOIN puntos_movimientos m ON m.tipo = 'saldo_crm' AND m.crm_saldo_id = s.id
        WHERE cc.tienda_id = ? AND (
              (s.estado = 'acreditado' AND (m.id IS NULL OR m.id <> s.movimiento_id OR m.puntos <> s.puntos))
           OR (s.estado <> 'acreditado' AND (m.id IS NOT NULL OR s.movimiento_id IS NOT NULL)))
        ORDER BY s.id");
    $st->execute([TIENDA_ID]);
    foreach ($st as $r) {
        if ($r['estado'] !== 'acreditado') $problema = 'Tramo ' . $r['estado'] . ' con movimiento de puntos';
        elseif ($r['mov_id'] === null) $problema = 'Tramo acreditado sin movimiento saldo_crm';
        elseif ((int) $r['mov_id'] !== (int) $r['movimiento_id']) $problema = 'El movimiento del tramo no es el que apunta a él';
        else $problema = 'Los puntos del movimiento no coinciden con los del tramo';
        $dif[] = [
            'tramo_id' => (int) $r['id'], 'dni' => $r['dni'], 'estado' => $r['estado'], 'puntos_tramo' => (int) $r['puntos'],
            'movimiento_id' => $r['mov_id'] === null ? null : (int) $r['mov_id'],
            'puntos_movimiento' => $r['mov_puntos'] === null ? null : (int) $r['mov_puntos'], 'problema' => $problema,
        ];
    }
    // Movimientos saldo_crm que no apuntan a ningún tramo
    foreach ($pdo->query("SELECT id, cliente_id, puntos FROM puntos_movimientos WHERE tipo = 'saldo_crm' AND crm_saldo_id IS NULL ORDER BY id") as $r) {
        $dif[] = [
            'tramo_id' => null, 'dni' => '', 'estado' => '', 'puntos_tramo' => null, 'movimiento_id' => (int) $r['id'],
            'puntos_movimiento' => (int) $r['puntos'], 'problema' => 'Movimiento saldo_crm sin tramo (cliente #' . (int) $r['cliente_id'] . ')',
        ];
    }
    $st = $pdo->prepare("SELECT COALESCE(SUM(s.puntos) FILTER (WHERE s.estado = 'acreditado'), 0) AS tramos,
            COALESCE((SELECT SUM(m.puntos) FROM puntos_movimientos m JOIN crm_saldos s2 ON s2.id = m.crm_saldo_id
                      JOIN crm_clientes c2 ON c2.id = s2.crm_cliente_id WHERE m.tipo = 'saldo_crm' AND c2.tienda_id = ?), 0) AS movs
        FROM crm_saldos s JOIN crm_clientes cc ON cc.id = s.crm_cliente_id WHERE cc.tienda_id = ?");
    $st->execute([TIENDA_ID, TIENDA_ID]);
    $t = $st->fetch();
    $controles[] = ['control' => 'Puntos de tramos acreditados = movimientos saldo_crm', 'ok' => !$dif, 'diferencias' => $dif,
        'resumen' => number_format((int) $t['tramos']) . ' punto(s) en tramos acreditados; ' . number_format((int) $t['movs']) . ' en movimientos saldo_crm.'];

    // 3. Por carga: puntos_generados = suma de sus tramos
    $dif = [];
    $st = $pdo->prepare('SELECT cg.id, cg.fecha_corte, cg.referencia, cg.puntos_generados, COALESCE(SUM(s.puntos), 0) AS suma
        FROM crm_cargas cg LEFT JOIN crm_saldos s ON s.carga_id = cg.id
        WHERE cg.tienda_id = ?
        GROUP BY cg.id
        HAVING cg.puntos_generados <> COALESCE(SUM(s.puntos), 0)
        ORDER BY cg.id');
    $st->execute([TIENDA_ID]);
    foreach ($st as $r) {
        $dif[] = [
            'carga_id' => (int) $r['id'], 'fecha_corte' => $r['fecha_corte'], 'referencia' => $r['referencia'],
            'puntos_generados' => (int) $r['puntos_generados'], 'suma_tramos' => (int) $r['suma'],
            'diferencia' => (int) $r['puntos_generados'] - (int) $r['suma'],
        ];
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM crm_cargas WHERE tienda_id = ?');
    $st->execute([TIENDA_ID]);
    $controles[] = ['control' => 'Puntos generados de cada carga = suma de sus tramos', 'ok' => !$dif, 'diferencias' => $dif,
        'resumen' => number_format((int) $st->fetchColumn()) . ' carga(s) revisada(s), ' . count($dif) . ' con diferencia.'];

    // 4. Ningún DNI con más de una cuenta; ningún tramo acreditado dos veces
    $dif = [];
    $st = $pdo->query("SELECT UPPER(regexp_replace(dni, '[\s.\-]', '', 'g')) AS dni, string_agg(id::text, ',' ORDER BY id) AS ids
        FROM clientes WHERE dni <> ''
        GROUP BY 1 HAVING COUNT(*) > 1 ORDER BY 1");
    foreach ($st as $r) {
        $dif[] = ['tipo' => 'dni_repetido', 'dni' => $r['dni'], 'clientes' => array_map('intval', explode(',', $r['ids'])), 'tramo_id' => null, 'movimientos' => []];
    }
    $st = $pdo->prepare("SELECT s.id, cc.dni, string_agg(m.id::text, ',' ORDER BY m.id) AS ids
        FROM crm_saldos s
        JOIN crm_clientes cc ON cc.id = s.crm_cliente_id
        JOIN puntos_movimientos m ON m.crm_saldo_id = s.id
        WHERE cc.tienda_id = ?
        GROUP BY s.id, cc.dni HAVING COUNT(m.id) > 1 ORDER BY s.id");
    $st->execute([TIENDA_ID]);
    foreach ($st as $r) {
        $dif[] = ['tipo' => 'tramo_repetido', 'dni' => $r['dni'], 'clientes' => [], 'tramo_id' => (int) $r['id'], 'movimientos' => array_map('intval', explode(',', $r['ids']))];
    }
    $controles[] = ['control' => 'Ningún DNI con más de una cuenta ni tramo acreditado dos veces', 'ok' => !$dif, 'diferencias' => $dif,
        'resumen' => $dif ? count($dif) . ' caso(s) encontrado(s).' : 'Sin DNI repetidos ni tramos con más de un movimiento.'];

    return $controles;
}

// Pasivo del saldo CRM de la tienda:
//  - puntos_retenidos: tramos `retenido` (aún no liberados);
//  - puntos_disponibles: lo acreditado por el CRM que el cliente aún no canjeó.
//    Los puntos son fungibles, así que por cuenta se toma
//    min(saldo actual, puntos saldo_crm recibidos): se supone que lo canjeado
//    salió primero de los puntos de otro origen (cálculo prudente).
// En soles, según la recompensa activa de tipo `monto` que más vale por punto
// (puntos_recompensas es global, sin tienda); null si no hay ninguna.
function crmPasivo(PDO $pdo): array {
    $st = $pdo->prepare("SELECT COALESCE(SUM(s.puntos), 0) FROM crm_saldos s JOIN crm_clientes cc ON cc.id = s.crm_cliente_id
        WHERE cc.tienda_id = ? AND s.estado = 'retenido'");
    $st->execute([TIENDA_ID]);
    $retenidos = (int) $st->fetchColumn();

    $st = $pdo->prepare("SELECT COALESCE(SUM(LEAST(GREATEST(c.puntos_saldo, 0), x.crm)), 0)
        FROM (SELECT m.cliente_id, SUM(m.puntos) AS crm
              FROM puntos_movimientos m
              JOIN crm_saldos s ON s.id = m.crm_saldo_id
              JOIN crm_clientes cc ON cc.id = s.crm_cliente_id
              WHERE m.tipo = 'saldo_crm' AND cc.tienda_id = ?
              GROUP BY m.cliente_id) x
        JOIN clientes c ON c.id = x.cliente_id");
    $st->execute([TIENDA_ID]);
    $disponibles = (int) $st->fetchColumn();

    $spp = $pdo->query("SELECT MAX(valor / costo_puntos) FROM puntos_recompensas
        WHERE activo = TRUE AND tipo = 'monto' AND costo_puntos > 0 AND valor > 0")->fetchColumn();
    $spp = $spp === null || $spp === false ? null : (float) $spp;

    return [
        'puntos_retenidos' => $retenidos,
        'puntos_disponibles' => $disponibles,
        'soles_por_punto' => $spp,
        'soles_retenidos' => $spp === null ? null : round($retenidos * $spp, 2),
        'soles_disponibles' => $spp === null ? null : round($disponibles * $spp, 2),
    ];
}
