<?php

declare(strict_types=1);

use App\Controllers\AnalyticsController;
use App\Controllers\AuthController;
use App\Controllers\HealthController;
use App\Controllers\ProfessionController;
use App\Controllers\SessionController;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Services\AuthService;

return static function (Router $router): void {
    $health = new HealthController();
    $session = new SessionController();
    $professionController = static function (): ProfessionController {
        $databaseConfig = require dirname(__DIR__) . '/config/database.php';
        return new ProfessionController(Database::connection($databaseConfig));
    };

    $databaseConnection = static function () {
        $databaseConfig = require dirname(__DIR__) . '/config/database.php';
        return Database::connection($databaseConfig);
    };

    $analyticsController = static function () use ($databaseConnection): AnalyticsController {
        return new AnalyticsController($databaseConnection());
    };

    $authController = static function (): AuthController {
        $databaseConfig = require dirname(__DIR__) . '/config/database.php';

        return new AuthController(
            new AuthService(Database::connection($databaseConfig))
        );
    };

    $router->get('/api/v1/health', [$health, 'show']);
    $router->get('/api/v1/session', [$session, 'show']);
    $router->get('/api/v1/professions', static fn (Request $request): Response => $professionController()->index());
    $router->post('/api/v1/session/logout', [$session, 'destroy']);
    $router->post('/api/v1/auth/register', static fn (Request $request): Response => $authController()->register($request));
    $router->post('/api/v1/auth/login', static fn (Request $request): Response => $authController()->login($request));
    $router->get('/api/v1/admin/analytics/overview', static fn (Request $request): Response => $analyticsController()->overview($request));
};
