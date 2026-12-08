<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'name' => 'Editors Community',
    'environment' => Env::get('APP_ENV', 'production'),
    'debug' => Env::bool('APP_DEBUG', false),
    'url' => rtrim((string) Env::get('APP_URL', ''), '/'),
    'timezone' => Env::get('APP_TIMEZONE', 'Asia/Tehran'),
    'session' => [
        'name' => Env::get('SESSION_NAME', 'ECSESSION'),
        'secure' => Env::bool('SESSION_SECURE', true),
    ],
];
