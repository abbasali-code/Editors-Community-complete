<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/autoload.php';

use App\Core\Request;
use App\Core\Response;
use App\Core\Router;

$failures = [];

$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$assert(PHP_VERSION_ID >= 80400, 'PHP 8.4 or newer is required.');
$assert(extension_loaded('pdo'), 'PDO extension is required.');
$assert(extension_loaded('pdo_mysql'), 'pdo_mysql extension is required.');
$assert(extension_loaded('mbstring'), 'mbstring extension is required.');
$assert(extension_loaded('fileinfo'), 'fileinfo extension is required.');

$router = new Router();
$router->get('/_smoke', static fn (Request $request): Response => Response::json([
    'data' => ['ok' => true],
]));

$response = $router->dispatch(new Request('GET', '/_smoke'));
$assert($response->statusCode() === 200, 'Router should return HTTP 200.');
$assert(str_contains($response->body(), '"ok":true'), 'JSON response should contain the expected data.');

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Smoke tests passed." . PHP_EOL);
