# Mano Poderosa — Referencia de la API v1

Base: `https://<servidor>/api/v1` (salvo `GET /salud`). Cuerpos en JSON (`Content-Type: application/json`) excepto las subidas de archivos (`multipart/form-data`, campo `archivo`).

## Convenciones

- **Autenticación:** `Authorization: Bearer <token>` (token de `/auth/login` o `/auth/registro`). El token es un token opaco de Sanctum (`12|Xy…`), no un JWT: no lleva datos que se puedan leer, la app solo debe guardarlo y enviarlo. Vence a los 7 días o al cerrar sesión (`POST /auth/logout`).
- **Roles:** `admin` (tienda) y `cliente`. "Autenticado" = cualquiera de los dos.
- **Dinero:** número con 2 decimales (`6.3`). **Fechas:** ISO 8601 UTC (`2026-12-10T21:38:43.280Z`).
- **Fecha de la tienda:** los días (vencimiento de productos, aviso diario, estadísticas) se cuentan en la zona horaria `TIENDA_ZONA_HORARIA` (por defecto `America/Guayaquil`), aunque el servidor corre en UTC. Las fechas sin hora van como `"YYYY-MM-DD"`.
- **Estados de reserva:** `Pendiente` → `En preparación` → `Lista para retirar` → `Entregada`; además `Cancelada` y `Vencida` (finales).
- **Estados de pago:** `por_aprobar` → `aprobado` | `rechazado`.
- **Privacidad:** un cliente que pide algo de otro cliente recibe **404**.
- **Ids en la URL:** enteros de hasta 9 dígitos. Cualquier otro valor (`/productos/abc`) responde 404 `RUTA_NO_ENCONTRADA`.

### Diferencias con el backend Node

Rutas, verbos, nombres JSON, estados HTTP y valores de `codigo` son los mismos. Este backend agrega `codigoBarras`, `fechaVencimiento` y `stockMinimo` en los productos y `claveIdempotencia` al crear reservas, todos opcionales: una app que no los envía sigue funcionando. También agrega cuatro endpoints: `POST /auth/logout`, `POST /auth/clave`, `POST /productos/:id/salida` y `GET /estadisticas`. Además cambia lo siguiente:

| Caso | Este backend |
|---|---|
| Id no numérico en la URL | 404 `RUTA_NO_ENCONTRADA` (Node: 400 `VALIDACION`). |
| Token de sesión | Token opaco de Sanctum, guardado en la base, en vez del JWT de Node. Los tokens del backend Node no sirven aquí. |
| Límite de intentos de login y registro | Dos niveles: por correo e IP (solo rechazos) y por IP (todos). Node: 20 por IP. |
| Token de un usuario que ya no existe | 401 `NO_AUTENTICADO` con el mensaje genérico de token inválido. |
| `GET /archivos/{id}` con un token inválido o vencido | Se trata como sin token: 200 si el archivo es público, 404 `NO_ENCONTRADO` si es privado (Node: 401). |
| Cuerpo JSON que no es objeto ni arreglo (`5`, `"texto"`, `null`) | 400 `VALIDACION`, como si faltaran los campos (Node: 400 `JSON_INVALIDO`). |
| `clave` con solo espacios en el login | 400 `VALIDACION`. |
| Textos con el carácter nulo (`\u0000`) | 400 `VALIDACION`. |
| `""` en campos opcionales (`imagenUrl`, `horaRetiro`, `nota`, `limiteCredito`…) | Equivale a `null`. |
| `true`/`false` donde va un monto | 400 `VALIDACION`. |
| Reposición que supera el máximo de stock (2147483647) | 409 `CONFLICTO`. |
| `horaRetiro` cuyo vencimiento pasa del año 9999 | 400 `VALIDACION`. |

### Formato de error

```json
{ "error": { "codigo": "STOCK_INSUFICIENTE", "mensaje": "No hay stock suficiente de \"Papas fritas\".", "detalles": { "productoId": 3, "disponible": 3, "solicitado": 99 } } }
```

