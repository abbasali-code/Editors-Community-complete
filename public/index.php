<?php

declare(strict_types=1);

use App\Core\Csrf;
use App\Core\Env;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\SessionManager;

require dirname(__DIR__) . '/app/autoload.php';

Env::load(dirname(__DIR__) . '/.env');

$appConfig = require dirname(__DIR__) . '/config/app.php';
date_default_timezone_set($appConfig['timezone']);

SessionManager::start($appConfig['session']);

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; script-src 'self'; style-src 'self'; img-src 'self' data: https:; connect-src 'self'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

$request = Request::fromGlobals();

try {
    if ($request->path() === '/' && $request->method() === 'GET') {
        $html = file_get_contents(__DIR__ . '/views/home.html');
        Response::html($html === false ? 'Application view is unavailable.' : $html)->send();
    }

    $router = new Router();
    $registerRoutes = require dirname(__DIR__) . '/routes/api.php';
    $registerRoutes($router);

    if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        Csrf::verify($request);
    }

    $router->dispatch($request)->send();
} catch (HttpException $exception) {
    Response::json([
        'error' => [
            'code' => $exception->errorCode,
            'message' => $exception->getMessage(),
            'fields' => (object) $exception->fields,
        ],
    ], $exception->status)->send();
} catch (Throwable $exception) {
    error_log(sprintf(
        '[EditorsCommunity] %s in %s:%d',
        $exception->getMessage(),
        $exception->getFile(),
        $exception->getLine()
    ));

    Response::json([
        'error' => [
            'code' => 'internal_error',
            'message' => 'خطای داخلی سرور رخ داد.',
            'fields' => (object) [],
        ],
    ], 500)->send();
}
