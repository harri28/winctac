# Clientes del CRM y puntos — Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Unir el padrón del CRM con las cuentas web por DNI, otorgar el saldo inicial del CRM una sola vez por DNI tras validar la identidad, y dejar todo cambio de puntos conciliable y auditable.

**Architecture:** Lógica en dos includes nuevos sin HTML (`includes/identidad.php`: normalización, coincidencia de nombres, alta de clientes, bitácora; `includes/crm.php`: motor de cargas, vinculación, validación, conciliación), probados con un banco de pruebas PHP mínimo contra una base de datos de prueba. Las páginas del admin y de la cuenta solo llaman a esas funciones. Las cargas usan el mismo patrón vista previa → aplicar en una transacción que `admin/importar-productos.php`.

**Tech Stack:** PHP 8.0+ (local XAMPP 8.0.30, VPS 8.2), PostgreSQL 12+ (local 17, VPS 12), PDO, sin framework de pruebas.

**Spec:** `docs/superpowers/specs/2026-11-11-clientes-crm-puntos-design.md`

## Global Constraints

- Código compatible con **PHP 8.0** y SQL compatible con **PostgreSQL 12**.
- DNI normalizado: `normalizarDocumento()` existente (mayúsculas, sin espacios, puntos ni guiones); válido = `^\d{8}$` o `^[A-Z0-9]{9,12}$`.
- En archivos del CRM, un DNI de **6 o 7 dígitos** se completa con ceros a la izquierda hasta 8 (con advertencia); menos de 6 dígitos = error de fila.
- Puntos de un tramo = `floor(importe_delta × puntos_por_sol)` con el ratio **congelado en la carga**.
- Coincidencia de nombre: comparten **≥ 2 palabras** y cubren **≥ 60%** de las palabras del nombre del CRM (normalizadas: mayúsculas, sin tildes ni signos).
- Fecha de corte de `Clientes.xlsx`: **2026-10-29**.
- Estados de `crm_clientes`: `sin_cuenta`, `por_validar`, `en_revision`, `validado`, `rechazado`. Estados de `crm_saldos`: `retenido`, `acreditado`, `anulado`.
- Nuevo tipo de movimiento: `saldo_crm`. Roles: `admin` (por defecto), `cajero`.
- Toda consulta sobre tablas con `tienda_id` filtra por `TIENDA_ID` (regla del proyecto, `CLAUDE.md`).
- Al cliente nunca se le muestran importes ni puntos del CRM hasta que su estado sea `validado`.
- No commit/push sin confirmación del usuario (regla del proyecto); cada "Commit" del plan se ejecuta tras su visto bueno.

## Review Focus

1. **DNI del Excel guardado como texto** (`"01234567"`, `"0123 4567"`, `"01.234.567"`) debe normalizar igual que el numérico `1234567`. → test en Task 1.
2. **Importes con formato local** (`"1.234,50"`, `"S/ 1,234.50"`) en el archivo deben leerse como 1234.50 (reusar `erpNumero()`). → test en Task 4.
3. **Dos cajeros validan al mismo cliente a la vez**: los puntos se acreditan una sola vez. → test en Task 7.
4. **Se aplica una vista previa vieja** después de que otra carga con corte posterior ya se aplicó: el aplicar revalida el corte dentro de la transacción y rechaza. → test en Task 4.
5. **Registro con carné de extranjería en minúsculas o con guiones** (`"ce-001234567"`) debe encontrar su fila del padrón. → test en Task 6.

---

## Estructura de archivos

