# Migración del backend a Laravel — Plan de implementación

> **Para agentes:** SUB-SKILL REQUERIDA: usar superpowers:subagent-driven-development o superpowers:executing-plans para ejecutar este plan tarea por tarea. Los pasos usan casillas (`- [ ]`).

**Objetivo:** reemplazar el backend Node/Express por uno en Laravel + PostgreSQL con el mismo contrato HTTP, para que la app Expo solo cambie la URL del servidor.

**Arquitectura:** proyecto Laravel nuevo, junto al backend actual. Rutas en `routes/api.php` → controladores delgados (validación y JSON) → servicios con las reglas y transacciones → modelos Eloquent. Autenticación con tokens de Sanctum. El backend Node queda en línea sin cambios hasta terminar, como referencia y vuelta atrás.

**Tecnologías:** PHP 8.4, Laravel 13, Sanctum, PHPUnit, PostgreSQL (17 local, Neon en producción), Docker sobre Render.

**Especificación** (rutas relativas a `Backend - Mano Dura/`):
- `docs/API.md`: contrato de los 36 endpoints. **Es la fuente de verdad.**
- `migraciones/001_esquema_inicial.sql` y `002_movimientos_inmutables.sql`: esquema.
- `src/modulos/*/*.servicio.js`: reglas y textos de error.
- `tests/*.test.js`: comportamiento esperado.

## Restricciones globales

- Carpeta nueva: `Autonomo - Hibridas/Backend Laravel - Mano Dura/`, con repositorio Git propio. No se modifica `Backend - Mano Dura/`.
- Prefijo `/api/v1`, salvo `GET /salud`. Rutas, verbos, nombres JSON (camelCase), códigos HTTP y valores de `codigo` idénticos a `docs/API.md`.
- Errores siempre como `{ "error": { "codigo", "mensaje", "detalles"? } }`. Validación: **400** `VALIDACION`, no el 422 de Laravel.
- Textos de error: copiados literalmente de los servicios Node.
- Fechas: ISO 8601 UTC con milisegundos (`2026-12-10T21:38:43.280Z`). Dinero: número JSON, nunca texto; las sumas se calculan en centavos enteros.
- Tablas y columnas con los nombres actuales en español.
- La deuda nunca se guarda: se calcula desde `movimientos`.
- Recurso de otro cliente: **404**, nunca 403.
- Ningún secreto en Git: solo `.env.example`, sin valores.
- Pruebas contra PostgreSQL real (`manodura_test`), nunca SQLite: el esquema usa triggers e índices parciales.
- Commits convencionales, sin atribución a IA.

## Decisiones tomadas

| Tema | Decisión | Motivo |
|---|---|---|
| Datos actuales | Base nueva en Neon, con datos sembrados | Evita convertir el esquema y los hashes `$2b$` de bcryptjs, que `Hash::check` rechaza por defecto. **Las cuentas actuales deben registrarse de nuevo.** |
| Token | Sanctum, vence en 10080 min (7 días) | Es el mecanismo propio de Laravel; la app trata el token como texto opaco. |
| Archivos | Siguen en PostgreSQL (`BYTEA`) | El contrato no cambia y no dependen del disco del contenedor. |
| Conexión a Neon | Cadena directa, no *pooled* | Evita problemas entre las sentencias preparadas de PDO y el pooler. |
| Push | HTTP a Expo, síncrono, 5 s máximo, sin propagar errores | No requiere un proceso de colas. |
| Id no numérico en la URL | 404 `RUTA_NO_ENCONTRADA` (antes 400) | Única diferencia aceptada; la app nunca envía esos ids. |

## Puntos de revisión

Casos que las pruebas actuales no cubren y que pueden fallar al cambiar de plataforma:

