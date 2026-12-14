<?php

// Solo lo que cambia respecto de la configuración de Laravel; el resto (driver, argon) queda igual.
return [
    'bcrypt' => [
        // Cada ronda duplica el costo. Con la CPU de Render gratis (0,1), 12 rondas tardan unos 2 s por
        // comprobación y 10 rondas, 0,5 s. Nunca menos de 10 (mínimo de OWASP), salvo en las pruebas.
        'rounds' => max(env('APP_ENV') === 'testing' ? 4 : 10, (int) env('BCRYPT_ROUNDS', 12)),
        'verify' => env('HASH_VERIFY', true),
        'limit' => env('BCRYPT_LIMIT', null),
    ],
];
