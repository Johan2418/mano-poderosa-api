<?php

/*
 * Comprueba contra una API en marcha tres casos con peticiones simultáneas:
 *   1. Con stock 1, cinco clientes reservan a la vez: un 201, cuatro 409 y stock final 0.
 *   2. Un cliente envía cinco veces la misma reserva con la misma claveIdempotencia: un 201, cuatro
 *      200 con la misma reserva, y el stock se descuenta una sola vez.
 *   3. Con stock 10, cinco reservas y cinco salidas de stock (2 unidades cada una) a la vez: se
 *      aceptan exactamente 5, el stock final es 0 y cada cambio aceptado está en el historial.
 *
 * Uso (Git Bash):
 *   URL_BASE=http://localhost:10000 PRUEBA_ADMIN_CORREO=... PRUEBA_ADMIN_CLAVE=... \
 *     php scripts/prueba-concurrencia.php
 *
 * Con `php artisan serve` las peticiones no son paralelas: usar el contenedor, o iniciar varios
 * servidores sobre la misma base y separar sus direcciones con comas
 * (URL_BASE=http://localhost:8001,http://localhost:8002,...): cada uno es un proceso distinto.
 *
 * Crea dos productos y seis clientes de prueba (en el caso 1, uno por reserva: las de un mismo
 * cliente se atienden en orden y no competirían por el stock). Al terminar cancela las reservas y
 * desactiva los productos; las cuentas "prueba-…@example.com" quedan registradas, así que conviene
 * usar una base de pruebas. Cada ejecución hace 7 registros o inicios de sesión desde la misma IP.
 */

const SIMULTANEAS = 5;

/** Prepara una petición JSON; se ejecuta con enviar() o junto a otras con enviarJuntas(). */
function peticion(string $metodo, string $ruta, ?array $cuerpo = null, ?string $token = null, int $servidor = 0): CurlHandle
{
    $servidores = explode(',', getenv('URL_BASE'));
    $cabeceras = ['Accept: application/json', 'Content-Type: application/json'];
    if ($token !== null) {
        $cabeceras[] = "Authorization: Bearer {$token}";
    }
    $curl = curl_init(rtrim(trim($servidores[$servidor % count($servidores)]), '/').'/api/v1'.$ruta);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_HTTPHEADER => $cabeceras,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 90,
    ]);
    if ($cuerpo !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($cuerpo));
    }

    return $curl;
}

function salir(string $mensaje): never
{
    fwrite(STDERR, $mensaje.PHP_EOL);
    exit(1);
}

function enviar(int $esperado, string $metodo, string $ruta, ?array $cuerpo = null, ?string $token = null): array
{
    $curl = peticion($metodo, $ruta, $cuerpo, $token);
    $respuesta = curl_exec($curl);
    $estado = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($estado !== $esperado) {
        $codigo = json_decode((string) $respuesta, true)['error']['codigo'] ?? curl_error($curl);
        salir("{$metodo} {$ruta}: se esperaba {$esperado} y llegó {$estado} {$codigo}");
    }

    return json_decode((string) $respuesta, true) ?? [];
}

/** Lanza todas las peticiones a la vez y devuelve [estado, cuerpo] de cada una. */
function enviarJuntas(array $peticiones): array
{
    $grupo = curl_multi_init();
    // Sin multiplexar ni reutilizar: una conexión por petición.
    curl_multi_setopt($grupo, CURLMOPT_PIPELINING, CURLPIPE_NOTHING);
    foreach ($peticiones as $curl) {
        curl_multi_add_handle($grupo, $curl);
    }
    do {
        curl_multi_exec($grupo, $activas);
        if ($activas) {
            curl_multi_select($grupo, 1);
        }
    } while ($activas);

    return array_map(fn (CurlHandle $curl) => [
        curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        json_decode((string) curl_multi_getcontent($curl), true) ?? [],
    ], $peticiones);
}

foreach (['URL_BASE', 'PRUEBA_ADMIN_CORREO', 'PRUEBA_ADMIN_CLAVE'] as $variable) {
    if (! getenv($variable)) {
        salir("Falta la variable de entorno {$variable}.");
    }
}

function crearProducto(string $nombre, int $stock, string $admin): int
{
    return enviar(201, 'POST', '/productos', ['nombre' => $nombre, 'precio' => 1, 'stock' => $stock], $admin)['producto']['id'];
}

/** Registra un cliente de prueba y devuelve su token. */
function registrarCliente(string $marca, int $numero): string
{
    return enviar(201, 'POST', '/auth/registro', [
        'nombre' => "Prueba {$numero}",
        'correo' => "prueba-{$marca}-{$numero}@example.com",
        'clave' => bin2hex(random_bytes(12)),
        'telefono' => (string) random_int(10 ** 13, 10 ** 14 - 1),
    ])['token'];
}