| Archivo | Responsabilidad |
|---|---|
| `tests/bootstrap.php` (nuevo) | Crea la BD `selvadigital_test`, carga `schema.sql` + `migrar.php`, helpers de aserción y limpieza |
| `tests/run.php` (nuevo) | Ejecuta `tests/*_test.php`, imprime resultados, código de salida ≠ 0 si falla algo |
| `tests/.htaccess` (nuevo) | `Require all denied` (el VPS usa Apache con `AllowOverride All`) |
| `includes/identidad.php` (nuevo) | Normalización de DNI de archivo, coincidencia de nombres, alta/asignación de DNI de clientes, bitácora, anonimización |
| `includes/crm.php` (nuevo) | Lectura/mapeo de archivos CRM, motor de cargas, vinculación, validación, conciliación, pasivo |
| `database/migrar.php`, `database/schema.sql` | Columnas y tablas nuevas, índice único de DNI |
| `cuenta/registro.php`, `cuenta/puntos.php` | Usan `clienteRegistrar()` / `clienteAsignarDni()` |
| `admin/includes/header.php`, `admin/includes/secciones.php` | Rol del admin, restricción del cajero, pestañas nuevas |
| `admin/usuarios.php` (nuevo) | Pestaña *Configuración → Usuarios* |
| `admin/clientes-crm.php` (nuevo) | Pestaña *Fidelización → Clientes CRM* |
| `admin/validar-cliente.php` (nuevo) | Pestaña *Fidelización → Validar en caja* |
| `admin/auditoria.php` (nuevo) | Pestaña *Fidelización → Auditoría* |
| `includes/puntos.php`, `admin/compras-tienda.php` | Fuente única de compras de tienda |
| `admin/clientes.php`, `admin/api.php` | Acción *Anonimizar* |

Comando de pruebas (local): `C:/xampp/php/php.exe tests/run.php`

---

### Task 1: Banco de pruebas y funciones puras de identidad

**Files:**
- Create: `tests/bootstrap.php`, `tests/run.php`, `tests/.htaccess`, `tests/identidad_test.php`, `includes/identidad.php`

**Interfaces:**
- Produces:
  - `tests/bootstrap.php`: `test(string $nombre, callable $fn): void`, `assertSame($esperado, $actual, string $msg = ''): void`, `assertTrue(bool $c, string $msg = ''): void`, `assertThrows(callable $fn, string $sqlstateOMensaje): void`, `limpiarBD(): void` (TRUNCATE … RESTART IDENTITY CASCADE de `clientes, puntos_movimientos, puntos_cupones, compras_tienda, crm_cargas, crm_clientes, crm_saldos, auditoria_eventos` — las que existan — y deja `config.puntos_activo = TRUE, puntos_por_sol = 1`), `crearAdmin(string $rol = 'admin'): int`.
  - `crmNormalizarDniArchivo(string $raw): ?array` → `['dni' => string, 'completado' => bool]` o `null` si es inválido.
  - `nombrePalabras(string $nombre): array` (únicas, normalizadas).
  - `coincidenciaNombre(string $nombreWeb, string $nombreCrm): array` → `['puntaje' => int 0-100, 'coincide' => bool]`; `puntaje = round(compartidas / palabras_crm × 100)`.

- [ ] **Step 1: Escribir `tests/bootstrap.php` y `tests/run.php`.**
  Bootstrap: `require_once config/env.local.php` primero, luego `putenv('DB_NAME=selvadigital_test')`, conectar a la BD `postgres` con las mismas credenciales, `DROP DATABASE IF EXISTS selvadigital_test` + `CREATE DATABASE`, `$_SERVER['HTTP_HOST'] = 'localhost'`, `require config/app.php`, `getDB()->exec(file_get_contents('database/schema.sql'))`, incluir `database/migrar.php` con `ob_start()/ob_end_clean()`. `run.php` incluye bootstrap una vez, luego cada `tests/*_test.php`, imprime `PASS/FAIL nombre` y el total; `exit(1)` si hubo fallos. `tests/.htaccess`: `Require all denied`.

- [ ] **Step 2: Escribir `tests/identidad_test.php` (fallará: funciones no existen)**

```php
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
```

- [ ] **Step 3: Ejecutar** `C:/xampp/php/php.exe tests/run.php` → FAIL (`Call to undefined function crmNormalizarDniArchivo`).
- [ ] **Step 4: Implementar las tres funciones en `includes/identidad.php`** (incluido desde `tests/bootstrap.php`). `crmNormalizarDniArchivo` usa `normalizarDocumento()` de `includes/puntos.php`; si es solo dígitos de 6–7 → `str_pad(…, 8, '0', STR_PAD_LEFT)`; luego exige `documentoValido()`.
- [ ] **Step 5: Ejecutar** → PASS (5 tests).
- [ ] **Step 6: Commit** `test: banco de pruebas y normalización de identidad`.

---

### Task 2: DNI único y alta de clientes centralizada

**Files:**
- Modify: `database/migrar.php` (al final del arreglo de migraciones), `database/schema.sql`, `includes/identidad.php`, `cuenta/registro.php:12-62`, `cuenta/puntos.php:17-34`
- Test: `tests/clientes_test.php`

