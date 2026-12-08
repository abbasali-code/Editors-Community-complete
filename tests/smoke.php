<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/autoload.php';

use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Controllers\AnalyticsController;
use App\Controllers\AuthController;
use App\Core\AuthGuard;
use App\Services\AnalyticsService;
use App\Services\ProfileService;
use App\Services\LeaderboardService;
use App\Services\AuthService;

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

$assert(class_exists(AuthService::class), 'AuthService must autoload.');
$assert(class_exists(AuthController::class), 'AuthController must autoload.');
$assert(class_exists(AuthGuard::class), 'AuthGuard must autoload.');
$assert(class_exists(AnalyticsService::class), 'AnalyticsService must autoload.');
$assert(class_exists(AnalyticsController::class), 'AnalyticsController must autoload.');
$assert(class_exists(ProfileService::class), 'ProfileService must autoload.');
$assert(class_exists(LeaderboardService::class), 'LeaderboardService must autoload.');

$router = new Router();
$router->get('/_smoke', static fn (Request $request): Response => Response::json([
    'data' => ['ok' => true],
]));

$response = $router->dispatch(new Request('GET', '/_smoke'));
$assert($response->statusCode() === 200, 'Router should return HTTP 200.');
$assert(str_contains($response->body(), '"ok":true'), 'JSON response should contain the expected data.');
$assert((new Request('GET', '/test'))->header('x-csrf-token') === null, 'Missing headers should return null.');

$apiRouter = new Router();
$registerApiRoutes = require dirname(__DIR__) . '/routes/api.php';
$registerApiRoutes($apiRouter);
$healthResponse = $apiRouter->dispatch(new Request('GET', '/api/v1/health'));
$assert($healthResponse->statusCode() === 200, 'Health endpoint should not require a database connection.');

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Smoke tests passed." . PHP_EOL);