1. **Dos clientes piden la última unidad a la vez:** uno recibe 201 y el otro 409; el stock queda en 0 (Tarea 11).
2. **Foto de 2 a 5 MB:** debe aceptarse; PHP limita las subidas a 2 MB por defecto (Tareas 4 y 11).
3. **Clave con espacios al inicio o final:** no debe recortarse; Laravel recorta los textos por defecto (Tarea 3).
4. **PostgreSQL en otra zona horaria:** las fechas deben seguir en UTC (Tarea 2).
5. **Petición sin `Accept: application/json`** (por ejemplo, un `<Image>`): debe recibir JSON 401, no una redirección a `login` (Tarea 3).

## Estructura de archivos

```
Backend Laravel - Mano Dura/
  bootstrap/app.php                  Rutas, middleware y formato de errores
  routes/api.php                     Endpoints v1
  routes/salud.php                   GET /salud, sin prefijo
  routes/console.php                 Programación del vencimiento
  config/manodura.php                Horas, límites, administrador inicial, token de Expo
  app/Exceptions/ErrorApp.php        Error de negocio: estado, código, mensaje, detalles
  app/Http/Middleware/               ExigirRol, ValidarCuerpoJson
  app/Http/Controllers/Api/          Auth, Producto, Reserva, Cliente, Cuenta, Pago, Archivo, PushToken
  app/Http/Requests/                 Una clase por cuerpo validado
  app/Http/Resources/                Usuario, Producto, Reserva, Movimiento, Cliente, Pago, Archivo
  app/Models/                        Usuario, Cliente, Archivo, Producto, MovimientoStock,
                                     Reserva, ReservaItem, Pago, Movimiento, PushToken
  app/Services/                      Auth, Stock, Reservas, Cuentas, Pagos, Archivos, Avisos
  app/Support/                       ReglasReserva, Dinero, Fecha, Telefono
  database/migrations, seeders, factories
  tests/Unit, tests/Feature
  docker/, Dockerfile, render.yaml, docs/API.md, docs/postman/, README.md
```

---

### Task 1: Entorno, esqueleto y formato de errores

**Archivos:** proyecto base, `bootstrap/app.php`, `config/manodura.php`, `routes/salud.php`, `app/Exceptions/ErrorApp.php`, `app/Http/Middleware/ValidarCuerpoJson.php`, `tests/Feature/InfraestructuraTest.php`

**Produce:**
- `new ErrorApp(int $estado, string $codigo, string $mensaje, mixed $detalles = null)`
- Fábricas estáticas: `ErrorApp::conflicto($codigo, $mensaje, $detalles = null)`, `::noEncontrado($mensaje)`, `::prohibido($mensaje)`, `::noAutenticado($mensaje)`, `::validacion($mensaje, $detalles = null, $codigo = 'VALIDACION')`
- `config('manodura.*')`: `reserva_horas_vencimiento` (24), `limite_credito_defecto` (50), `intervalo_vencimiento_minutos` (5), `limite_intentos_auth` (20), `sembrar_demo` (false), `admin.correo|clave|nombre`, `expo_access_token`. Mismos nombres de variables de entorno que en Node.

- [ ] **Paso 1: PHP con PostgreSQL.** El PHP instalado (herd-lite 8.5) no incluye `pdo_pgsql`. Ejecutar `winget install PHP.PHP.8.4`. En su `php.ini`, habilitar `curl, fileinfo, mbstring, openssl, pdo_pgsql, pgsql, zip` y fijar `upload_max_filesize=6M`, `post_max_size=8M`. Ponerlo antes que herd-lite en el PATH.
  Verificar: `php -v` muestra 8.4 y `php -m` lista `pdo_pgsql`.
- [ ] **Paso 2: Bases locales.** Crear `manodura` y `manodura_test` en el PostgreSQL 17 local.
- [ ] **Paso 3: Proyecto.** `composer create-project laravel/laravel "Backend Laravel - Mano Dura" "^13.0"`, luego `git init` y `php artisan install:api`. En `composer.json`, `config.platform.php` = `8.4.0`. En `phpunit.xml`, `DB_CONNECTION=pgsql` y `DB_DATABASE=manodura_test`.
- [ ] **Paso 4: Pruebas que fallan** (`InfraestructuraTest`):