| HTTP | `codigo` | Cuándo |
|---|---|---|
| 400 | `VALIDACION` | Datos inválidos; `detalles` = `[{ campo, mensaje }]`. |
| 400 | `JSON_INVALIDO`, `ARCHIVO_REQUERIDO`, `TIPO_ARCHIVO_NO_PERMITIDO`, `ARCHIVO_INVALIDO`, `HORA_RETIRO_INVALIDA`, `MONTO_PAGADO_INVALIDO` | Ver cada endpoint. |
| 401 | `NO_AUTENTICADO` | Falta token, token inválido/expirado o credenciales incorrectas. |
| 403 | `PROHIBIDO` | El rol no permite la acción. |
| 404 | `NO_ENCONTRADO`, `RUTA_NO_ENCONTRADA` | No existe o no es tuyo. |
| 409 | `STOCK_INSUFICIENTE`, `PRODUCTO_NO_DISPONIBLE`, `TRANSICION_INVALIDA`, `RESERVA_NO_EDITABLE`, `CODIGO_INCORRECTO`, `LIMITE_CREDITO_SUPERADO`, `PAGO_YA_REVISADO`, `CORREO_EN_USO`, `TELEFONO_EN_USO`, `CODIGO_BARRAS_EN_USO`, `CODIGO_NO_DISPONIBLE`, `CONFLICTO` | Regla de negocio. |
| 413 | `ARCHIVO_DEMASIADO_GRANDE`, `CUERPO_DEMASIADO_GRANDE` | Archivo > 5 MB o JSON > 100 KB. |
| 429 | `DEMASIADOS_INTENTOS` | Límite de login/registro (ver abajo). Trae la cabecera `Retry-After` con los segundos de espera. |
| 500 | `ERROR_INTERNO` | Error inesperado (sin detalles en producción). |

### Objetos comunes

**Usuario**
```json
{ "id": 2, "correo": "ana@mitienda.com", "nombre": "Ana", "rol": "cliente", "clienteId": 1 }
```
`clienteId` es `null` para administradores.

**Producto**
```json
{ "id": 1, "nombre": "Agua mineral 1L", "codigoBarras": "2000000000015", "precio": 1.2, "stock": 10, "imagenUrl": "/api/v1/archivos/7",
  "latitud": -0.18, "longitud": -78.47, "precision": 12, "activo": true,
  "fechaVencimiento": "2026-12-20", "stockMinimo": 5, "diasParaVencer": 7,
  "creadoEn": "2026-12-10T21:38:42.261Z", "actualizadoEn": "2026-12-10T21:38:42.261Z" }
```
`codigoBarras` es un **texto** de 8 a 14 dígitos (conserva los ceros a la izquierda) o `null`. Es único entre los productos activos: uno dado de baja deja libre su código.

`fechaVencimiento` es `"YYYY-MM-DD"` o `null`. `stockMinimo` es un entero de 0 a 100000 o `null` (`null` = la app usa su umbral por defecto de stock bajo). `diasParaVencer` se calcula con la fecha de la tienda: `0` vence hoy, negativo si ya venció, `null` sin fecha.

`imagenUrl` es relativa al servidor (anteponer el dominio) o la URL externa que haya guardado el administrador.

**Reserva**
```json
{ "id": 12, "clienteId": 1, "cliente": { "id": 1, "nombre": "Ana", "telefono": "0990000001" },
  "estado": "Pendiente", "codigo": "2143", "nota": "Sin bolsa", "horaRetiro": null,
  "venceEn": "2026-12-11T21:38:43.280Z",
  "items": [ { "productoId": 1, "nombre": "Agua mineral 1L", "precio": 1.2, "cantidad": 2, "subtotal": 2.4 } ],
  "total": 2.4, "formaPago": null, "montoPagado": null, "comprobanteArchivoId": null,
  "entregadaEn": null, "creadaEn": "2026-12-10T21:38:43.280Z", "actualizadaEn": "2026-12-10T21:38:43.280Z" }
```
`codigo` **solo aparece para el cliente dueño**; el administrador no lo recibe (debe pedírselo al cliente). `nombre` y `precio` de los ítems son una copia del momento de la reserva.

**Movimiento** (libro de la cuenta)
```json
{ "id": 5, "clienteId": 1, "tipo": "cargo", "monto": 6.3, "efecto": 6.3, "origen": "reserva",
  "referencia": "12", "descripcion": "Reserva #12 entregada", "creadoPor": 1, "creadoEn": "…" }
```
`tipo`: `cargo` | `pago` | `ajuste`. `origen`: `reserva` | `manual` | `comprobante` | `entrega`. `efecto` es el impacto con signo en la deuda (pago = negativo; ajuste puede ser ±).

