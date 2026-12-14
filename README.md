# Mano Poderosa — Backend Laravel (API v1)

API REST de la app móvil **Mano Poderosa**: tienda de barrio con reservas para retirar en el local y crédito "fiado". Reemplaza al backend Node con el mismo contrato HTTP. Los nombres técnicos (servicio, base de datos, repositorio) conservan `mano-dura`.

- **Stack:** PHP 8.4, Laravel 13, Sanctum (tokens opacos, no JWT), PostgreSQL. Los archivos se guardan en la base.
- **Endpoints:** 40, en [`docs/API.md`](docs/API.md), con las diferencias respecto del backend Node.
- **Postman:** [`docs/postman/ManoDura.postman_collection.json`](docs/postman/ManoDura.postman_collection.json), un recorrido completo con comprobaciones ([cómo ejecutarlo](#postman-y-newman)).
- **Evidencia:** [`docs/evidencias/`](docs/evidencias/newman-resumen.md).

> **Cuentas existentes:** este backend usa una base nueva. Los usuarios del backend Node **deben registrarse otra vez**, y las sesiones abiertas dejan de valer. Reservas, deudas y pagos anteriores no se trasladan.

## Instalación local

Requisitos: PHP 8.4 con `pdo_pgsql`, `mbstring`, `openssl`, `curl` y `fileinfo`; Composer 2; PostgreSQL 17 (u otra versión con soporte).

```bash
git clone <url-del-repositorio> mano-dura-backend
cd mano-dura-backend
composer install
createdb manodura             # base de desarrollo; el mismo nombre va en DB_DATABASE
cp .env.example .env          # completar DB_* (conexión), ADMIN_CLAVE y DEMO_CLAVE
php artisan key:generate
php artisan migrate --seed    # tablas, administrador y 5 productos iniciales
php artisan db:seed --class=DemoSeeder   # opcional: datos de demostración
php artisan serve             # http://localhost:8000
php artisan schedule:work     # opcional, en otra terminal: vence reservas y envía los avisos de vencimiento
```

Comprobar: `curl http://localhost:8000/salud` → `{"estado":"ok","baseDatos":"ok",…}`.

Para subir archivos de hasta 5 MB, el `php.ini` local necesita `upload_max_filesize = 6M` y `post_max_size = 8M`.

### Plan B en una PC (Windows)

Si el servicio publicado no responde el día de la presentación, la app puede usar este backend desde una PC de la misma red Wi-Fi, con el APK del perfil `demo` de la app (acepta `http://`). Así se probó la app en un emulador Android. Tres ajustes evitan los problemas que aparecieron:

1. **Avisos push: autoridades de certificación.** El PHP de Windows no trae una lista de autoridades y cada envío a Expo falla con `cURL error 60`: ningún aviso sale, aunque el pedido se guarda bien. En `php.ini` (`php --ini` muestra cuál se usa):

   ```ini
   curl.cainfo = "C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt"
   openssl.cafile = "C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt"
   ```

   La ruta es la de Git para Windows; sirve cualquier archivo de autoridades actualizado.
2. **Velocidad: opcache.** Sin opcache, `php artisan serve` tardaba unos 2,5 s por petición y un registro superó los 30 s de PHP (respuesta 500). Con opcache y las cachés de Laravel baja a unos 0,1 s:

   ```ini
   zend_extension = opcache
   opcache.enable = 1
   ```

   Las cachés se generan en el paso 3, después de sembrar. Después de cambiar `.env`, repetir `php artisan config:cache`.
3. **Sembrado: variables solo en la terminal.** El administrador y las cuentas demo toman sus claves de `ADMIN_CORREO`, `ADMIN_CLAVE` y `DEMO_CLAVE`; `DemoSeeder` falla si falta `DEMO_CLAVE`. Definirlas en la misma sesión, sin escribirlas en un archivo (Git Bash: `read -rs` no las muestra):

   ```bash
   read -r ADMIN_CORREO; read -rs ADMIN_CLAVE; read -rs DEMO_CLAVE
   export ADMIN_CORREO ADMIN_CLAVE DEMO_CLAVE
   php artisan config:clear        # con la configuración en caché, las variables se ignoran
   php artisan migrate --seed --force
   php artisan db:seed --class=DemoSeeder --force
   exit
   ```

   Después, en una terminal **nueva** (sin esas variables, para que la caché no guarde las claves en `bootstrap/cache/config.php`):

   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan serve --host 0.0.0.0 --port 8000
   ```

La app se compila con `EXPO_PUBLIC_API_URL=http://<IP-de-la-PC>:8000` (en un emulador Android, `http://10.0.2.2:8000` es la PC). El firewall de Windows debe permitir ese puerto en la red privada.

### Datos de demostración

`php artisan db:seed --class=DemoSeeder` deja la tienda lista para mostrarla. Requiere `DEMO_CLAVE` (mínimo 8 caracteres), que será la clave de las cuentas que crea.

| Cuenta | Qué muestra |
|---|---|
| Administrador | El que ya exista (`ADMIN_CORREO`). Si no hay ninguno, crea `admin.demo@example.com`. |
| `maria.demo@example.com` | Debe $36.70 de un límite de $40; un comprobante por aprobar y una solicitud Pendiente. |
| `jose.demo@example.com` | Compras pagadas en efectivo y por transferencia, un comprobante rechazado y otro aprobado; una solicitud En preparación y otra Pendiente. |
| `rosa.demo@example.com` | Una solicitud Lista para retirar, una Cancelada y una Vencida. |
| Don Luis | Cliente de mostrador, sin cuenta, con una compra fiada. |

Agrega 15 productos con imagen y código de barras (uno agotado). Uno ya venció, dos vencen dentro del plazo de aviso (mañana y en 3 días), el resto lejos o sin fecha, y la panela tiene un stock mínimo propio (8) que la muestra como stock bajo; las fechas se cuentan desde el día en que se siembra. Personas, teléfonos y comprobantes son ficticios, y los códigos son del rango interno `20`: no corresponden a productos reales.

- Todo se crea con los servicios de la aplicación, así que el stock y la deuda cuadran con sus movimientos. No envía avisos push.
- Repetirlo no duplica ni cambia nada. Para volver al punto de partida hay que usar una base nueva, o `php artisan migrate:fresh --seed`, que **borra todos los datos**.
- Las solicitudes activas vencen unos 8 días después de sembrar: conviene hacerlo pocos días antes de la presentación.
- En la base publicada los movimientos no se pueden borrar: es mejor usar una base solo para la demostración. Para sembrarla, ver [Datos de demostración en la base publicada](#datos-de-demostración-en-la-base-publicada).

### Pruebas

Las pruebas usan PostgreSQL real, en una base aparte que se vacía en cada ejecución. El resto de la conexión sale de `.env`.

```bash
createdb manodura_test
php artisan test
```

### Postman y Newman

La colección registra un cliente ficticio y recorre los 40 endpoints, incluidos varios errores esperados. Solo necesita las credenciales del administrador, que se leen de variables y no se guardan en el archivo. Crea datos: usar una base de desarrollo.

```bash
# Con el servidor en marcha y Node.js instalado
npx newman@6 run docs/postman/ManoDura.postman_collection.json --working-dir docs/postman \
  --env-var baseUrl=http://localhost:8000 \
  --env-var "adminCorreo=$ADMIN_CORREO" --env-var "adminClave=$ADMIN_CLAVE"
```

En Postman: importar la colección, crear un entorno con `baseUrl`, `adminCorreo` y `adminClave`, y ejecutar las carpetas en orden. Cada ejecución hace 4 registros o inicios de sesión y 2 cambios de clave, muy por debajo de los [límites de intentos](#límite-de-intentos).

No usar los reportes `json` o `html` de Newman como evidencia sin revisarlos: incluyen los tokens y las claves.

## Estructura

`routes/api.php` → controladores (`app/Http/Controllers/Api`) → servicios (`app/Services`: reglas y transacciones) → modelos (`app/Models`). Validaciones en `app/Http/Requests`, formato JSON en `app/Http/Resources`.

## Variables de entorno

| Variable | Obligatoria | Por defecto | Uso |
|---|---|---|---|
| `APP_KEY` | Sí | — | Clave de cifrado. Se genera con `php artisan key:generate --show`. |
| `DB_URL` | En el contenedor | — | Cadena de PostgreSQL. Reemplaza a las demás `DB_*`. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Si no hay `DB_URL` | ver `.env.example` | Conexión en desarrollo. |
| `DB_SSLMODE` | No | `prefer` | `verify-full` en producción: cifra y verifica el certificado. En desarrollo no hace falta TLS. |
| `DB_SSLROOTCERT` | No | — | `system` en producción: usa las autoridades del sistema. Requiere libpq 16 o posterior (la imagen trae la 17) y `verify-full`. |
| `ADMIN_CORREO`, `ADMIN_CLAVE` | En producción | — | Administrador inicial. En producción la clave exige 12 caracteres, con letras y números. |
| `ADMIN_NOMBRE` | No | `Administrador` | Nombre del administrador inicial. |
| `APP_ENV`, `APP_DEBUG` | En producción | `production`, `false` | Con `APP_DEBUG=true` se exponen detalles de errores. |
| `LOG_CHANNEL`, `LOG_LEVEL` | No | `stack`, `debug` | `stderr` en el contenedor. |
| `CACHE_STORE` | No | `database` | Límite de intentos y bloqueo del programador; usa tablas de las migraciones. |
| `SESSION_DRIVER`, `QUEUE_CONNECTION` | No | `array`, `sync` | La API no usa sesiones ni colas. |
| `PORT` | No | `10000` | Puerto de Apache en el contenedor. Render lo define. |
| `DEMO_CLAVE` | Para `DemoSeeder` | — | Clave de las cuentas de demostración, mínimo 8 caracteres. |
| `SEMBRAR_DEMO` | No | `false` | Crea dos clientes demo básicos con una clave conocida. En producción el arranque falla si está en `true`. |
| `RESERVA_HORAS_VENCIMIENTO` | No | `24` | Plazo para retirar. |
| `LIMITE_CREDITO_DEFECTO` | No | `50` | Límite para clientes sin límite propio. |
| `INTERVALO_VENCIMIENTO_MINUTOS` | No | `5` | Frecuencia del vencimiento periódico (1 a 59). |
| `LIMITE_INTENTOS_CORREO` | No | `10` | Rechazos de login, registro o cambio de clave por correo e IP cada 15 minutos. Ver [Límite de intentos](#límite-de-intentos). |
| `BCRYPT_ROUNDS` | No | `12` | Costo de las claves. Mínimo 10 (si es menor, se usa 10). En Render gratis conviene `10`: ver [Velocidad del login](#velocidad-del-login). Al cambiarlo, cada clave se rehace al iniciar sesión. |
| `LIMITE_INTENTOS_IP` | No | `300` | Intentos de login, registro y cambio de clave por IP cada 15 minutos, correctos o no. |
| `TIENDA_ZONA_HORARIA` | No | `America/Guayaquil` | Zona de la tienda: define "hoy" para `diasParaVencer`, el aviso diario y `/estadisticas`. El servidor sigue en UTC. |
| `DIAS_AVISO_VENCIMIENTO` | No | `7` | Días de anticipación del aviso de productos por vencer. |
| `AVISO_RESERVA_HORAS_ANTES` | No | `3` | Se avisa al cliente cuando a su reserva le faltan menos de estas horas para vencer. `0` lo desactiva. |
| `EXPO_ACCESS_TOKEN` | No | — | Solo si la cuenta de Expo exige token para enviar avisos. |

### Límite de intentos

Login, registro y cambio de clave (`POST /auth/clave`) tienen dos límites, que se cuentan cada 15 minutos. Al superarlos responden `429 DEMASIADOS_INTENTOS`.

| Límite | Clave | Qué cuenta | Por defecto |
|---|---|---|---|
| Estricto | correo (en minúsculas) + IP | Solo los rechazos: clave incorrecta (`401`), correo o teléfono ya registrados (`409`) o clave actual incorrecta al cambiarla (`400`). En el cambio de clave el correo es el del usuario autenticado y comparte el cupo con el login. | 10 |
| Amplio | IP | Todo: correctos, incorrectos e inválidos. | 300 |

- **Aula con una sola IP.** 40 personas que se registran, se equivocan una vez y entran hacen 120 intentos: lejos de 300. El de 300 llega a unos 7 intentos por persona.
- **Un acierto no gasta el cupo del correo**, y quien se equivoca con su cuenta no bloquea las de los demás.
- **Sin un correo de texto** (falta, es un número o un arreglo) la respuesta es `400` y solo cuenta el límite por IP.
- La caché guarda las claves con un hash: el correo y la IP no quedan en claro.

El administrador se crea **solo si su correo no existe**: cambiar `ADMIN_CLAVE` después no cambia la clave guardada. Si ese correo ya es de una cuenta de cliente, el sembrado (y el arranque del contenedor) falla: no la convierte en administrador.

## Docker

```bash
docker build -t mano-dura-laravel .
docker run --rm -p 10000:10000 --env-file .env.docker mano-dura-laravel
```

`.env.docker` (ya ignorado por Git) lleva al menos `APP_KEY`, `DB_CONNECTION=pgsql`, `DB_URL`, `ADMIN_CORREO`, `ADMIN_CLAVE`, `APP_ENV=production`, `APP_DEBUG=false` y `LOG_CHANNEL=stderr`. Los valores van sin comillas. Desde el contenedor, la base de la propia máquina es `host.docker.internal`, no `localhost`.

Al iniciar, el contenedor comprueba las variables, migra, siembra lo que falte y arranca Apache. Reiniciarlo no cambia claves, stock ni datos. Si falta una variable, termina e indica su nombre.

### Prueba de concurrencia

Con peticiones simultáneas, comprueba tres casos:

1. Cinco clientes reservan la última unidad: un `201`, cuatro `409` y stock final 0.
2. Un cliente envía cinco veces la misma reserva con la misma `claveIdempotencia`: un `201`, cuatro `200` con la misma reserva, y el stock se descuenta una sola vez.
3. Con stock 10, cinco reservas y cinco salidas de stock de 2 unidades llegan a la vez: se aceptan exactamente cinco, el stock final es 0 (nunca negativo) y el historial registra cada cambio aceptado.

Usar una base de pruebas: deja registradas seis cuentas `prueba-…@example.com`.

```bash
URL_BASE=http://localhost:10000 PRUEBA_ADMIN_CORREO=... PRUEBA_ADMIN_CLAVE=... \
  php scripts/prueba-concurrencia.php
```

`php artisan serve` atiende de a una petición. Sin Docker, iniciar diez servidores en otros puertos (`php artisan serve --port=8001`, `8002`…) y separarlos con comas: `URL_BASE=http://localhost:8001,http://localhost:8002,…`. El caso 3 envía diez peticiones a la vez, una a cada servidor.

## Publicación (Neon y Render)

Lo hace el equipo. El servicio Node sigue en marcha hasta que la app apunte al nuevo.

1. **Repositorio.** Subir este proyecto a GitHub o GitLab. Antes, `git ls-files | grep .env` solo debe mostrar `.env.example`.
2. **Neon.** Crear un proyecto nuevo, **en la misma región que Render** (ver [Velocidad del login](#velocidad-del-login)): `oregon` en `render.yaml` corresponde a AWS `us-west-2`. En **Connect**, **desactivar "Connection pooling"** y copiar la cadena **directa**: el host no lleva `-pooler`. Las migraciones necesitan la conexión directa. **Quitar todo desde el `?`** (`?sslmode=require…`): ese valor reemplaza a `DB_SSLMODE`, y con `DB_SSLROOTCERT=system` el arranque falla con `weak sslmode "require"`.
3. **Clave de la aplicación.** Ejecutar `php artisan key:generate --show` y guardar el resultado completo, con `base64:`. Debe ser distinta de la local.
4. **Render.** **New → Blueprint** y elegir el repositorio. Se crea un servicio **nuevo**, `mano-dura-api-laravel`; no reutilizar el del backend Node.
5. **Secretos.** Render pide los valores marcados `sync: false`:

   | Variable | Valor |
   |---|---|
   | `APP_KEY` | La del paso 3. |
   | `DB_URL` | La cadena directa del paso 2, sin `?sslmode=…`. |
   | `ADMIN_CORREO` | Correo del administrador. |
   | `ADMIN_CLAVE` | Mínimo 12 caracteres, con letras y números. |
   | `EXPO_ACCESS_TOKEN` | Vacío si no se usa. |

   Render solo los pide al crear el Blueprint; después se cambian en **Environment**.
6. **Comprobar.** `GET https://<servicio>/salud` → `200`. Luego iniciar sesión desde Postman con `baseUrl` = `https://<servicio>`.
7. **IP del cliente.** Hacer la comprobación de [IP del cliente detrás de Render](#ip-del-cliente-detrás-de-render).
8. **Demostración (opcional).** Ver [Datos de demostración en la base publicada](#datos-de-demostración-en-la-base-publicada).
9. **App móvil.** Cambiar la URL base (`EXPO_PUBLIC_API_URL`) a `https://<servicio>`, **sin** `/api/v1`: la app lo agrega sola. Avisar a los usuarios que deben registrarse de nuevo.

### Datos de demostración en la base publicada

El plan gratuito de Render no tiene consola: `DemoSeeder` se ejecuta **desde una PC** con este proyecto instalado (ver [Instalación local](#instalación-local)), conectada a la base de Neon. Hacerlo **pocos días antes de la presentación**: las solicitudes activas vencen unos 8 días después.

1. El servicio ya debe haber arrancado una vez: crea las tablas y el administrador. La demostración lo reutiliza.
2. En una terminal nueva, definir las variables **solo en esa sesión**. No escribirlas en `.env` ni en un archivo: las de la sesión reemplazan a las de `.env` y desaparecen al cerrarla.

   Git Bash (`read -rs` no muestra lo que se escribe ni lo guarda en el historial):

   ```bash
   read -rs DB_URL      # cadena directa de Neon, sin "?sslmode=…"
   read -rs DEMO_CLAVE  # clave de las cuentas demo, mínimo 8 caracteres
   export DB_URL DEMO_CLAVE APP_ENV=production DB_PORT=5432 DB_SSLMODE=verify-full
   export PGSSLROOTCERT="C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt"
   php artisan config:clear
   php artisan db:seed --class=DemoSeeder --force
   exit
   ```

   PowerShell:

   ```powershell
   $env:DB_URL = Read-Host "Cadena de Neon"
   $env:DEMO_CLAVE = Read-Host "Clave demo"
   $env:APP_ENV = "production"; $env:DB_PORT = "5432"; $env:DB_SSLMODE = "verify-full"
   $env:PGSSLROOTCERT = "C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt"
   php artisan config:clear
   php artisan db:seed --class=DemoSeeder --force
   exit
   ```

3. Debe terminar con `Demostración creada` y la lista de cuentas. Repetirlo no cambia nada.

Notas:

- `DB_PORT=5432` hace falta porque la cadena de Neon no trae puerto y se usaría el de `.env`.
- `PGSSLROOTCERT` indica las autoridades con las que se verifica el certificado de Neon. En Windows `DB_SSLROOTCERT=system` no las encuentra. La ruta es la de Git para Windows; en Linux o macOS no hace falta (`DB_SSLROOTCERT=system`).
- Con `APP_ENV=production` no se crea un administrador de demostración: se usa el que creó el servicio.
- Al terminar, cerrar la terminal y compartir `DEMO_CLAVE` solo con quien presenta.

### IP del cliente detrás de Render

`bootstrap/app.php` confía solo en el par directo (`trustProxies(at: ['REMOTE_ADDR'])`): la IP es la **última** entrada de `X-Forwarded-For`.

Comprobado en las pruebas (`AuthTest`) y en la documentación pública:

- **No se puede falsear.** Cloudflare y Render agregan entradas a la derecha y conservan las que manda el cliente ([Cloudflare](https://developers.cloudflare.com/fundamentals/reference/http-headers/), [Render](https://feedback.render.com/features/p/send-the-correct-xforwardedfor)). Lo que invente el cliente queda a la izquierda y nunca se lee, con uno o con varios proxies.
- **Con más de un proxy, la IP sería la del proxy anterior.** Render [recomienda confiar en un proxy](https://render.com/articles/how-render-handles-ddos-attacks), pero el tráfico pasa por Cloudflare y por su balanceador, y no documenta cuántas entradas agrega cada uno. Si el balanceador agregara la IP de Cloudflare, varios usuarios compartirían la misma IP.
- **No se cambió la configuración** porque no hay evidencia de cuál es el caso. Confiar además en los rangos de Cloudflare arreglaría el segundo caso, pero reabriría el primero: una petición enviada desde Cloudflare Workers sale con una IP de esos rangos y podría elegir la entrada anterior.
- **Impacto acotado.** Si la IP resultara compartida, el límite por correo sigue protegiendo cada cuenta, y el de 300 por IP solo se alcanza con un abuso masivo.

Se comprueba al publicar con la cabecera `X-RateLimit-Remaining` del límite por IP (un cuerpo vacío no cuenta para el límite por correo):

```bash
curl -s -o /dev/null -D - -X POST https://<servicio>/api/v1/auth/login \
  -H 'Content-Type: application/json' -d '{}'
```

1. Ejecutarlo dos veces desde una red: el valor baja de uno en uno.
2. Ejecutarlo desde **otra red** (datos móviles): debe empezar de nuevo en 299. Si continúa la cuenta anterior, se está usando la IP de un proxy.
3. Repetirlo en la primera red con `-H 'X-Forwarded-For: 1.2.3.4'`: la cuenta debe continuar. Si vuelve a 299, la IP se puede falsear.

Si falla el paso 2, la alternativa es leer `CF-Connecting-IP`: Render indica en su [guía de PocketBase](https://render.com/articles/host-pocketbase-on-render) que Cloudflare la envía y rechaza las peticiones que ya la traen. Si falla el paso 3, hay que corregir `trustProxies` antes de abrir el servicio.

### Velocidad del login

Medido el 13 de diciembre de 2026 con la imagen de este repositorio limitada a 0,1 CPU (`docker run --cpus=0.1`, como Render gratis) y 50 ms de latencia agregada entre la API y PostgreSQL (`tc netem`). Mediana de 5 peticiones, dos rondas:

| | Antes | Ahora |
|---|---|---|
| `POST /auth/login` con clave incorrecta | 5,1 s | 1,7 s |
| `POST /auth/login` correcto | 4,4 s | 1,4–1,7 s |
| `GET /salud` | 0,72 s | 0,40 s |

En Render, con la API en Oregón y Neon en `us-east-2`, el login inválido tardaba 4,9 s: coincide con la medición. El tiempo se iba en dos cosas:

1. **bcrypt con poca CPU.** Comprobar una clave con 12 rondas tarda 2,0 s con 0,1 CPU (0,18 s sin límite); con 10 rondas, 0,5 s. Por eso `render.yaml` usa `BCRYPT_ROUNDS=10`, el mínimo que se acepta (OWASP recomienda no bajar de 10). Las claves existentes se rehacen con el costo nuevo la próxima vez que su dueño inicia sesión.
2. **Idas y vueltas a la base.** Un login hace 1 o 2 consultas propias y unas 13 más del límite de intentos (en la tabla `cache`, con 2 transacciones). Cada consulta preparada costaba 3 idas y vueltas (PREPARE, EXECUTE y DEALLOCATE); ahora va en una sola, con los valores todavía separados del SQL. Con 50 ms por ida y vuelta, eso eran unos 2,6 s y ahora cerca de 1,1 s.

**Misma región para Render y Neon.** Lo que queda (conexión, límite de intentos y consultas) se multiplica por la latencia entre las dos regiones. Los 50 ms de la medición son una suposición para Oregón ↔ Ohio, no una medida tomada en Render. Con la API y la base en la misma región, la latencia es de pocos milisegundos y el login quedaría cerca de 0,6 s (lo que tarda bcrypt). Hay dos formas:

- crear el servicio de Render en **Ohio** (`region: ohio`), que es la región de Neon `us-east-2`; o
- crear la base de Neon en **AWS `us-west-2` (Oregón)** y mover los datos.

Render no cambia la región de un servicio que ya existe: hay que crear uno nuevo y volver a cargar sus variables.

El límite de intentos sigue en la base a propósito. En archivos no haría consultas, pero la caché en archivos no suma de forma atómica (con intentos en paralelo se perderían) y se vacía con cada reinicio: debilitaría la protección contra quien prueba claves.

Un login correcto bloquea un instante la fila del usuario antes de emitir el token: si la clave cambió mientras se comprobaba, no hay sesión (`401`), y el rehash no pisa una clave nueva. Son tres idas y vueltas más que antes (unos 150 ms con 50 ms de latencia).

**El tiempo no revela si una cuenta existe.** Con un correo inexistente se comprueba la clave contra un hash ficticio del mismo costo que `BCRYPT_ROUNDS`: la misma operación que con una cuenta real. **Límite que queda:** una cuenta cuyo hash tiene otro costo (creada antes de cambiar `BCRYPT_ROUNDS` y sin iniciar sesión desde entonces) tarda distinto: con 12 rondas guardadas y 10 configuradas, unos 2 s contra 0,5 s con 0,1 CPU. Se corrige sola cuando esa persona inicia sesión. Mientras tanto, el límite de intentos (10 rechazos por correo e IP y 300 por IP cada 15 minutos) frena la prueba de muchos correos. Igualar al costo más alto en uso no sirve: delataría a todas las cuentas ya actualizadas, que son la mayoría.

### Límites del plan gratuito

Consultados en diciembre de 2026; revisarlos antes de publicar ([Render](https://render.com/docs/free), [Neon](https://neon.com/docs/introduction/plans)).

- **Render:** el servicio se duerme tras 15 minutos sin tráfico y tarda cerca de un minuto en volver; 750 horas al mes por espacio de trabajo; sin disco persistente ni Shell.
- **Neon:** 1 GB por proyecto (incluye fotos y comprobantes), 100 horas de cómputo (CU-hora) y 5 GB de salida al mes. La base se suspende tras 5 minutos sin uso, pero **mientras el servicio esté despierto normalmente no se suspende**: la comprobación de salud y el vencimiento periódico la consultan. Mantener el servicio despierto todo el mes puede agotar las horas de cómputo.
- **Cada publicación corta las peticiones en curso:** al detener el contenedor anterior, Apache no espera a que terminen. Conviene publicar con poco tráfico.
- Mientras el servicio duerme no corre el vencimiento periódico. No afecta los datos: las reservas vencidas también se procesan al consultarlas.
