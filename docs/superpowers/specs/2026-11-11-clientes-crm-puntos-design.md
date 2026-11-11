# Clientes del CRM y puntos — diseño (enfoque de auditoría)

- **Fecha:** 2026-11-11
- **Estado:** borrador para revisión
- **Tienda:** WIN TAC (`tienda_id = 1`)
- **Origen:** Clientes.xlsx (exportación manual del CRM de la empresa) y conversación de diseño

## 1. Problema

WIN TAC tiene dos fuentes de clientes:

1. **CRM de la empresa** (desarrollado en .NET, funcionamiento interno desconocido). Registra a quienes compran
   en el supermercado. Hoy solo se tiene una exportación manual (`Clientes.xlsx`); a futuro el CRM expondrá una
   API para consultar código, DNI y monto comprado.
2. **Web (este sistema)**. Las personas se registran para acumular puntos y canjearlos.

Se necesita unir ambas sin que:

- una persona tenga dos cuentas;
- una persona cobre puntos dos veces (por volver a registrarse, por reimportar el CRM o por contar la misma
  compra por dos vías);
- alguien se lleve los puntos de otra persona registrándose con su DNI.

Todo cambio de puntos debe poder rastrearse hasta su origen.

## 2. Datos de partida: Clientes.xlsx

| Columna | Contenido |
|---|---|
| `Codigo` | ID interno del CRM, 9–10 dígitos, sin relación con el DNI |
| `DNI` | Documento, guardado como número |
| `NOMBRE Y APELLIDOS` | Orden mezclado ("NOMBRES APELLIDOS" y "APELLIDOS NOMBRES") |
| `Importe S/` | Monto **acumulado** comprado (sin fechas ni comprobantes) |

Hallazgos (revisados el 2026-11-11):

- 500 filas; sin DNI, códigos ni nombres repetidos; sin vacíos, negativos ni ceros.
- **94 DNI (19%) tienen 6 o 7 dígitos**: Excel les quitó los ceros iniciales. Deben completarse a 8.
- Importe total **S/ 166,891.16** (mín. S/ 181.70, mediana S/ 274.41, máx. S/ 1,543.50). El mínimo sugiere que el
  archivo es un reporte filtrado (p. ej. "los 500 que más compraron"), no el padrón completo.
- Es un **acumulado hasta una fecha de corte** (decisión: **29/10/2026**), no un detalle de compras.

## 3. Decisiones tomadas

| # | Decisión |
|---|---|
| D1 | El importe histórico del CRM se convierte en puntos como **saldo inicial**, ligado al **DNI**. |
| D2 | Antes de liberar ese saldo se valida la identidad: **coincidencia de nombre + validación presencial en caja**. Si el nombre no coincide, el saldo queda bloqueado hasta revisión del admin. |
| D3 | La fecha de corte de `Clientes.xlsx` es el **29/10/2026**. |
| D4 | Si se importa otro archivo del CRM, para un DNI que ya tiene saldo se **suma solo la diferencia** del importe acumulado. |
| D5 | Nunca puede haber dos cuentas con el mismo DNI ni con el mismo email. |

## 4. Principios (reglas de auditoría)

1. **Una persona = un DNI.** El DNI se guarda normalizado (DNI peruano: exactamente 8 dígitos; carné de
   extranjería/pasaporte: 9–12 alfanuméricos en mayúsculas) y es **único en la base de datos**, no solo en el código.
2. **Un solo libro de puntos.** `puntos_movimientos` es el único lugar donde cambian los puntos;
   `clientes.puntos_saldo` siempre debe ser igual a la suma de los movimientos del cliente.
3. **Los puntos del CRM pertenecen al DNI, no a la cuenta.** Se reclaman una sola vez; quedan marcados con qué
   cuenta los recibió, quién validó y cuándo. Borrar o desactivar una cuenta no los "devuelve".
4. **Una sola fuente por canal.** Las compras de tienda física llegan **solo desde el CRM** (archivo hoy, API
   mañana). Mientras esa fuente esté activa, el registro manual de *Compras en tienda* y el endpoint
   `api/erp.php?action=compras` quedan deshabilitados para no contar dos veces la misma compra.
