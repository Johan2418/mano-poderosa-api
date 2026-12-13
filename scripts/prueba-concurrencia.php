<?php

/*
 * Comprueba contra una API en marcha que varias reservas simultáneas no venden de más:
 * con stock 1, cinco POST /reservas a la vez deben dar un 201, cuatro 409 y stock final 0.
 *
 * Uso (Git Bash):
 *   URL_BASE=http://localhost:10000 PRUEBA_ADMIN_CORREO=... PRUEBA_ADMIN_CLAVE=... \
 *     php scripts/prueba-concurrencia.php
 *
 * Crea un producto y cinco clientes de prueba (uno por reserva: las de un mismo cliente se
 * atienden en orden y no competirían por el stock). Al terminar cancela la reserva y desactiva
 * el producto; las cuentas "prueba-…@example.com" quedan registradas, así que conviene usar una
 * base de pruebas. Cada ejecución consume 6 de los 20 intentos de registro y login por IP cada
 * 15 minutos. Con `php artisan serve` las peticiones no son paralelas: usar el contenedor.
 */

const SIMULTANEAS = 5;

/** Prepara una petición JSON; se ejecuta con enviar() o junto a otras con enviarJuntas(). */
function peticion(string $metodo, string $ruta, ?array $cuerpo = null, ?string $token = null): CurlHandle
{
    $cabeceras = ['Accept: application/json', 'Content-Type: application/json'];
    if ($token !== null) {
        $cabeceras[] = "Authorization: Bearer {$token}";
    }
    $curl = curl_init(rtrim(getenv('URL_BASE'), '/').'/api/v1'.$ruta);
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

$admin = enviar(200, 'POST', '/auth/login', [
    'correo' => getenv('PRUEBA_ADMIN_CORREO'),
    'clave' => getenv('PRUEBA_ADMIN_CLAVE'),
])['token'];

$marca = date('YmdHis').random_int(100, 999);
$producto = enviar(201, 'POST', '/productos', [
    'nombre' => "Prueba de concurrencia {$marca}", 'precio' => 1, 'stock' => 1,
], $admin)['producto']['id'];

$reservas = [];
for ($i = 1; $i <= SIMULTANEAS; $i++) {
    $cliente = enviar(201, 'POST', '/auth/registro', [
        'nombre' => "Prueba {$i}",
        'correo' => "prueba-{$marca}-{$i}@example.com",
        'clave' => bin2hex(random_bytes(12)),
        'telefono' => (string) random_int(10 ** 13, 10 ** 14 - 1),
    ])['token'];
    $reservas[] = peticion('POST', '/reservas', ['items' => [['productoId' => $producto, 'cantidad' => 1]]], $cliente);
}

$resultados = enviarJuntas($reservas);
$stock = enviar(200, 'GET', "/productos/{$producto}", token: $admin)['producto']['stock'];

$creadas = array_filter($resultados, fn (array $r) => $r[0] === 201);
$sinStock = array_filter($resultados, fn (array $r) => $r[0] === 409 && ($r[1]['error']['codigo'] ?? null) === 'STOCK_INSUFICIENTE');

foreach ($resultados as $i => [$estado, $cuerpo]) {
    echo 'Reserva '.($i + 1).": {$estado} ".($cuerpo['error']['codigo'] ?? 'creada').PHP_EOL;
}
echo "Stock final: {$stock}".PHP_EOL;

// Limpieza: deja de apartar el producto y lo retira del catálogo.
foreach ($creadas as [, $cuerpo]) {
    enviar(200, 'POST', "/reservas/{$cuerpo['reserva']['id']}/cancelar", token: $admin);
}
enviar(200, 'DELETE', "/productos/{$producto}", token: $admin);

$correcto = count($creadas) === 1 && count($sinStock) === SIMULTANEAS - 1 && $stock === 0;
echo ($correcto ? 'CORRECTO' : 'FALLÓ').': '.count($creadas).' creada(s), '.count($sinStock).' sin stock.'.PHP_EOL;
exit($correcto ? 0 : 1);