| Prueba | Verifica |
|---|---|
| `test_salud_verifica_la_base` | `GET /salud` → 200, `estado: ok`, `baseDatos: ok` |
| `test_ruta_inexistente` | `GET /api/v1/nada` → 404 `RUTA_NO_ENCONTRADA` |
| `test_json_mal_formado` | cuerpo `{mal` → 400 `JSON_INVALIDO` |
| `test_cuerpo_demasiado_grande` | JSON de más de 100 KB → 413 `CUERPO_DEMASIADO_GRANDE` |
| `test_error_interno_no_expone_detalles` | excepción con `app.debug=false` → 500 `ERROR_INTERNO`, sin `detalles` |

- [ ] **Paso 5:** `php artisan test --filter=InfraestructuraTest` → FALLA.
- [ ] **Paso 6: Implementar.** En `withRouting`: `apiPrefix: 'api/v1'` y `routes/salud.php` mediante `then:`, sin middleware de sesión. En `withExceptions`, traducir:

| Excepción | Respuesta |
|---|---|
| `ErrorApp` | la suya |
| `ValidationException` | 400 `VALIDACION`, `detalles: [{campo, mensaje}]` |
| `AuthenticationException` | 401 `NO_AUTENTICADO` |
| `NotFoundHttpException` | 404 `RUTA_NO_ENCONTRADA` |
| `ModelNotFoundException` (llega envuelta en la anterior) | 404 `NO_ENCONTRADO` |
| `ThrottleRequestsException` | 429 `DEMASIADOS_INTENTOS` |
| `PostTooLargeException` | 413 `ARCHIVO_DEMASIADO_GRANDE` |
| SQLSTATE `23505` / `23514` / `23503` | 409 `CONFLICTO` / `RESTRICCION_VIOLADA` / `REFERENCIA_INVALIDA` |
| Otra | 500 `ERROR_INTERNO` |

- [ ] **Paso 7:** repetir el comando → PASA.
- [ ] **Paso 8:** commit `feat: base de la API con formato de errores`.

---

### Task 2: Esquema, modelos y datos iniciales

**Archivos:** `database/migrations/*`, `app/Models/*`, `database/factories/*`, `database/seeders/DatabaseSeeder.php`, `app/Support/{Fecha,Dinero,Telefono}.php`, `config/database.php`, `tests/Feature/EsquemaTest.php`

**Produce:**
- Modelos con relaciones: `Usuario::cliente()`, `Cliente::usuario()|movimientos()|reservas()`, `Reserva::cliente()|items()`, `Pago::cliente()|archivo()`.
- `Fecha::iso(?CarbonInterface $f): ?string`, `Dinero::centavos(mixed $v): int`, `Dinero::numero(int $centavos): float`, `Telefono::normalizar(?string $t): string` (solo dígitos).

- [ ] **Paso 1: Pruebas que fallan:**

| Prueba | Verifica |
|---|---|
| `test_movimientos_no_admite_update_ni_delete` | ambas operaciones lanzan `QueryException` (cada una en un `DB::transaction` anidado) |
| `test_stock_negativo_es_rechazado` | `stock = -1` viola el `CHECK` |
| `test_codigo_unico_solo_entre_reservas_activas` | dos `Pendiente` con el mismo código fallan; una `Entregada` y una `Pendiente`, no |
| `test_sembrado_es_idempotente` | dos ejecuciones dejan 5 productos y 1 administrador |
| `test_fechas_en_utc_con_milisegundos` | con la zona de PHP y PostgreSQL en UTC, `Fecha::iso` devuelve `2026-12-10T21:38:43.280Z` para ese instante, tras guardarlo y releerlo |