/** Lee el stock final, cancela las reservas creadas y retira el producto del catálogo. */
function cerrar(int $producto, array $resultados, string $admin): int
{
    $stock = enviar(200, 'GET', "/productos/{$producto}", token: $admin)['producto']['stock'];
    foreach ($resultados as $i => [$estado, $cuerpo]) {
        echo '  Petición '.($i + 1).": {$estado} ".($cuerpo['error']['codigo'] ?? (isset($cuerpo['reserva']) ? "reserva {$cuerpo['reserva']['id']}" : 'salida de stock')).PHP_EOL;
        if ($estado === 201) {
            enviar(200, 'POST', "/reservas/{$cuerpo['reserva']['id']}/cancelar", token: $admin);
        }
    }
    enviar(200, 'DELETE', "/productos/{$producto}", token: $admin);
    echo "  Stock final: {$stock}".PHP_EOL;

    return $stock;
}

function informar(bool $correcto): bool
{
    echo '  '.($correcto ? 'CORRECTO' : 'FALLÓ').PHP_EOL;

    return $correcto;
}

$admin = enviar(200, 'POST', '/auth/login', [
    'correo' => getenv('PRUEBA_ADMIN_CORREO'),
    'clave' => getenv('PRUEBA_ADMIN_CLAVE'),
])['token'];
$marca = date('YmdHis').random_int(100, 999);

echo 'Caso 1: la última unidad, '.SIMULTANEAS.' clientes'.PHP_EOL;
$producto = crearProducto("Prueba de stock {$marca}", 1, $admin);
$clientes = [];
$peticiones = [];
for ($i = 0; $i < SIMULTANEAS; $i++) {
    $clientes[] = registrarCliente($marca, $i + 1);
    $peticiones[] = peticion('POST', '/reservas', ['items' => [['productoId' => $producto, 'cantidad' => 1]]], $clientes[$i], $i);
}
$resultados = enviarJuntas($peticiones);
$stock = cerrar($producto, $resultados, $admin);
$creadas = array_filter($resultados, fn (array $r) => $r[0] === 201);
$sinStock = array_filter($resultados, fn (array $r) => $r[0] === 409 && ($r[1]['error']['codigo'] ?? null) === 'STOCK_INSUFICIENTE');
$caso1 = informar(count($creadas) === 1 && count($sinStock) === SIMULTANEAS - 1 && $stock === 0);

echo 'Caso 2: la misma claveIdempotencia, '.SIMULTANEAS.' veces'.PHP_EOL;
$producto = crearProducto("Prueba de clave {$marca}", 10, $admin);
$cliente = registrarCliente($marca, SIMULTANEAS + 1);
$cuerpo = [
    'items' => [['productoId' => $producto, 'cantidad' => 1]],
    'claveIdempotencia' => vsprintf('%s%s-%s-4%.3s-a%.3s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)),
];
$peticiones = [];
for ($i = 0; $i < SIMULTANEAS; $i++) {
    $peticiones[] = peticion('POST', '/reservas', $cuerpo, $cliente, $i);
}
$resultados = enviarJuntas($peticiones);
$stock = cerrar($producto, $resultados, $admin);
$estados = array_count_values(array_column($resultados, 0));
$ids = array_unique(array_map(fn (array $r) => $r[1]['reserva']['id'] ?? null, $resultados));
$caso2 = informar(($estados[201] ?? 0) === 1 && ($estados[200] ?? 0) === SIMULTANEAS - 1 && count($ids) === 1 && $stock === 9);

echo 'Caso 3: '.SIMULTANEAS.' reservas y '.SIMULTANEAS.' salidas de stock a la vez'.PHP_EOL;
$producto = crearProducto("Prueba de salidas {$marca}", 10, $admin);
$peticiones = [];
for ($i = 0; $i < SIMULTANEAS; $i++) {
    // Intercaladas, y cada una a un servidor distinto.
    $peticiones[] = peticion('POST', '/reservas', ['items' => [['productoId' => $producto, 'cantidad' => 2]]], $clientes[$i], 2 * $i);
    $peticiones[] = peticion('POST', "/productos/{$producto}/salida", ['cantidad' => 2, 'nota' => 'Prueba de concurrencia'], $admin, 2 * $i + 1);
}
$resultados = enviarJuntas($peticiones);
$historial = enviar(200, 'GET', "/productos/{$producto}/movimientos-stock", token: $admin)['movimientos'];
$stock = cerrar($producto, $resultados, $admin);
$aceptadas = array_filter($resultados, fn (array $r) => in_array($r[0], [200, 201], true));
$rechazadas = array_filter($resultados, fn (array $r) => $r[0] === 409 && ($r[1]['error']['codigo'] ?? null) === 'STOCK_INSUFICIENTE');
$cambios = array_filter($historial, fn (array $m) => $m['motivo'] !== 'alta');
$caso3 = informar(
    count($aceptadas) === 5 && count($rechazadas) === 2 * SIMULTANEAS - 5 && $stock === 0
    && count($cambios) === 5 && array_sum(array_column($cambios, 'delta')) === -10
    && min(array_column($historial, 'stockResultante')) >= 0,
);

exit($caso1 && $caso2 && $caso3 ? 0 : 1);