5. **Instantáneas, no sumas sueltas.** Cada carga del CRM es una *instantánea* del importe acumulado por DNI a una
   fecha de corte. Se otorgan puntos solo por la **diferencia** frente a la instantánea anterior. Así, aunque se
   cargue el mismo dato dos veces, el resultado es el mismo (idempotente).
6. **Nada se borra.** Los movimientos y las cargas son de solo inserción; las correcciones son movimientos nuevos
   con motivo y usuario.
7. **Mínima exposición.** Nadie sin sesión puede consultar puntos o compras por DNI. A un cliente recién
   registrado no se le muestra el importe del CRM hasta validar su identidad (podría ser un impostor).

## 5. Modelo de datos

### 5.1 Cambios en tablas existentes

- **`clientes`**
  - Normalizar el `dni` existente con la regla del punto 4.1 y crear índice único parcial:
    `UNIQUE (dni) WHERE dni <> ''`. La migración **se detiene y lista los duplicados** si los hay, en lugar de
    crear el índice a medias.
  - Las cuentas **no se borran**: se desactivan (`activo = FALSE`). Una cuenta desactivada sigue reservando su DNI
    y su email. La única excepción es la anonimización a pedido del titular (sección 8).
- **`puntos_movimientos`**
  - Nuevo `tipo`: `saldo_crm` (puntos que vienen del CRM).
  - Nueva columna `crm_saldo_id` (referencia al tramo de saldo CRM que se acreditó).
- **`admin_usuarios`**
  - Nueva columna `rol`: `admin` (todo el panel, valor por defecto) o `cajero` (solo la pantalla de validación de
    clientes). Separa a quien importa de quien libera saldos.
- **`config`**
  - `fuente_compras_tienda`: `manual` (comportamiento actual) o `crm`. Pasa a `crm` con la primera carga del CRM.

### 5.2 Tablas nuevas

**`crm_cargas`** — cada importación del CRM (archivo hoy, API mañana).

| Campo | Descripción |
|---|---|
| `id`, `tienda_id` | |
| `origen` | `archivo` \| `api` |
| `referencia` | nombre del archivo o identificador de la llamada |
| `sha256` | huella del archivo; **única por tienda** (el mismo archivo no se carga dos veces) |
| `fecha_corte` | hasta cuándo cubre el importe; debe ser **posterior** a la última carga |
| `puntos_por_sol` | ratio usado (se congela en la carga) |
| `filas_leidas`, `filas_validas`, `nuevos`, `aumentos`, `sin_cambios`, `disminuciones`, `errores` | conteos |
| `importe_total`, `puntos_generados` | totales de control |
| `admin_id`, `created_at` | quién y cuándo |
| `detalle` | JSON con errores y advertencias por fila (DNI completados con ceros, disminuciones, etc.) |

**`crm_clientes`** — padrón del CRM, una fila por DNI.

| Campo | Descripción |
|---|---|
| `id`, `tienda_id` | `UNIQUE (tienda_id, dni)` |
| `dni` | normalizado |
| `crm_codigo` | `Codigo` del CRM (referencia para la API futura) |
| `nombre_crm` | último nombre recibido |
| `importe_acumulado` | último importe recibido (instantánea vigente) |
| `ultima_carga_id` | carga que fijó el importe vigente |
| `cliente_id` | cuenta web vinculada (nulo hasta que alguien se registre con ese DNI) |
| `estado` | ver 6.2 |
| `coincidencia_nombre` | 0–100, calculada al vincular |
| `validado_por`, `validado_at`, `nota_validacion` | quién liberó o rechazó, cuándo y por qué |

**`crm_saldos`** — tramos de puntos por DNI (uno por carga que aumentó su importe).

| Campo | Descripción |
|---|---|
| `id`, `crm_cliente_id`, `carga_id` | `UNIQUE (crm_cliente_id, carga_id)` |
| `importe_delta` | aumento del importe en esa carga (> 0) |
| `puntos` | `floor(importe_delta × puntos_por_sol de la carga)` |
| `estado` | `retenido` (aún no liberado) \| `acreditado` \| `anulado` |
| `movimiento_id` | movimiento de `puntos_movimientos` cuando se acredita |

## 6. Flujos

### 6.1 Cargar el CRM (Excel hoy, API mañana)

Pantalla nueva **Fidelización → Clientes CRM** (solo rol `admin`): subir archivo → vista previa → aplicar en
una sola transacción (mismo patrón que *Importar productos*). El motor es común para el archivo y la API futura.