**Interfaces:**
- Consumes: `normalizarDocumento()`, `documentoValido()`, `acreditarComprasPendientes()` (existentes).
- Produces:
  - `clienteRegistrar(PDO $pdo, array $d): array` — `$d` con `nombre, apellidos, dni, email, celular, direccion, distrito, ciudad, password`; devuelve `['ok' => true, 'cliente' => array]` o `['ok' => false, 'error' => string]`. Inserta, llama `acreditarComprasPendientes()` y el gancho `crmVincularCliente()` si existe (`function_exists`, lo crea Task 6).
  - `clienteAsignarDni(PDO $pdo, int $clienteId, string $dni): array` — mismo contrato; falla si la cuenta ya tiene DNI.
  - Mensajes exactos: `'Ya existe una cuenta con ese DNI. Inicia sesión o recupera tu acceso.'` y `'Ya existe una cuenta con ese correo electrónico.'`.

- [ ] **Step 1: Test que falla**

```php
test('Registrar dos veces el mismo DNI (con otro formato) falla', function () {
    limpiarBD(); $pdo = getDB();
    assertTrue(clienteRegistrar($pdo, datosCliente(['dni' => '41234567', 'email' => 'a@x.pe']))['ok']);
    $r = clienteRegistrar($pdo, datosCliente(['dni' => '41.234.567', 'email' => 'b@x.pe']));
    assertSame('Ya existe una cuenta con ese DNI. Inicia sesión o recupera tu acceso.', $r['error']);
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
test('Asignar DNI ya usado por otra cuenta falla; varias cuentas sin DNI conviven', function () { /* dos clientes con dni '' + asignar el DNI del primero al segundo → error */ });
test('DNI de 7 dígitos tecleado en la web se rechaza (no se completa con ceros)', function () {
    limpiarBD();
    assertSame('Ingresa un DNI de 8 dígitos o un carné de extranjería válido.',
        clienteRegistrar(getDB(), datosCliente(['dni' => '1234567']))['error']);
});
```
(`datosCliente(array $override): array` es un helper del archivo de test con datos válidos.)

- [ ] **Step 2: Ejecutar** → FAIL.
- [ ] **Step 3: Migración** (en `migrar.php`, antes del bucle genérico, como el bloque de `tiendas`): normalizar `UPDATE clientes SET dni = UPPER(regexp_replace(dni, '[\s.\-]', '', 'g'))`; si `SELECT dni FROM clientes WHERE dni <> '' GROUP BY dni HAVING COUNT(*) > 1` devuelve filas, imprimir `<div class="err">` con la lista y **no** crear el índice; si no, `CREATE UNIQUE INDEX IF NOT EXISTS clientes_dni_unico ON clientes (dni) WHERE dni <> ''`. Reflejar el índice en `schema.sql`.
- [ ] **Step 4: Implementar `clienteRegistrar()` y `clienteAsignarDni()`** en `includes/identidad.php`: validaciones actuales de `registro.php` movidas tal cual; el INSERT/UPDATE captura `PDOException` con `SQLSTATE 23505` y devuelve el mensaje de DNI o email según la restricción violada. Reemplazar la lógica inline de `cuenta/registro.php` y `cuenta/puntos.php` por estas funciones (las páginas conservan login, redirect y mensajes).
- [ ] **Step 5: Ejecutar** → PASS. Probar a mano en local que el formulario de registro sigue funcionando.
- [ ] **Step 6: Commit** `feat: DNI único en la base de datos y alta de clientes centralizada`.

---

### Task 3: Roles del admin, usuarios del panel y bitácora

**Files:**
- Modify: `database/migrar.php`, `database/schema.sql`, `admin/includes/header.php`, `admin/includes/secciones.php`, `includes/identidad.php`
- Create: `admin/usuarios.php`
- Test: `tests/roles_test.php`