**Cliente** (vista del administrador)
```json
{ "id": 1, "nombre": "Ana", "telefono": "0990000001", "correo": "ana@mitienda.com", "tieneCuenta": true,
  "usuarioId": 2, "limitePersonalizado": null, "limiteCredito": 50, "deuda": 6.3, "creadoEn": "…" }
```
`limiteCredito` es el límite efectivo (personal o el valor por defecto).

**Pago** (comprobante)
```json
{ "id": 3, "clienteId": 1, "cliente": { "id": 1, "nombre": "Ana", "telefono": "0990000001" },
  "monto": 10.3, "estado": "por_aprobar", "nota": null, "motivoRechazo": null,
  "archivoId": 9, "archivoUrl": "/api/v1/archivos/9", "revisadoPor": null, "revisadoEn": null, "creadoEn": "…" }
```

---

## Salud

### `GET /salud` — público
`200 { "estado": "ok", "baseDatos": "ok", "hora": "…" }` · `503 { "estado": "error", "baseDatos": "sin conexión" }`

---

## Autenticación

### Límite de intentos (login, registro y cambio de clave)

Cada 15 minutos, con valores configurables:

- **Por correo e IP:** 10 rechazos (clave incorrecta `401`, `409` de registro o clave actual incorrecta al cambiarla). Un acierto o un formulario inválido (`400`) no cuentan. El correo se compara en minúsculas y sin espacios; en el cambio de clave es el del usuario autenticado, y el cupo es el mismo que el del login.
- **Por IP:** 300 peticiones de login, registro y cambio de clave, correctas o no. Una red compartida (un aula) usa una sola IP.

Superar cualquiera responde `429 DEMASIADOS_INTENTOS`, incluso con la clave correcta.

### `POST /auth/registro` — público (con límite de intentos)
Crea un usuario **cliente**. Si existe un cliente de mostrador sin cuenta con el mismo teléfono (solo dígitos), se vincula a él y hereda su historial (flujo 7).
```json
{ "nombre": "Ana", "correo": "ana@correo.com", "clave": "123456", "telefono": "+593 99 000 0001" }
```
- `nombre` 2–120; `correo` válido; `clave` ≥ 6; `telefono` 7–15 dígitos (se guardan solo los dígitos).

`201`
```json
{ "token": "12|Xy…", "usuario": { "id": 4, "correo": "ana@correo.com", "nombre": "Ana", "rol": "cliente", "clienteId": 3 }, "clienteVinculado": false }
```
Errores: 400 `VALIDACION`, 409 `CORREO_EN_USO`, 409 `TELEFONO_EN_USO`, 429.

### `POST /auth/login` — público (con límite de intentos)
```json
{ "correo": "ana@mitienda.com", "clave": "123456" }
```
`200 { "token": "12|Xy…", "usuario": { … } }` · Errores: 400, 401 `NO_AUTENTICADO` ("Correo o clave incorrectos."), 429.

### `POST /auth/logout` — autenticado
Cuerpo opcional:
```json
{ "pushToken": "ExponentPushToken[xxxxxxxx]" }
```
Borra **solo el token de esta sesión**: las de otros dispositivos siguen abiertas. Si llega `pushToken` y es del usuario, también borra ese registro de avisos; si no existe o es de otro usuario, no lo toca y no falla. Después, ese token responde 401.
`204` (sin cuerpo) · Errores: 400 (`pushToken` que no es texto, supera 300 caracteres o no tiene el formato de Expo), 401.

### `POST /auth/clave` — autenticado (con límite de intentos)
```json
{ "claveActual": "123456", "claveNueva": "otra-clave", "pushToken": "ExponentPushToken[xxxxxxxx]" }
```
`claveNueva` con las reglas del registro (6 a 200 caracteres) y distinta de la actual; las claves conservan sus espacios. Cierra **las demás sesiones** del usuario: el token de esta petición sigue sirviendo.

