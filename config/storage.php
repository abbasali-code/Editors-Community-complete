<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'driver' => Env::get('STORAGE_DRIVER', 'local_private'),
    'private_path' => Env::get('PRIVATE_STORAGE_PATH', dirname(__DIR__) . '/storage/private'),
    'public_assets_base_url' => rtrim((string) Env::get('PUBLIC_ASSETS_BASE_URL', ''), '/'),
    'max_upload_bytes' => max(1024, (int) Env::get('UPLOAD_MAX_BYTES', '10485760')),
];
