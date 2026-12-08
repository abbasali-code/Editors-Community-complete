<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\HealthController;
use App\Controllers\SessionController;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Services\AuthService;

return static function (Router $router): void {
    $health = new HealthController();
    $session = new SessionController();

    $authController = static function (): AuthController {
        $databaseConfig = require dirname(__DIR__) . '/config/database.php';

        return new AuthController(
            new AuthService(Database::connection($databaseConfig))
        );
    };

    $router->get('/api/v1/health', [$health, 'show']);
    $router->get('/api/v1/session', [$session, 'show']);
    $router->post('/api/v1/session/logout', [$session, 'destroy']);
    $router->post('/api/v1/auth/register', static fn (Request $request): Response => $authController()->register($request));
    $router->post('/api/v1/auth/login', static fn (Request $request): Response => $authController()->login($request));
};