**Interfaces:**
- Produces:
  - Columna `admin_usuarios.rol VARCHAR(20) NOT NULL DEFAULT 'admin'` con `CHECK (rol IN ('admin','cajero'))`.
  - Tabla `auditoria_eventos (id SERIAL, tienda_id INT NOT NULL REFERENCES tiendas, admin_id INT REFERENCES admin_usuarios, accion VARCHAR(40) NOT NULL, entidad VARCHAR(40) NOT NULL, entidad_id INT, detalle TEXT DEFAULT '', created_at TIMESTAMP DEFAULT NOW())`. Solo inserción.
  - `registrarEvento(PDO $pdo, ?int $adminId, string $accion, string $entidad, ?int $entidadId, array $detalle = []): void` (detalle en JSON).
  - `adminRol(): string` (lee y cachea el rol del admin de la sesión) y `requireRol(array $roles): void` (403 con mensaje si no corresponde) en `header.php`.
  - Constante `CAJERO_PAGINAS = ['validar_cliente']`: un cajero que abre otra página es redirigido a `admin/validar-cliente.php`; su menú lateral solo muestra *Validar en caja* y *Cerrar sesión*.
  - Pestaña nueva `'usuarios' => ['usuarios.php', 'fa-user-shield', 'Usuarios']` en `ADMIN_SECCIONES['configuracion']`.

- [ ] **Step 1: Test que falla** — `registrarEvento()` inserta una fila con `detalle` JSON decodificable; insertar `rol = 'gerente'` lanza `23514`; un admin creado sin rol queda `'admin'`.
- [ ] **Step 2: Ejecutar** → FAIL.
- [ ] **Step 3: Migraciones + `registrarEvento()`**; reflejar en `schema.sql`.
- [ ] **Step 4: `adminRol()`, `requireRol()` y restricción del cajero en `header.php`.** `admin/usuarios.php` (`requireRol(['admin'])`): listar usuarios de `TIENDA_ID`; crear (nombre, email, contraseña ≥ 8, rol); cambiar rol; activar/desactivar; restablecer contraseña. Impedir que el último admin activo se quite el rol o se desactive. Cada acción → `registrarEvento(…, 'usuario_*', 'admin_usuarios', id)`.
- [ ] **Step 5: Ejecutar** tests → PASS; verificar a mano en local que un cajero solo ve *Validar en caja* y que `admin/productos.php` lo redirige.
- [ ] **Step 6: Commit** `feat: roles admin/cajero, usuarios del panel y bitácora`.

---

### Task 4: Tablas del CRM y motor de cargas

**Files:**
- Modify: `database/migrar.php`, `database/schema.sql`
- Create: `includes/crm.php`
- Test: `tests/crm_carga_test.php`

**Interfaces:**
- Consumes: `crmNormalizarDniArchivo()`, `registrarEvento()`, `erpLeerArchivo()` y `erpNumero()` (`includes/erp_sync.php`).
- Produces (tablas según spec §5.2, más):
  - `crm_clientes.alerta TEXT NOT NULL DEFAULT ''` (motivo de revisión por disminución de importe).
  - `puntos_movimientos.crm_saldo_id INTEGER REFERENCES crm_saldos(id)`; tipo `saldo_crm`.
  - `config.fuente_compras_tienda VARCHAR(10) NOT NULL DEFAULT 'manual'`.
  - `crmMapearArchivo(array $filasCrudas): array` → `['filas' => [['fila' => int, 'codigo' => string, 'dni_raw' => string, 'nombre' => string, 'importe_raw' => string]], 'error' => ?string]`. Encabezados reconocidos (normalizados): `codigo|cod cliente`, `dni|documento|nro documento`, `nombre*`, `importe*|monto*|total*`.
  - `crmPrepararCarga(array $filas): array` → `['validas' => [dni => ['codigo','nombre','importe','fila']], 'errores' => [string], 'advertencias' => [string]]`. DNI repetido en el archivo → error en todas sus filas y no entra en `validas`.
  - `crmAplicarCarga(PDO $pdo, array $validas, array $meta, bool $simular): array` — `$meta = ['origen','referencia','sha256','fecha_corte' (Y-m-d),'admin_id','errores','advertencias']`; devuelve `['carga_id' => ?int, 'nuevos','aumentos','sin_cambios','disminuciones','acreditados_directo' => int, 'importe_total' => float, 'puntos_generados' => int]`. Lanza `RuntimeException` con mensaje para el admin si: programa de puntos inactivo, `sha256` repetido en la tienda, o `fecha_corte` ≤ la máxima de `crm_cargas` de la tienda (comprobado **dentro** de la transacción, con `LOCK TABLE crm_cargas IN SHARE ROW EXCLUSIVE MODE`). Con `$simular = true` hace rollback. Sin simular: inserta la carga, filas, tramos (acredita al momento los de clientes `validado` vía `crmAcreditarTramo`), deja `config.fuente_compras_tienda = 'crm'` y registra el evento `crm_carga`.
  - `crmAcreditarTramo(PDO $pdo, int $saldoId, int $clienteId, ?int $adminId): int` (sin transacción propia; la abre el llamador) — pasa el tramo a `acreditado`, inserta movimiento `saldo_crm` con nota `"Saldo CRM al {fecha_corte}"`, suma `clientes.puntos_saldo`, devuelve puntos.

