<?php

return [
    // Horas que tiene el cliente para retirar una reserva.
    'reserva_horas_vencimiento' => (int) env('RESERVA_HORAS_VENCIMIENTO', 24),

    // Zona horaria de la tienda: define qué es "hoy" para los vencimientos, el aviso diario y las estadísticas.
    // La aplicación sigue en UTC.
    'tienda_zona_horaria' => env('TIENDA_ZONA_HORARIA', 'America/Guayaquil'),

    // Días de anticipación con que se avisa al administrador de los productos por vencer.
    'dias_aviso_vencimiento' => max(0, (int) env('DIAS_AVISO_VENCIMIENTO', 7)),

    // Horas antes del vencimiento de una reserva en que se avisa al cliente (0 = no avisar).
    'aviso_reserva_horas_antes' => max(0, (int) env('AVISO_RESERVA_HORAS_ANTES', 3)),

    // Límite de crédito (en dólares) para clientes sin límite propio.
    'limite_credito_defecto' => (float) env('LIMITE_CREDITO_DEFECTO', 50),

    // Cada cuántos minutos se revisan las reservas vencidas.
    'intervalo_vencimiento_minutos' => (int) env('INTERVALO_VENCIMIENTO_MINUTOS', 5),

    // Login y registro, cada 15 minutos. Por correo e IP solo cuentan los rechazos (clave incorrecta
    // o datos ya registrados); por IP cuentan todos, porque una red compartida usa una sola IP.
    'limite_intentos_correo' => (int) env('LIMITE_INTENTOS_CORREO', 10),
    'limite_intentos_ip' => (int) env('LIMITE_INTENTOS_IP', 300),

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