`pushToken` es opcional, con el formato de `POST /auth/logout` (`ExponentPushToken[…]`, hasta 300 caracteres): el token Expo de este dispositivo. Se borran **todos los registros de avisos del usuario salvo ese**, así un dispositivo expulsado deja de recibir notificaciones. Sin `pushToken`, o con uno que no es del usuario, se borran todos los suyos (la app debe volver a registrar el de este dispositivo con `POST /push-tokens`).
`204` (sin cuerpo) · Errores: 400 `VALIDACION` (con `claveActual` incorrecta: `detalles: [{ "campo": "claveActual", "mensaje": "La clave actual no es correcta." }]`; también si otra petición cambió la clave mientras tanto; `pushToken` que no es texto, supera 300 caracteres o no tiene el formato de Expo), 401, 429.

### `GET /auth/yo` — autenticado
`200 { "usuario": { … } }` · Errores: 401.

---

## Productos

### `GET /productos` — autenticado
Clientes: solo activos. Administrador: activos, o todos con `?incluirInactivos=true`.
`200 { "productos": [Producto, …] }` (orden por nombre).

Cuando la consulta es de un administrador, después de responder se revisa el aviso diario de productos por vencer (ver [Notificaciones push](#notificaciones-push)). Un fallo de ese aviso no afecta la respuesta.

### `GET /productos/:id` — autenticado
`200 { "producto": Producto }` · 404 si no existe (o si está inactivo y quien consulta es cliente).

### `POST /productos` — admin
```json
{ "nombre": "Leche 1L", "precio": 1.05, "stock": 3, "codigoBarras": "2000000000022", "imagenUrl": null, "latitud": -0.18, "longitud": -78.47, "precision": 12 }
```
```json
{ "fechaVencimiento": "2026-12-20", "stockMinimo": 5 }
```
`precio` > 0; `stock` entero ≥ 0 (por defecto 0); `codigoBarras` opcional, siempre como texto (un número JSON es 400). `fechaVencimiento` opcional, `"YYYY-MM-DD"` de una fecha que exista entre 2000 y 2099 (se permite una pasada) o `null`; `stockMinimo` opcional, entero de 0 a 100000 o `null`. Registra movimiento de stock `alta`.
`201 { "producto": Producto }` · Errores: 400, 403, 409 `CODIGO_BARRAS_EN_USO` ("Ya existe un producto con ese código de barras.").

### `PATCH /productos/:id` — admin
Cualquier subconjunto de `nombre`, `precio`, `codigoBarras` (`null` o `""` lo borra), `imagenUrl`, `latitud`, `longitud`, `precision`, `fechaVencimiento`, `stockMinimo` (`null` los borra), `activo`. **No acepta `stock`** (usar reposición o conteo) → 400.
`200 { "producto": Producto }` · Errores: 400, 403, 404, 409 `CODIGO_BARRAS_EN_USO` (también al reactivar un producto cuyo código ya usa otro).

### `DELETE /productos/:id` — admin
Baja lógica (`activo = false`); las reservas existentes no cambian. Reactivar con `PATCH { "activo": true }`.
`200 { "producto": Producto }`

### `POST /productos/:id/reposicion` — admin
```json
{ "cantidad": 5, "nota": "Proveedor X" }
```
Suma stock (`cantidad` entero > 0). Movimiento `reposicion`. `200 { "producto": Producto }` · Errores: 400, 403, 404.

### `POST /productos/:id/salida` — admin
```json
{ "cantidad": 2, "nota": "Producto dañado" }
```
Resta stock sin una venta (dañado, vencido, consumo propio). Mismas reglas y mensajes que la reposición: `cantidad` entero ≥ 1, `nota` opcional hasta 200 caracteres. Es atómica: con peticiones simultáneas el stock nunca queda negativo. Movimiento `ajuste` con la nota como referencia.
`200 { "producto": Producto }` · Errores: 400, 403, 404, 409 `STOCK_INSUFICIENTE` (`detalles: { productoId, disponible, solicitado }`; no cambia nada).

### `POST /productos/:id/conteo` — admin
```json
{ "stock": 7 }
```
Reemplaza el stock por lo contado (≥ 0). Movimiento `conteo` con la diferencia. `200 { "producto": Producto }`.

### `POST /productos/:id/imagen` — admin, `multipart/form-data`
Campo `archivo`: JPEG, PNG o WebP, ≤ 5 MB. Se guarda como archivo **público** y actualiza `imagenUrl`.
`200 { "producto": Producto }` · Errores: 400 `ARCHIVO_REQUERIDO`/`TIPO_ARCHIVO_NO_PERMITIDO`, 413, 404.

### `GET /productos/:id/movimientos-stock` — admin
```json
{ "movimientos": [ { "id": 9, "productoId": 1, "delta": -2, "stockResultante": 8, "motivo": "reserva", "referencia": "reserva 12", "usuarioId": 2, "creadoEn": "…" } ] }
```
`motivo`: `alta` | `reposicion` | `conteo` | `reserva` | `edicion_reserva` | `cancelacion` | `vencimiento` | `ajuste`. Más reciente primero.

---

## Reservas

Antes de listar u obtener reservas se vencen las que pasaron su plazo. Después de responder se envían los avisos de reservas por vencer pendientes.

### `GET /reservas` — autenticado
Cliente: solo las suyas. Administrador: todas. Filtros: `?estado=Pendiente` (nombre exacto del estado, URL-encoded), `?clienteId=3` (solo admin; ignorado para clientes).
`200 { "reservas": [Reserva, …] }` (más reciente primero).

### `GET /reservas/:id` — autenticado (dueño o admin)
`200 { "reserva": Reserva }` · 404.

### `POST /reservas` — cliente
```json
{ "items": [ { "productoId": 1, "cantidad": 2 }, { "productoId": 3, "cantidad": 1 } ],
  "nota": "Sin bolsa", "horaRetiro": "2026-12-11T18:00:00Z",
  "claveIdempotencia": "3f0c8a52-6f0e-4d0b-9a35-0c1d2e3f4a5b" }
```
- 1–50 ítems; `cantidad` entera 1–1000; productos repetidos se suman.
- `horaRetiro` opcional (ISO con zona); no puede estar en el pasado. `venceEn = (horaRetiro ?? ahora) + RESERVA_HORAS_VENCIMIENTO`.
- Todo o nada: descuenta (aparta) stock, copia nombre y precio, genera `codigo` de 4 dígitos. Push "Nuevo pedido" a los administradores.
- `claveIdempotencia` opcional (UUID): permite repetir el envío sin duplicar la reserva, por ejemplo si se perdió la respuesta. Es única por cliente.
  - Si la clave ya se usó, responde **`200`** con la reserva original **en su estado actual**, sin apartar stock ni avisar otra vez. Vale aunque el stock se haya agotado, la deuda supere el límite o la hora de retiro haya pasado.
  - El cuerpo debe seguir siendo válido, pero su contenido no se compara: con datos distintos también devuelve la original. Para otro pedido, generar otra clave.
  - Un intento rechazado (4xx) no gasta la clave: se puede corregir y reenviar con la misma.

`201 { "reserva": Reserva }`, o `200` si la clave ya se había usado · Errores: 400 (`VALIDACION`, `HORA_RETIRO_INVALIDA`), 403 (admin), 404 (producto inexistente), 409 `STOCK_INSUFICIENTE` (`detalles: { productoId, disponible, solicitado }`), 409 `PRODUCTO_NO_DISPONIBLE` (inactivo), 409 `LIMITE_CREDITO_SUPERADO` (`detalles: { deuda, limiteCredito }`).

### `PUT /reservas/:id` — cliente dueño, solo `Pendiente`
Mismo cuerpo que crear, sin `claveIdempotencia` (se ignora). Reemplaza los ítems: el stock se ajusta por la diferencia; los productos que ya estaban conservan el nombre/precio copiados. `nota`/`horaRetiro` omitidos se conservan (`null` los borra).
`200 { "reserva": Reserva }` · Errores: 400, 404, 409 `RESERVA_NO_EDITABLE`, 409 `STOCK_INSUFICIENTE`/`PRODUCTO_NO_DISPONIBLE` (no se cambia nada).

### `POST /reservas/:id/avanzar` — admin
Avanza **un** paso: `Pendiente → En preparación → Lista para retirar`. Cuerpo opcional `{ "estado": "En preparación" }` para confirmar el destino esperado (si no coincide → 409). Al llegar a "Lista para retirar" se envía push "Tu pedido está listo" al cliente.
`200 { "reserva": Reserva }` · Errores: 403, 404, 409 `TRANSICION_INVALIDA` (`detalles: { estadoActual, siguientePermitido }`).

### `POST /reservas/:id/cancelar` — cliente dueño o admin
Cliente: solo en `Pendiente` o `En preparación`. Admin: cualquier estado no final. Devuelve el stock; no genera cargo.
`200 { "reserva": Reserva }` · Errores: 404, 409 `TRANSICION_INVALIDA`.

### `POST /reservas/:id/entregar` — admin
Solo desde `Lista para retirar` y con el código correcto.
```json
{ "codigo": "2143", "formaPago": "parcial", "montoPagado": 2.5, "comprobanteArchivoId": 9 }
```
| `formaPago` | Movimientos generados |
|---|---|
| `efectivo` / `transferencia` | cargo por el total + pago por el total (deuda igual) |
| `credito` | solo cargo por el total (deuda sube) |
| `parcial` | cargo por el total + pago por `montoPagado` (obligatorio, 0 < monto < total) |

`comprobanteArchivoId` opcional (subido antes con `POST /archivos`). Todo en una transacción. La respuesta incluye `formaPago`, `montoPagado` y `entregadaEn`.
`200 { "reserva": Reserva }` · Errores: 400 (`VALIDACION`, `MONTO_PAGADO_INVALIDO`), 403, 404, 409 `TRANSICION_INVALIDA`, 409 `CODIGO_INCORRECTO`.

---

## Estadísticas

### `GET /estadisticas` — admin
`?dias=7` (entero de 1 a 31, por defecto 7). Un elemento por día, del más viejo a hoy, en días de la tienda, aunque no haya movimiento.
```json
{ "dias": [ { "fecha": "2026-12-07", "pedidos": 0, "entregados": 0, "ventas": 0 }, …,
            { "fecha": "2026-12-13", "pedidos": 3, "entregados": 2, "ventas": 12.4 } ],
  "totales": { "pedidos": 9, "entregados": 5, "ventas": 31.85 } }
```
- `pedidos`: reservas creadas ese día (cualquier estado).
- `entregados`: reservas entregadas ese día.
- `ventas`: **total vendido** de esas reservas, la suma de sus ítems. **Incluye lo fiado (crédito) y lo que falta de los pagos parciales**: es lo vendido, no lo cobrado (la app lo muestra como "Vendido"). Lo cobrado y la deuda están en los movimientos de cada cliente.

Errores: 400 `VALIDACION` (`dias` fuera de rango o no entero), 401, 403.

---

## Cuenta del cliente

### `GET /cuenta` — cliente
```json
{ "cliente": Cliente, "deuda": 6.3, "limiteCredito": 50, "movimientos": [Movimiento, …] }
```
Movimientos del más reciente al más antiguo.

---

## Clientes (administrador)

Todas requieren rol `admin`.

### `GET /clientes`
Filtro opcional `?busqueda=ana` (nombre o teléfono). `200 { "clientes": [Cliente, …] }` con deuda calculada.

### `POST /clientes` — cliente de mostrador
```json
{ "nombre": "Don Pepe", "telefono": "099 555 1234", "limiteCredito": 30 }
```
`limiteCredito` opcional (`null` = valor por defecto). `201 { "cliente": Cliente }` · 409 `TELEFONO_EN_USO`.

### `GET /clientes/:id`
`200 { "cliente": Cliente & { "movimientos": [Movimiento, …] } }` · 404.

### `PATCH /clientes/:id/limite-credito`
```json
{ "limiteCredito": 80 }
```
`null` vuelve al valor por defecto. `200 { "cliente": Cliente }`.

### `POST /clientes/:id/cargos` — cargo directo (venta fiada en mostrador)
```json
{ "monto": 4, "descripcion": "Pan y leche" }
```
`201 { "movimiento": Movimiento }` (tipo `cargo`, origen `manual`).

### `POST /clientes/:id/ajustes` — corrección
```json
{ "monto": -1.5, "descripcion": "Error de cobro del 20/10" }
```
`monto` ≠ 0 con signo (+ sube la deuda, − la baja); `descripcion` obligatoria. `201 { "movimiento": Movimiento }`.

---

## Pagos (comprobantes)

### `POST /pagos` — cliente, `multipart/form-data`
Campos: `archivo` (JPEG/PNG/WebP/PDF ≤ 5 MB), `monto` (> 0), `nota` (opcional). El archivo queda **privado**. La deuda **no cambia** hasta aprobar. Push "Nuevo comprobante" a los administradores.
`201 { "pago": Pago }` · Errores: 400 (`ARCHIVO_REQUERIDO`, `TIPO_ARCHIVO_NO_PERMITIDO`, `VALIDACION`), 403, 413.

### `GET /pagos` — autenticado
Cliente: los suyos. Admin: todos; filtros `?estado=por_aprobar` y `?clienteId=3`. `200 { "pagos": [Pago, …] }`.

### `GET /pagos/:id` — dueño o admin
`200 { "pago": Pago }` · 404.

### `POST /pagos/:id/aprobar` — admin
Pasa a `aprobado` y registra un movimiento `pago` (origen `comprobante`). Push "Tu pago fue aprobado".
`200 { "pago": Pago }` · Errores: 404, 409 `PAGO_YA_REVISADO`.

### `POST /pagos/:id/rechazar` — admin
```json
{ "motivo": "La captura no es legible" }
```
Pasa a `rechazado` (sin movimiento). Push "Tu pago fue rechazado" con el motivo.
`200 { "pago": Pago }` · Errores: 400, 404, 409 `PAGO_YA_REVISADO`.

---

## Archivos

### `POST /archivos` — autenticado, `multipart/form-data`
Campo `archivo` (JPEG/PNG/WebP/PDF ≤ 5 MB; se verifica la firma del contenido). Queda privado del usuario que lo sube (uso típico: el administrador adjunta la captura al entregar con transferencia).
```json
{ "archivo": { "id": 9, "mime": "application/pdf", "tamano": 48213, "nombreOriginal": "captura.pdf", "publico": false, "url": "/api/v1/archivos/9", "creadoEn": "…" } }
```

### `GET /archivos/:id` — público si el archivo es público; si es privado, dueño o admin (con token)
Devuelve el binario con su `Content-Type`. Privado sin permiso → 404.
En React Native: `<Image source={{ uri: base + url, headers: { Authorization: 'Bearer …' } }} />`.

---

## Notificaciones push

### `POST /push-tokens` — autenticado
```json
{ "token": "ExponentPushToken[xxxxxxxx]", "plataforma": "android" }
```
`token` con el formato de Expo: `ExponentPushToken[…]` o `ExpoPushToken[…]`, hasta 300 caracteres; otro valor es 400 en `token` ("El token no tiene el formato de Expo (ExponentPushToken[...])."). `plataforma`: `android` | `ios` | `web` (opcional). Si el token ya existía (otro usuario en el mismo celular) se reasigna al usuario actual. Los tokens guardados antes con otro formato no reciben avisos y se pueden quitar con `DELETE /push-tokens`, que no exige el formato.
`201 { "pushToken": { "id": 1, "token": "…", "plataforma": "android", "actualizadoEn": "…" } }`

### `DELETE /push-tokens` — autenticado
Para dejar de recibir avisos sin cerrar sesión. Al cerrar sesión basta enviar `pushToken` a `POST /auth/logout`.
```json
{ "token": "ExponentPushToken[xxxxxxxx]" }
```
`204` · 404 si el token no es del usuario.

**Avisos que envía el servidor** (`data.tipo` para navegar en la app):

| Evento | Destinatario | Título | `data` |
|---|---|---|---|
| Reserva creada | administradores | Nuevo pedido | `{ tipo: "reserva_nueva", reservaId }` |
| Reserva "Lista para retirar" | cliente | Tu pedido está listo | `{ tipo: "reserva_lista", reservaId }` |
| Comprobante subido | administradores | Nuevo comprobante | `{ tipo: "pago_nuevo", pagoId }` |
| Pago aprobado | cliente | Tu pago fue aprobado | `{ tipo: "pago_aprobado", pagoId }` |
| Pago rechazado | cliente | Tu pago fue rechazado (cuerpo con el motivo) | `{ tipo: "pago_rechazado", pagoId }` |
| Productos por vencer (una vez por día como máximo) | administradores | Productos por vencer (cuerpo con la cantidad y el más próximo) | `{ tipo: "productos_por_vencer", cantidad }` |
| Reserva activa a menos de `AVISO_RESERVA_HORAS_ANTES` horas de vencer (una vez por reserva) | cliente | Tu pedido está por vencer | `{ tipo: "reserva_por_vencer", reservaId }` |

**Productos por vencer:** cuenta los productos activos con stock que vencen dentro de `DIAS_AVISO_VENCIMIENTO` días (por defecto 7) o ya vencieron. El programador lo intenta cada hora de 08:00 a 20:00 de la tienda y también se revisa cuando un administrador consulta `GET /productos` (en el plan gratuito de Render el servidor se duerme). Una marca en la base por día de la tienda asegura un solo envío aunque dos procesos lo intenten a la vez. Si ese día no hay productos que avisar, o ningún administrador tiene un dispositivo registrado, no se marca.

**Reserva por vencer:** va en la misma pasada que vence reservas (programador cada `INTERVALO_VENCIMIENTO_MINUTOS` y consultas de reservas). Cada reserva se marca antes de enviar, con una actualización condicionada a que siga activa y sin aviso: nunca se envía dos veces. Solo se toman las reservas de clientes con algún dispositivo registrado; las demás esperan sin marcar hasta que el cliente registre su token o la reserva venza.

**Al registrar un dispositivo** (`POST /push-tokens`), después de responder se envían los avisos de vencimiento que esperaban: el de productos por vencer si es un administrador, el de sus reservas por vencer si es un cliente. Así el aviso llega en el primer ingreso, aunque la app haya listado antes de registrar el token. Un aviso sin ningún destinatario cuenta como no enviado: su marca se deshace y otra pasada lo reintenta. Todos los avisos de una pasada viajan juntos, en lotes de hasta 100 mensajes.

**Avisos dentro de una consulta:** en `GET /productos` y `GET /reservas` el envío corre después de armar la respuesta, pero con Apache (la imagen publicada) el cliente espera a que termine. Por eso ahí se usan tiempos cortos (2 s para conectar, 4 s en total) y a lo sumo 50 reservas por pasada (un lote); el resto sale en la siguiente. Medido con 0,1 CPU y Expo sin responder: la consulta pasa de ~0,2 s a ~2,2 s en la que envía. El programador usa 3 s y 5 s, sin tope. Si es seguro que el aviso no llegó a Expo (no se pudo conectar o rechazó el lote entero), la marca se deshace y otra pasada lo reintenta; un corte a mitad de envío conserva la marca, porque Expo pudo recibirlo y reintentar lo duplicaría.

---

## Resumen de endpoints (40)

Colección de Postman: [`postman/ManoDura.postman_collection.json`](postman/ManoDura.postman_collection.json).

| Método | Ruta | Rol |
|---|---|---|
| GET | `/salud` | público |
| POST | `/auth/registro` | público |
| POST | `/auth/login` | público |
| POST | `/auth/logout` | autenticado |
| POST | `/auth/clave` | autenticado |
| GET | `/auth/yo` | autenticado |
| GET | `/productos` | autenticado |
| GET | `/productos/:id` | autenticado |
| POST | `/productos` | admin |
| PATCH | `/productos/:id` | admin |
| DELETE | `/productos/:id` | admin |
| POST | `/productos/:id/reposicion` | admin |
| POST | `/productos/:id/salida` | admin |
| POST | `/productos/:id/conteo` | admin |
| POST | `/productos/:id/imagen` | admin |
| GET | `/productos/:id/movimientos-stock` | admin |
| GET | `/reservas` | autenticado |
| GET | `/reservas/:id` | dueño / admin |
| POST | `/reservas` | cliente |
| PUT | `/reservas/:id` | cliente dueño |
| POST | `/reservas/:id/avanzar` | admin |
| POST | `/reservas/:id/cancelar` | dueño / admin |
| POST | `/reservas/:id/entregar` | admin |
| GET | `/estadisticas` | admin |
| GET | `/cuenta` | cliente |
| GET | `/clientes` | admin |
| POST | `/clientes` | admin |
| GET | `/clientes/:id` | admin |
| PATCH | `/clientes/:id/limite-credito` | admin |
| POST | `/clientes/:id/cargos` | admin |
| POST | `/clientes/:id/ajustes` | admin |
| POST | `/pagos` | cliente |
| GET | `/pagos` | autenticado |
| GET | `/pagos/:id` | dueño / admin |
| POST | `/pagos/:id/aprobar` | admin |
| POST | `/pagos/:id/rechazar` | admin |
| POST | `/archivos` | autenticado |
| GET | `/archivos/:id` | según visibilidad |
| POST | `/push-tokens` | autenticado |
| DELETE | `/push-tokens` | autenticado |