- [ ] **Step 1: Tests que fallan**

```php
test('Primera carga: tramos retenidos por el importe completo', function () {
    limpiarBD(); $pdo = getDB();
    $p = crmPrepararCarga([fila(2, 'C1', '1234567', 'ACOSTA MUÑOZ RUBEN', '1237.40'), fila(3, 'C2', '41234567', 'OTILIA LOPEZ', '181.70')]);
    assertSame(1, count($p['advertencias']));                        // DNI completado
    $r = crmAplicarCarga($pdo, $p['validas'], meta('h1', '2026-10-29'), false);
    assertSame([2, 1418], [$r['nuevos'], $r['puntos_generados']]);  // 1237 + 181
    assertSame('retenido', $pdo->query("SELECT estado FROM crm_saldos WHERE puntos = 1237")->fetchColumn());
    assertSame('crm', $pdo->query('SELECT fuente_compras_tienda FROM config WHERE id = 1')->fetchColumn());
});
test('Mismo archivo otra vez: rechazado', fn() => /* misma sha256 → RuntimeException; COUNT(crm_cargas) sigue en 1 */ null);
test('Corte igual o anterior: rechazado', fn() => /* '2026-10-29' tras '2026-10-29' y '2026-10-01' → RuntimeException */ null);
test('Importe mayor: tramo solo por la diferencia', function () { /* 1237.40 → 1300.00 en corte 2026-11-30 → aumentos=1, tramo nuevo de 62 puntos */ });
test('Importe menor: sin quitar puntos y con alerta', function () { /* 1237.40 → 1000 → disminuciones=1, SUM(puntos) de tramos sin cambio, alerta <> '' */ });
test('Cliente validado: el aumento se acredita al momento', function () { /* marcar crm_clientes validado con cliente_id; nueva carga mayor → acreditados_directo=1, puntos_saldo sube */ });
test('Simular no deja rastro', function () { /* simular=true → COUNT(*) de crm_cargas, crm_clientes, crm_saldos = 0 */ });
test('DNI duplicado en el archivo: error para ambas filas', function () { /* dos filas con '41234567' → validas vacío para ese DNI, 2 errores */ });
test('Importes con formato local (Review Focus 2)', function () {
    $p = crmPrepararCarga([fila(2, 'C1', '41234567', 'X Y', '1.234,50'), fila(3, 'C2', '42234567', 'Z W', 'S/ 1,234.50')]);
    assertSame([1234.5, 1234.5], array_column(array_values($p['validas']), 'importe'));
});
test('Vista previa vieja tras otra carga posterior (Review Focus 4)', function () {
    /* preparar con corte 2026-11-15; aplicar otra con 2026-11-30; aplicar la primera → RuntimeException, nada insertado */
});
```
(`fila()` y `meta()` son helpers del archivo de test.)

- [ ] **Step 2: Ejecutar** → FAIL.
- [ ] **Step 3: Migraciones** (tablas `crm_cargas`, `crm_clientes`, `crm_saldos` con las restricciones únicas de la spec, columnas nuevas e índice `crm_clientes (tienda_id, estado)`); reflejar en `schema.sql`.
- [ ] **Step 4: Implementar** `crmMapearArchivo`, `crmPrepararCarga` (importe con `erpNumero()`, > 0, `round(…, 2)`), `crmAplicarCarga`, `crmAcreditarTramo` en `includes/crm.php`. Todas las consultas filtran por `TIENDA_ID`.
- [ ] **Step 5: Ejecutar** → PASS. Además, con el archivo real: `crmPrepararCarga(crmMapearArchivo(erpLeerArchivo('…/Clientes.xlsx', 'Clientes.xlsx'))['filas'])` → 500 válidas, 94 advertencias, 0 errores.
- [ ] **Step 6: Commit** `feat: tablas y motor de cargas del CRM`.