- [ ] **Paso 2:** `php artisan test --filter=EsquemaTest` → FALLA.
- [ ] **Paso 3: Migraciones.** Una por tabla, con las columnas, `CHECK`, índices parciales y claves foráneas de `001_esquema_inicial.sql`. Los `CHECK`, índices parciales y el trigger de `002` van con `DB::statement`. Fechas con `timestampTz(..., 3)`. Eliminar la migración `users` de Laravel; conservar `cache` y `personal_access_tokens`.
- [ ] **Paso 4: Configuración.** `timezone => 'UTC'` en `app.php` y en la conexión `pgsql`. Proveedor de `auth.php` → `App\Models\Usuario`.
- [ ] **Paso 5: Modelos.** `Usuario` extiende `Authenticatable`, usa `HasApiTokens`, oculta `clave_hash` y devuelve esa columna en `getAuthPasswordName()`. `CREATED_AT`/`UPDATED_AT` apuntan a las columnas en español (`creado_en`; en `reservas`, `creada_en`). `$dateFormat = 'Y-m-d H:i:s.vP'`.
- [ ] **Paso 6: Sembrado.** Mismos datos y condiciones que `src/compartido/sembrado.js`. Clientes demo solo con `SEMBRAR_DEMO=true`.
- [ ] **Paso 7:** pruebas → PASA. `php artisan migrate:fresh --seed` termina sin errores.
- [ ] **Paso 8:** commit `feat: esquema, modelos y datos iniciales`.

---

### Task 3: Autenticación, roles y límite de intentos

**Archivos:** `AuthController`, `LoginRequest`, `RegistroRequest`, `UsuarioResource`, `app/Services/AuthServicio.php`, `ExigirRol.php`, `tests/Feature/AuthTest.php`

**Consume:** `ErrorApp`, `Telefono`, modelos.
**Produce:**
- `AuthServicio::iniciarSesion(string $correo, string $clave): array{token, usuario}`
- `AuthServicio::registrar(array $datos): array{token, usuario, clienteVinculado}`
- Middleware `rol:admin` y `rol:cliente` → 403 `PROHIBIDO`
- Ayudantes en `tests/TestCase.php`: `comoAdmin()`, `comoCliente(?Cliente $c = null)`

- [ ] **Paso 1:** portar a `AuthTest` los casos de los bloques `login` y `registro` de `tests/auth.test.js`. El caso "un administrador no puede crear reservas" pasa a la Tarea 8. El 403 de cliente se prueba con una ruta registrada dentro de la prueba.
- [ ] **Paso 2:** agregar las pruebas nuevas:

```php
public function test_la_clave_conserva_sus_espacios(): void
{
    $this->postJson('/api/v1/auth/registro', [
        'nombre' => 'Eva', 'correo' => 'eva@correo.com', 'clave' => ' 123456 ', 'telefono' => '0991112223',
    ])->assertCreated();
    $this->postJson('/api/v1/auth/login', ['correo' => 'eva@correo.com', 'clave' => '123456'])->assertUnauthorized();
    $this->postJson('/api/v1/auth/login', ['correo' => 'eva@correo.com', 'clave' => ' 123456 '])->assertOk();
}

public function test_sin_cabecera_accept_responde_json_401(): void
{
    $this->get('/api/v1/auth/yo')->assertUnauthorized()->assertJsonPath('error.codigo', 'NO_AUTENTICADO');
}

public function test_intento_21_devuelve_429(): void
{
    $datos = ['correo' => 'nadie@correo.com', 'clave' => 'incorrecta'];
    for ($i = 0; $i < 20; $i++) {
        $this->postJson('/api/v1/auth/login', $datos)->assertUnauthorized();
    }
    $this->postJson('/api/v1/auth/login', $datos)
        ->assertStatus(429)->assertJsonPath('error.codigo', 'DEMASIADOS_INTENTOS');
}

public function test_token_vencido_devuelve_401(): void
{
    $token = Usuario::factory()->create()->createToken('app')->plainTextToken;
    $this->travel(8)->days();
    $this->withToken($token)->getJson('/api/v1/auth/yo')->assertUnauthorized();
}
```

