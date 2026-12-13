# Evidencia: recorrido de la API con Newman

| Dato | Resultado |
|---|---|
| Fecha | 13 de diciembre de 2026 |
| Colección | [`ManoDura.postman_collection.json`](../postman/ManoDura.postman_collection.json) |
| Servidor | Local (PHP 8.4), base PostgreSQL recién creada con `migrate --seed` y `DemoSeeder` |
| Peticiones | 51, que cubren los 38 endpoints |
| Comprobaciones | 91 correctas, 0 fallidas |
| Tiempo medio de respuesta | 1391 ms (servidor de desarrollo de PHP en Windows; no representa el rendimiento publicado) |

Salida completa: [`newman-salida.txt`](newman-salida.txt). Es la salida tal como la imprimió Newman (reporte `cli`). No contiene tokens ni claves.

## Qué se comprueba

| Carpeta | Comprobaciones principales |
|---|---|
| Salud | El servicio y la base responden. |
| Autenticación | Registro, inicio de sesión, rol de cada cuenta y 401 con clave incorrecta. |
| Productos | Alta con código de barras, 409 si el código se repite, 403 para un cliente, stock por reposición, salida (409 si no alcanza) y conteo con su historial, baja y reactivación. |
| Reservas | Repetir el envío con la misma `claveIdempotencia` devuelve 200, la misma reserva y un solo descuento de stock; 409 sin stock; avance por estados; el administrador no ve el código de retiro; 409 con código incorrecto; entrega con pago parcial; cancelación. |
| Cuenta y clientes | La deuda es la suma de los movimientos. |
| Pagos | Comprobante por aprobar, aprobado y rechazado con su motivo. |
| Archivos | Un archivo privado responde 404 sin sesión. |
| Notificaciones push | Registro y baja del token del dispositivo (con un token de ejemplo: no se envían avisos). |
| Cerrar sesión | Responde 204 y el token de esa sesión deja de servir (401). |

## Cómo repetirlo

Los pasos están en el [README](../../README.md#postman-y-newman).