---

### Task 5: Fuente única de compras de tienda

**Files:**
- Modify: `includes/puntos.php` (`registrarCompraTienda`), `admin/compras-tienda.php`
- Test: `tests/compras_tienda_test.php`

**Interfaces:**
- Consumes: `config.fuente_compras_tienda` (Task 4).
- Produces: `registrarCompraTienda()` devuelve `['ok' => false, 'error' => 'Las compras de tienda llegan desde el CRM: el registro manual está deshabilitado.']` cuando la fuente es `crm` (cubre el formulario y `api/erp.php?action=compras`, que ya llaman a esta función).

- [ ] **Step 1: Test que falla** — con `fuente_compras_tienda = 'crm'`, `registrarCompraTienda()` devuelve ese error exacto y no inserta en `compras_tienda`; con `'manual'` sigue funcionando.
- [ ] **Step 2: Ejecutar** → FAIL. **Step 3:** implementar el chequeo al inicio de la función; en `admin/compras-tienda.php`, si la fuente es `crm`, mostrar un aviso con ese texto y ocultar los formularios de registro/importación (el historial sigue visible).
- [ ] **Step 4: Ejecutar** → PASS. **Step 5: Commit** `feat: compras de tienda solo desde el CRM cuando está activo`.

---

### Task 6: Pantalla Clientes CRM y vinculación al registrarse

**Files:**
- Create: `admin/clientes-crm.php`
- Modify: `includes/crm.php`, `admin/includes/secciones.php`, `cuenta/registro.php`, `cuenta/puntos.php`
- Test: `tests/crm_vinculo_test.php`

**Interfaces:**
- Consumes: `crmMapearArchivo`, `crmPrepararCarga`, `crmAplicarCarga` (Task 4); `coincidenciaNombre` (Task 1); `clienteRegistrar` (Task 2, que ya llama al gancho).
- Produces:
  - `crmVincularCliente(PDO $pdo, int $clienteId, string $dni, string $nombreWeb): ?string` — si existe `crm_clientes` de `TIENDA_ID` con ese DNI normalizado y estado `sin_cuenta`: guarda `cliente_id`, `coincidencia_nombre` y pasa a `por_validar` o `en_revision`; si está `validado` sin cuenta vinculada activa (caso anonimizado), vincula sin acreditar nada; devuelve el estado resultante o `null` si no está en el padrón.
  - `crmEstadoCliente(PDO $pdo, int $clienteId): ?string`.
  - Texto exacto para el cliente (registro y *Mis puntos*) cuando el estado es `por_validar` o `en_revision`: `'Tienes compras registradas en nuestra tienda. Acércate con tu DNI para activarlas.'`
  - Pestaña `'clientes_crm' => ['clientes-crm.php', 'fa-address-book', 'Clientes CRM']` en `ADMIN_SECCIONES['fidelizacion']`.

- [ ] **Step 1: Tests que fallan**
  - Registrar con DNI del padrón y nombre que coincide → estado `por_validar`; puntos del cliente = 0.
  - Nombre distinto → `en_revision`.
  - DNI que no está en el padrón → `null`, sin cambios.
  - **Review Focus 5:** padrón con `CE001234567`; registrar con `'ce-001234567'` → `por_validar`.
  - Padrón `validado` con tramos acreditados a una cuenta luego anonimizada (dni vaciado): nuevo registro con ese DNI → vinculado, `puntos_saldo = 0`, tramos siguen `acreditado` con el `movimiento_id` original.