- [ ] **Paso 3:** `php artisan test --filter=AuthTest` → FALLA.
- [ ] **Paso 4: Implementar.** Reglas de campos según `auth.rutas.js`. En `bootstrap/app.php`: `trimStrings(except: ['clave'])`, `redirectGuestsTo(fn () => null)`, `trustProxies(at: '*')`. Limitador `auth` compartido por login y registro: 20 intentos cada 15 minutos por IP. Sanctum: `expiration => 10080`. El registro bloquea con `lockForUpdate()` el cliente de mostrador que va a vincular. Si el correo no existe, comparar igual contra un hash de relleno.
- [ ] **Paso 5:** pruebas → PASA. Commit `feat: registro, inicio de sesión y roles`.

---

### Task 4: Archivos

**Archivos:** `ArchivoController`, `ArchivoResource`, `app/Services/ArchivosServicio.php`, `tests/Feature/ArchivosTest.php`

**Produce:**
- `ArchivosServicio::guardar(?UploadedFile $archivo, Usuario $u, bool $publico = false, array $tipos = self::TIPOS_PERMITIDOS): Archivo`
- `ArchivosServicio::verificarAcceso(int $id, ?Usuario $u): Archivo` (404 si no puede verlo)
- Constantes `TIPOS_PERMITIDOS` (JPEG, PNG, WebP, PDF) y `TIPOS_IMAGEN` (sin PDF)

- [ ] **Paso 1: Pruebas que fallan:**

| Prueba | Verifica |
|---|---|
| `test_sube_y_descarga_los_mismos_bytes` | contenido descargado idéntico y `Content-Type` correcto |
| `test_privado_solo_dueno_o_admin` | dueño y administrador 200; otro cliente y anónimo 404 |
| `test_publico_sin_token` | 200 |
| `test_sin_archivo` | 400 `ARCHIVO_REQUERIDO` |
| `test_contenido_no_coincide_con_el_tipo` | texto declarado como PNG → 400 `TIPO_ARCHIVO_NO_PERMITIDO` |
| `test_acepta_4_mb` / `test_rechaza_mas_de_5_mb` | 201 / 413 `ARCHIVO_DEMASIADO_GRANDE` |

- [ ] **Paso 2:** ejecutar el filtro → FALLA.
- [ ] **Paso 3: Implementar.** Comprobar la firma binaria como en `subida.js`. Insertar los bytes con `decode(?, 'base64')`, porque PDO no acepta binario como texto; al leer, la columna llega como *stream*. No cargar `datos` en los listados. `GET /archivos/{id}` queda fuera de `auth:sanctum` y usa `auth('sanctum')->user()`. `UPLOAD_ERR_INI_SIZE` también responde 413.
- [ ] **Paso 4:** pruebas → PASA. Commit `feat: almacenamiento de archivos`.

---

### Task 5: Productos e inventario

**Archivos:** `ProductoController`, requests, `ProductoResource`, `app/Services/StockServicio.php`, `tests/Feature/ProductosTest.php`

**Consume:** `ArchivosServicio::guardar`.
**Produce:** `StockServicio::aplicarDelta(int $productoId, int $delta, string $motivo, ?string $referencia, ?int $usuarioId, bool $exigirActivo = false): Producto`. Se llama siempre dentro de una transacción.

- [ ] **Paso 1:** portar todos los casos de `tests/productos.test.js`, con las mismas aserciones.
- [ ] **Paso 2:** `php artisan test --filter=ProductosTest` → FALLA.
- [ ] **Paso 3: Implementar** los 9 endpoints de productos. `aplicarDelta` usa un solo `UPDATE ... SET stock = stock + ? WHERE id = ? AND stock + ? >= 0 RETURNING *`, nunca leer y luego escribir. Si no afecta filas, distingue 404, `PRODUCTO_NO_DISPONIBLE` y `STOCK_INSUFICIENTE` igual que `stock.js`. El conteo bloquea la fila antes de calcular la diferencia. `stock` en `PATCH` → 400.
- [ ] **Paso 4:** pruebas → PASA. Commit `feat: productos e inventario`.

---

### Task 6: Clientes y cuentas

