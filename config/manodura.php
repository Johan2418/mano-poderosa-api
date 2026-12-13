<?php

return [
    // Horas que tiene el cliente para retirar una reserva.
    'reserva_horas_vencimiento' => (int) env('RESERVA_HORAS_VENCIMIENTO', 24),

    // Límite de crédito (en dólares) para clientes sin límite propio.
    'limite_credito_defecto' => (float) env('LIMITE_CREDITO_DEFECTO', 50),

    // Cada cuántos minutos se revisan las reservas vencidas.
    'intervalo_vencimiento_minutos' => (int) env('INTERVALO_VENCIMIENTO_MINUTOS', 5),

    // Intentos de login/registro por IP cada 15 minutos.
    'limite_intentos_auth' => (int) env('LIMITE_INTENTOS_AUTH', 20),

    // Crea los clientes demo al sembrar.
    'sembrar_demo' => filter_var(env('SEMBRAR_DEMO', false), FILTER_VALIDATE_BOOLEAN),

    // Clave de las cuentas que crea DemoSeeder (mínimo 8 caracteres). Solo se usa al ejecutarlo.
    'demo_clave' => env('DEMO_CLAVE'),

    // Administrador inicial que crea el sembrado.
    'admin' => [
        'correo' => env('ADMIN_CORREO', 'admin@mitienda.com'),
        'clave' => env('ADMIN_CLAVE'),
        'nombre' => env('ADMIN_NOMBRE', 'Administrador'),
    ],

    // Token de acceso de Expo (opcional, para "Enhanced push security").
    'expo_access_token' => env('EXPO_ACCESS_TOKEN'),
];