Por fila:

1. **DNI:** solo dígitos y 6–7 caracteres → completar con ceros a 8 y anotar la advertencia; menos de 6 dígitos o
   formato inválido → error de fila.
2. **Duplicado dentro del archivo** → error para todas las filas de ese DNI (no se adivina cuál vale).
3. **Importe:** numérico y mayor que 0; se redondea a 2 decimales.
4. Comparar con `crm_clientes`:
   - **DNI nuevo** → crear `crm_clientes` (estado `sin_cuenta`, o vincular si ya existe la cuenta: 6.2) y un tramo
     `crm_saldos` por el importe completo.
   - **Importe mayor** → tramo por la diferencia. Si el cliente ya está `validado`, el tramo se acredita al momento
     (su identidad ya fue verificada).
   - **Importe igual** → sin cambios.
   - **Importe menor** (devoluciones o corrección del CRM) → **no se quitan puntos**; la fila queda marcada para
     revisión del admin, que decide un ajuste con motivo.
5. Se rechaza la carga completa si: el archivo ya se cargó (misma huella), la fecha de corte no es posterior a la
   última, o el programa de puntos está desactivado.

### 6.2 Estados del cliente CRM

```
sin_cuenta ──(se registra con ese DNI)──► por_validar    (nombre coincide)
                                       └► en_revision   (nombre no coincide)
por_validar ──(cajero ve DNI físico)────► validado      (tramos retenidos → acreditados)
en_revision ──(admin revisa)────────────► validado | rechazado
rechazado   ──(admin reabre con motivo)─► en_revision
```

- **Coincidencia de nombre:** se comparan los nombres normalizados (mayúsculas, sin tildes ni signos) como
  conjuntos de palabras, porque el orden en el CRM es mixto. Coincide si comparten al menos 2 palabras y
  cubren al menos el 60% de las palabras del nombre del CRM. El puntaje se guarda.
- **Validar en caja** (rol `cajero` o `admin`): buscar por DNI → ver nombre CRM y nombre web → confirmar que el
  DNI físico corresponde → *Validar y liberar* o *Rechazar*. Al validar, en una transacción: cada tramo `retenido`
  pasa a `acreditado`, se inserta su movimiento `saldo_crm` y se actualiza `puntos_saldo`.
- Un cajero solo puede validar `por_validar`; `en_revision` y `rechazado` requieren `admin`.

### 6.3 Registro web y "completar DNI"

En `cuenta/registro.php` y en *Mis puntos → completar DNI*:

1. Normalizar el DNI; si ya pertenece a **cualquier** cuenta (activa o desactivada) → rechazar: "Ya existe una
   cuenta con ese DNI". El índice único de la base de datos lo garantiza incluso con registros simultáneos.
2. Si el DNI está en `crm_clientes` con estado `sin_cuenta` → vincular y calcular la coincidencia (6.2).
3. Al cliente se le muestra solo: "Tienes compras registradas en nuestra tienda. Acércate con tu DNI para
   activarlas." **Sin montos ni puntos** hasta que esté `validado`.
4. Si el DNI del CRM ya está `validado` (caso: cuenta anterior anonimizada a pedido del titular) → la nueva cuenta
   se vincula, pero **no recibe** los tramos ya acreditados. Solo los tramos futuros.

### 6.4 Compras posteriores al corte

- Mientras `fuente_compras_tienda = crm`, las compras de tienda solo entran por nuevas cargas del CRM
  (instantáneas con fecha de corte posterior). *Compras en tienda* (manual) y `api/erp.php?action=compras` se
  muestran deshabilitados con el motivo.
- Cuando exista la API del CRM, una tarea programada pedirá la instantánea y usará el mismo motor de 6.1. Si la
  API entregara detalle por comprobante en vez de acumulados, se diseñará aparte, sin mezclar ambas formas.

### 6.5 Canje

Fuera de alcance de este diseño (canje en caja). Los puntos `saldo_crm` acreditados se canjean igual que el resto,
por los cupones existentes.

## 7. Auditoría y conciliación

Pestaña nueva **Fidelización → Auditoría** (solo `admin`):