**Archivos:** `ClienteController`, `CuentaController`, requests, `ClienteResource`, `MovimientoResource`, `app/Services/CuentasServicio.php`, `tests/Feature/CuentasTest.php`

**Produce:**
- `CuentasServicio::deuda(int $clienteId): float` (Σ cargos − Σ pagos + Σ ajustes)
- `CuentasServicio::limiteDe(Cliente $c): float`
- `CuentasServicio::verificarLimite(int $clienteId): void` (409 si deuda **>** límite)
- `CuentasServicio::anotar(int $clienteId, string $tipo, float $monto, string $origen, ?string $referencia, ?string $descripcion, ?int $usuarioId): Movimiento`

- [ ] **Paso 1:** portar el bloque `cuentas de clientes (administrador)` de `tests/entregas-credito.test.js`. Agregar `test_deuda_igual_al_limite_esta_permitida`, `test_deuda_mayor_al_limite_lanza_409` y `test_limite_null_vuelve_al_defecto` (50).
- [ ] **Paso 2:** `php artisan test --filter=CuentasTest` → FALLA.
- [ ] **Paso 3: Implementar** los 6 endpoints de `/clientes` y `GET /cuenta`. El listado calcula la deuda en la misma consulta, sin una consulta por cliente.
- [ ] **Paso 4:** pruebas → PASA. Commit `feat: clientes, deuda y movimientos`.

---

### Task 7: Notificaciones push

**Archivos:** `PushTokenController`, `app/Services/AvisosServicio.php`, `tests/Feature/PushTest.php`

**Produce:** `AvisosServicio::avisarAdmins(string $titulo, string $cuerpo, array $datos): void` y `::avisarCliente(int $clienteId, string $titulo, string $cuerpo, array $datos): void`. Nunca lanzan; se llaman **después** de confirmar la transacción.

- [ ] **Paso 1: Pruebas que fallan**, con `Http::fake()`:

| Prueba | Verifica |
|---|---|
| `test_registrar_es_idempotente_y_reasigna` | un token, dos usuarios → una fila, del último |
| `test_solo_el_dueno_quita_su_token` | otro usuario 404; dueño 204 |
| `test_envia_a_expo_con_datos` | POST a `https://exp.host/--/api/v2/push/send` con `to`, `title`, `body`, `data`, `sound: default` |
| `test_expo_caido_no_lanza` | con `ConnectionException`, el método termina normalmente |
| `test_borra_token_no_registrado` | `DeviceNotRegistered` elimina la fila |

- [ ] **Paso 2:** ejecutar el filtro → FALLA.
- [ ] **Paso 3: Implementar.** Lotes de 100, `timeout(5)`, `withToken` solo si hay `EXPO_ACCESS_TOKEN`. El registro de errores no incluye el token completo.
- [ ] **Paso 4:** pruebas → PASA. Commit `feat: notificaciones push`.

---

### Task 8: Reservas (crear, editar, avanzar, cancelar, vencer)

**Archivos:** `app/Support/ReglasReserva.php`, `ReservaController`, requests, `ReservaResource`, `app/Services/ReservasServicio.php`, `app/Console/Commands/VencerReservas.php`, `routes/console.php`, `tests/Unit/ReglasReservaTest.php`, `tests/Feature/ReservasTest.php`

**Consume:** `StockServicio`, `CuentasServicio::verificarLimite`, `AvisosServicio`.
**Produce:**
- `ReglasReserva`: constantes de estado, `ACTIVOS`, `CANCELABLES_POR_CLIENTE`, `SIGUIENTE`; `agruparItems`, `calcularDiferencias`, `generarCodigo`, `efectosDeEntrega(float $total, string $forma, ?float $pagado): array{cargo, pago}`
- `ReservasServicio::listar|obtener|crear|editar|avanzar|cancelar`, `vencerExpiradas(): int`, `obtenerAutorizada(int $id, Usuario $u, bool $bloquear = false): Reserva`