- [ ] **Step 2: Ejecutar** → FAIL. **Step 3:** implementar `crmVincularCliente` y `crmEstadoCliente`; llamar a la vinculación también desde `clienteAsignarDni()`; mostrar el texto en `cuenta/registro.php` (vía flash toast tras el redirect) y en `cuenta/puntos.php`. **Ningún monto ni punto del CRM** en estas páginas.
- [ ] **Step 4: `admin/clientes-crm.php`** (`requireRol(['admin'])`), mismo flujo que `admin/importar-productos.php`: archivo + fecha de corte (por defecto vacía, obligatoria) → vista previa (conteos, advertencias, errores, `importe_total`, `puntos_generados`, ratio) → *Aplicar* con token de sesión y `sha256` calculado del archivo subido. Debajo: padrón paginado (20 por página) con filtro por estado y búsqueda por DNI/nombre; columnas DNI, nombre CRM, importe acumulado, puntos retenidos/acreditados, estado, alerta; acciones *Rechazar* / *Reabrir* (Task 7).
- [ ] **Step 5: Ejecutar** → PASS; en local, cargar `Clientes.xlsx` con corte 2026-10-29 en la BD **de prueba** (no en la local de trabajo) y ver la vista previa: 500 / 94 / 0.
- [ ] **Step 6: Commit** `feat: pantalla Clientes CRM y vinculación por DNI al registrarse`.

---

### Task 7: Validación en caja

**Files:**
- Create: `admin/validar-cliente.php`
- Modify: `includes/crm.php`, `admin/includes/secciones.php`, `admin/clientes-crm.php`
- Test: `tests/crm_validacion_test.php`

**Interfaces:**
- Consumes: `crmAcreditarTramo` (Task 4), `registrarEvento`, `adminRol`, `CAJERO_PAGINAS` (Task 3).
- Produces:
  - `crmValidar(PDO $pdo, int $crmClienteId, int $adminId, string $rol, string $nota = ''): int` — en una transacción con `SELECT … FOR UPDATE` sobre la fila de `crm_clientes`: exige `cliente_id` no nulo; `cajero` solo desde `por_validar`, `admin` desde `por_validar` o `en_revision`; acredita todos los tramos `retenido`; guarda `validado_por/at`, `nota_validacion`; evento `crm_validar`; devuelve puntos acreditados. Estado no permitido → `RuntimeException`.
  - `crmRechazar(PDO $pdo, int $crmClienteId, int $adminId, string $rol, string $nota): void` — nota obligatoria; `cajero` solo desde `por_validar`; `admin` desde `por_validar` o `en_revision`; evento `crm_rechazar`.
  - `crmReabrir(PDO $pdo, int $crmClienteId, int $adminId, string $nota): void` — solo `admin`, `rechazado` → `en_revision`; evento `crm_reabrir`.
  - Pestaña `'validar_cliente' => ['validar-cliente.php', 'fa-id-card', 'Validar en caja']` en `ADMIN_SECCIONES['fidelizacion']`.

- [ ] **Step 1: Tests que fallan**
  - Cajero valida `por_validar` → puntos = suma de tramos; `clientes.puntos_saldo` igual; movimientos `saldo_crm` con `crm_saldo_id`; evento con su `admin_id`.
  - Cajero intenta validar `en_revision` → `RuntimeException`; admin sí puede.
  - Validar dos veces → la segunda lanza excepción; puntos sin duplicar.
  - **Review Focus 3:** dos conexiones PDO a la BD de prueba; la conexión A abre transacción y bloquea la fila con `crmValidar` parcial (simular con `SELECT … FOR UPDATE` en A), B llama `crmValidar` con `PDO::ATTR_TIMEOUT`/`SET lock_timeout = '1s'` → B falla; tras commit de A, B lanza por estado `validado`; total de movimientos `saldo_crm` = número de tramos.
  - Rechazar sin nota → excepción; rechazar y luego reabrir (admin) → `en_revision`.
- [ ] **Step 2: Ejecutar** → FAIL. **Step 3:** implementar las tres funciones.
- [ ] **Step 4: `admin/validar-cliente.php`** (`requireRol(['admin','cajero'])`): buscar por DNI exacto (normalizado) → muestra nombre CRM, nombre y email web, estado y coincidencia; **el importe y los puntos solo los ve el admin**. Casilla obligatoria "Verifiqué el DNI físico y corresponde a esta persona" antes de *Validar y liberar*; *Rechazar* pide nota. Sin listado general para el cajero (solo búsqueda por DNI).
- [ ] **Step 5: Ejecutar** → PASS; en local, validar con un usuario cajero y uno admin.
- [ ] **Step 6: Commit** `feat: validación en caja de clientes del CRM`.

---

### Task 8: Auditoría, conciliación, pasivo y anonimización

**Files:**
- Create: `admin/auditoria.php`
- Modify: `includes/crm.php`, `includes/identidad.php`, `admin/includes/secciones.php`, `admin/clientes.php`, `admin/api.php`
- Test: `tests/auditoria_test.php`