- **Cargas:** fecha, usuario, archivo, huella, corte, conteos, importe total y puntos generados.
- **Conciliación** (cada control en verde o rojo, con detalle de diferencias):
  1. Por cliente: `clientes.puntos_saldo` = suma de sus `puntos_movimientos`.
  2. Puntos de tramos `acreditado` = suma de movimientos `saldo_crm`.
  3. Por carga: `puntos_generados` = suma de sus tramos.
  4. Ningún DNI con más de una cuenta; ningún tramo acreditado dos veces.
- **Pasivo:** puntos retenidos (aún no liberados) y puntos disponibles (acreditados no canjeados), en puntos y en
  su equivalente en soles según la recompensa vigente.
- **Bitácora:** validaciones, rechazos y ajustes, con usuario y motivo.
- Exportable a CSV.

## 8. Seguridad y datos personales

- El padrón del CRM son datos personales (Ley 29733). Solo lo ve el rol `admin`; el cajero solo ve el registro
  que busca por DNI.
- Ninguna página pública revela si un DNI existe, ni su nombre, importe o puntos.
- Los archivos subidos se procesan y no se guardan en `uploads/`; solo queda su huella y sus totales.
- Pedido de eliminación del titular: la cuenta se anonimiza (nombre, email, celular y DNI) y se desactiva; sus
  movimientos de puntos se conservan. El padrón CRM conserva el DNI y el estado de sus tramos, así que si esa
  persona vuelve a registrarse no cobra de nuevo lo ya acreditado (6.3, punto 4). Queda constancia en la bitácora.
  Una cuenta solo **desactivada** (no anonimizada) sigue reservando su DNI.

## 9. Fases de implementación

1. **Integridad de identidad:** normalización y unicidad de DNI, cuentas sin borrado, `rol` en `admin_usuarios`.
2. **Padrón CRM:** tablas nuevas, motor de cargas, pantalla *Clientes CRM* con vista previa; carga de
   `Clientes.xlsx` con corte 29/10/2026.
3. **Vinculación y validación:** registro / completar DNI, coincidencia de nombre, pantalla de validación en caja.
4. **Auditoría:** pestaña de conciliación, pasivo y bitácora.
5. **(Futuro) API del CRM:** tarea programada que reutiliza el motor de la fase 2.

## 10. Pruebas (escenarios mínimos)

| Escenario | Resultado esperado |
|---|---|
| Cargar `Clientes.xlsx` | 500 filas válidas, 94 con advertencia de ceros completados, 0 errores; puntos = floor(importe × ratio) por DNI |
| Cargar el mismo archivo otra vez | Rechazado por huella; nada cambia |
| Nueva carga con importe mayor para un DNI | Un tramo solo por la diferencia |
| Nueva carga con importe menor | Sin quitar puntos; marcado para revisión |
| Nueva carga con fecha de corte anterior o igual | Rechazada |
| Registro con DNI del padrón y nombre que coincide | `por_validar`; el cliente no ve montos |
| Registro con DNI del padrón y nombre distinto | `en_revision`; el cajero no puede liberarlo |
| Cajero valida | Tramos acreditados, movimiento `saldo_crm`, saldo actualizado, bitácora con su usuario |
| Segundo registro con el mismo DNI (incluso simultáneo) | Rechazado por la base de datos |
| Cuenta desactivada y nuevo registro con su DNI | Rechazado |
| Cuenta anonimizada y nuevo registro con su DNI | Vinculado sin recibir tramos ya acreditados |
| DNI de 7 dígitos tecleado en la web | Rechazado por formato (el cliente debe escribir 8) |
| Conciliación tras todo lo anterior | Todos los controles en verde |

## 11. Preguntas abiertas (no bloquean las fases 1–4)

1. ¿Cuánto vale un punto? Con 1 punto por S/ 1, `Clientes.xlsx` equivale a **166,891 puntos** de pasivo.
2. ¿Los `Codigo` de 9 dígitos perdieron un cero inicial? (Importa para la API futura.)
3. ¿El CRM .NET es el mismo sistema que el ERP Fox Smart Business ya integrado en *Integración ERP*?
4. ¿La API del CRM devolverá acumulados por cliente (como el Excel) o detalle por comprobante?
5. Canje de puntos en caja (diseño aparte).
6. Los clientes y los puntos son globales entre tiendas; este padrón es de WIN TAC. Si genpharma.shop usa
   puntos, hay que decidir si los saldos del CRM de WIN TAC se pueden canjear allí.