- [ ] **Paso 1:** portar `reglas puras` a `ReglasReservaTest`, y a `ReservasTest` el resto de `tests/reservas.test.js`, los bloques `límite de crédito` y `vencimiento` de `entregas-credito.test.js`, "Beto no ve ni modifica reservas de Ana" y "un administrador no puede crear reservas". La deuda inicial se crea con `CuentasServicio::anotar`.
- [ ] **Paso 2:** agregar `test_admin_no_recibe_la_clave_codigo` (`assertJsonMissingPath('reserva.codigo')`) y `test_expo_caido_no_impide_reservar` (201).
- [ ] **Paso 3:** `php artisan test --filter=Reserva` → FALLA.
- [ ] **Paso 4: Implementar** siguiendo `reservas.servicio.js`:
  - Una transacción por operación, con la reserva bloqueada por `lockForUpdate()`.
  - Productos procesados por id ascendente, para evitar bloqueos mutuos.
  - Código con `random_int`. Cada inserción va en un `DB::transaction` anidado (savepoint); ante `23505` se reintenta, hasta 20 veces.
  - Editar conserva nombre y precio copiados de los productos que ya estaban. Distinguir campo omitido (se conserva) de `null` (se borra) con `$request->has()`.
  - Vencimiento antes de listar u obtener, y comando `reservas:vencer` programado según `intervalo_vencimiento_minutos`.
- [ ] **Paso 5:** pruebas → PASA. Commit `feat: ciclo de vida de las reservas`.

---

### Task 9: Entrega con código y forma de pago

**Archivos:** `EntregarRequest`, `ReservasServicio`, `ReservaController`, `tests/Feature/EntregasTest.php`

**Consume:** `ReglasReserva::efectosDeEntrega`, `CuentasServicio::anotar`, `ArchivosServicio::verificarAcceso`.
**Produce:** `ReservasServicio::entregar(int $id, Usuario $u, array $datos): Reserva`

- [ ] **Paso 1:** portar el bloque `entregar` de `tests/entregas-credito.test.js`.
- [ ] **Paso 2:** `php artisan test --filter=EntregasTest` → FALLA.
- [ ] **Paso 3: Implementar.** Orden de validación: estado, código, monto parcial, acceso al comprobante. Entrega y movimientos en la misma transacción.
- [ ] **Paso 4:** pruebas → PASA. Commit `feat: entrega de reservas con forma de pago`.

---

### Task 10: Comprobantes de pago

**Archivos:** `PagoController`, requests, `PagoResource`, `app/Services/PagosServicio.php`, `tests/Feature/PagosTest.php`

**Produce:** `PagosServicio::subir|listar|obtener|aprobar|rechazar`

- [ ] **Paso 1:** portar el bloque `comprobantes de pago` de `tests/pagos-aislamiento.test.js`, más "Beto no ve pagos ni archivos de Ana" y "la cuenta de Beto solo muestra lo suyo". Agregar `test_aprobar_dos_veces_registra_un_solo_pago`: la segunda vez 409 `PAGO_YA_REVISADO` y un único movimiento.
- [ ] **Paso 2:** `php artisan test --filter=PagosTest` → FALLA.
- [ ] **Paso 3: Implementar.** Aprobar y rechazar bloquean la fila del pago antes de revisar su estado.
- [ ] **Paso 4:** `php artisan test` (todo) → PASA. Commit `feat: comprobantes de pago`.

---

### Task 11: Despliegue, Postman y documentación

**Archivos:** `Dockerfile`, `docker/php.ini`, `docker/inicio.sh`, `.dockerignore`, `render.yaml`, `.env.example`, `README.md`, `docs/API.md`, `docs/postman/ManoDura.postman_collection.json`

