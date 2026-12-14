# Evidencia: recorrido de la API con Newman

| Dato | Resultado |
|---|---|
| Fecha | 14 de diciembre de 2026 |
| Colección | [`ManoDura.postman_collection.json`](../postman/ManoDura.postman_collection.json) |
| Servidor | Local (PHP 8.4), base PostgreSQL recién creada con `migrate --seed` y `DemoSeeder` |
| Peticiones | 57, que cubren los 40 endpoints |
| Comprobaciones | 104 correctas, 0 fallidas |
| Tiempo medio de respuesta | 336 ms (servidor de desarrollo de PHP en Windows; no representa el rendimiento publicado) |

Salida completa: [`newman-salida.txt`](newman-salida.txt). Es la salida tal como la imprimió Newman (reporte `cli`). No contiene tokens ni claves.

## Qué se comprueba

| Carpeta | Comprobaciones principales |
|---|---|
| Salud | El servicio y la base responden. |
| Autenticación | Registro, inicio de sesión, rol de cada cuenta y 401 con clave incorrecta. Cambio de clave: 400 en `claveActual` si es incorrecta, 204 (con el `pushToken` del dispositivo) y luego inicio de sesión con la clave nueva. |
| Productos | Alta con código de barras, fecha de vencimiento (con `diasParaVencer`) y stock mínimo; 400 con una fecha que no existe; 409 si el código se repite, 403 para un cliente, stock por reposición, salida (409 si no alcanza) y conteo con su historial, baja y reactivación. |
| Reservas | Repetir el envío con la misma `claveIdempotencia` devuelve 200, la misma reserva y un solo descuento de stock; 409 sin stock; avance por estados; el administrador no ve el código de retiro; 409 con código incorrecto; entrega con pago parcial; cancelación. |
| Estadísticas | Siete días del más viejo a hoy, con las reservas y la entrega del recorrido; 400 con `dias` fuera de rango. |
| Cuenta y clientes | La deuda es la suma de los movimientos. |
| Pagos | Comprobante por aprobar, aprobado y rechazado con su motivo. |
| Archivos | Un archivo privado responde 404 sin sesión. |
| Notificaciones push | Registro y baja del token del dispositivo (con un token de ejemplo: no se envían avisos). |
| Cerrar sesión | Responde 204 y el token de esa sesión deja de servir (401). |

## Cómo repetirlo

Los pasos están en el [README](../../README.md#postman-y-newman).