**Interfaces:**
- Produces:
  - `crmConciliacion(PDO $pdo): array` → lista de `['control' => string, 'ok' => bool, 'diferencias' => array]` con los cuatro controles de la spec §7 (en el orden de la spec).
  - `crmPasivo(PDO $pdo): array` → `['puntos_retenidos' => int, 'puntos_disponibles' => int, 'soles_por_punto' => ?float, 'soles_retenidos' => ?float, 'soles_disponibles' => ?float]`; `soles_por_punto` = máximo de `valor / costo_puntos` entre recompensas activas de tipo `monto` de la tienda (null si no hay).
  - `anonimizarCliente(PDO $pdo, int $clienteId, int $adminId): void` — nombre `'Cliente anonimizado'`, apellidos/celular/dirección/distrito/dni vacíos, email `"anonimizado-{id}@invalid.local"`, `password_hash` aleatorio, `activo = FALSE`; movimientos intactos; evento `cliente_anonimizar`.
  - Pestaña `'auditoria' => ['auditoria.php', 'fa-scale-balanced', 'Auditoría']` en `ADMIN_SECCIONES['fidelizacion']`.

- [ ] **Step 1: Tests que fallan**
  - Tras carga + vínculo + validación (helpers de Tasks 4–7): los 4 controles `ok = true`.
  - Alterar a mano `clientes.puntos_saldo` (+5) → control 1 `ok = false` y su diferencia nombra al cliente.
  - `crmPasivo` con una recompensa activa `monto` 10 soles por 100 puntos → `soles_por_punto = 0.1`; retenidos y disponibles cuadran con los tramos.
  - `anonimizarCliente` → DNI vacío, `activo = FALSE`, mismos movimientos; un nuevo registro con el DNI anterior funciona y no recibe tramos ya acreditados (enlaza con el test de Task 6).
- [ ] **Step 2: Ejecutar** → FAIL. **Step 3:** implementar las tres funciones.
- [ ] **Step 4: `admin/auditoria.php`** (`requireRol(['admin'])`): secciones *Cargas* (tabla de `crm_cargas`), *Conciliación* (verde/rojo con detalle), *Pasivo*, *Bitácora* (últimos 200 `auditoria_eventos` + movimientos `ajuste_admin`, con usuario), y exportación CSV de cada sección (`?export=cargas|conciliacion|bitacora`). En `admin/clientes.php`, botón *Anonimizar* (solo admin, con confirmación que escribe el DNI) → `admin/api.php?action=anonimizar_cliente`.
- [ ] **Step 5: Ejecutar** → PASS (suite completa). **Step 6: Commit** `feat: auditoría, conciliación, pasivo y anonimización de clientes`.

---

### Task 9: Despliegue y carga de Clientes.xlsx en producción

**Files:** ninguno nuevo.

- [ ] **Step 1:** Suite completa en local → todo PASS; `php -l` de los archivos tocados con PHP 8.2 en el VPS tras el pull.
- [ ] **Step 2:** Push de la rama (con confirmación del usuario) y `git pull` en `/var/www/ecomerce`.
- [ ] **Step 3:** Migración por `curl` local en el VPS (`https://www.wintac.com.pe/database/migrar.php` vía `--resolve …:443:127.0.0.1`); esperar 0 errores y confirmar que se creó `clientes_dni_unico`. Verificar que `https://www.wintac.com.pe/tests/` responde 403 desde fuera.
- [ ] **Step 4:** El usuario (admin) entra a *Fidelización → Clientes CRM*, sube `Clientes.xlsx` con corte **29/10/2026**, revisa la vista previa (500 válidas, 94 advertencias, 0 errores, S/ 166,891.16) y aplica.
- [ ] **Step 5:** El usuario crea al menos un usuario **cajero** en *Configuración → Usuarios*.
- [ ] **Step 6:** Revisar *Fidelización → Auditoría*: los 4 controles en verde y la carga registrada con su huella y totales.

---

## Fuera de este plan

- API del CRM (fase 5 de la spec): reutilizará `crmAplicarCarga()` con `origen = 'api'` cuando se conozca su contrato.
- Canje de puntos en caja.
- Separación de pedidos por tienda (`pedidos.tienda_id`).