- [ ] **Paso 1: Imagen.** Render no tiene entorno nativo de PHP, por eso se usa Docker. Base `php:8.4-apache`, con `pdo_pgsql`, `opcache` y `mod_rewrite`; raíz web `public/`; Apache escucha en `$PORT`; `docker/php.ini` con 6M/8M; `composer install --no-dev --optimize-autoloader`.
- [ ] **Paso 2: Arranque** (`inicio.sh`): `config:cache`, `route:cache`, `migrate --force`, `db:seed --force`, `schedule:work` en segundo plano y Apache en primer plano con `exec`.
- [ ] **Paso 3: Prueba local.** Con Docker Desktop abierto, construir y ejecutar contra `manodura`. Verificar: `/salud` responde 200, una foto de 4 MB se sube bien y, con un producto de stock 1, cinco `POST /reservas` simultáneos dan exactamente un 201, cuatro 409 y stock final 0.
- [ ] **Paso 4: Documentación.** README con instalación, variables, pruebas y despliegue. Copiar `docs/API.md` y anotar la diferencia del id no numérico. Colección Postman con los 36 endpoints, variables `baseUrl` y `token`, sin credenciales reales.
- [ ] **Paso 5: Publicar (lo hace el equipo).** Crear el repositorio y la base en Neon. Crear en Render un servicio **nuevo** y cargar `APP_KEY`, `DB_URL` (conexión directa), `ADMIN_CORREO`, `ADMIN_CLAVE` y `EXPO_ACCESS_TOKEN`; `APP_DEBUG=false`. La clave del administrador no puede ser `123456`. Revisar antes los límites vigentes del plan gratuito.
- [ ] **Paso 6:** `GET https://<servicio-nuevo>/salud` → 200. Guardar capturas de Postman para el informe. Commit `build: despliegue con Docker en Render`.

---

### Task 12: Conectar la app y verificar de punta a punta

**Archivos (en `Mano-Dura/`):** `src/services/api.js:17`, `src/services/api.test.js`, `DOCUMENTACION.md`, `docs/LOGICA_DE_NEGOCIO.md`, `src/data/usuarios.js`, `src/screens/LoginScreen.jsx`

- [ ] **Paso 1: Ensayo sin tocar código.** `EXPO_PUBLIC_API_URL` apuntando a Laravel en `.env`; recorrer la lista del paso 4.
- [ ] **Paso 2:** cambiar `URL_POR_DEFECTO` a la URL nueva y actualizar las pruebas que la mencionen. `npm test` → PASA.
- [ ] **Paso 3:** eliminar el "Acceso rápido" y `src/data/usuarios.js`. Actualizar la documentación: Laravel en lugar de Node/Express. `npm run lint` sin errores.
- [ ] **Paso 4: Recorrido en un Android real:**
  - [ ] Registro, salir, entrar, cerrar y reabrir la app con la sesión activa.
  - [ ] Administrador: crear producto con foto y ubicación; reponer; contar.
  - [ ] Cliente: reservar, editar, cancelar.
  - [ ] Administrador: avanzar y entregar con código, en efectivo, crédito y parcial.
  - [ ] Cliente: subir comprobante. Administrador: aprobar uno y rechazar otro.
  - [ ] Llega la push de pedido nuevo y la de pedido listo.
  - [ ] Los registros aparecen en las tablas de Neon (captura para el informe).
- [ ] **Paso 5:** commit `feat: conectar la app al backend en Laravel`. Apagar el servicio Node solo después de la sustentación.

---

## Vuelta atrás

Hasta la Tarea 12 la app sigue usando Node. Después, basta restaurar `URL_POR_DEFECTO`. Las dos bases son independientes: lo registrado en una no aparece en la otra.

## Fuera de alcance

Requisitos de la guía que necesitan su propio plan: modo sin conexión, editar y eliminar productos desde la app, API externa pertinente, APK e informe. Los endpoints de productos que hacen falta ya quedan listos aquí.

## Reparto sugerido

La nota puede ajustarse por integrante según su dominio. Tras completar juntos las Tareas 1 a 3, las Tareas 4 y 5 (archivos e inventario), 6 y 10 (cuentas y pagos) y 7 a 9 (push, reservas y entregas) pueden tener responsables distintos. Respetar estas dependencias: 5 y 10 usan la 4; 8 usa 5, 6 y 7; 10 usa 6 y 7.
