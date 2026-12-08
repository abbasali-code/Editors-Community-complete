<?php

declare(strict_types=1);

use App\Controllers\HealthController;
use App\Controllers\SessionController;
use App\Core\Router;

return static function (Router $router): void {
    $health = new HealthController();
    $session = new SessionController();

    $router->get('/api/v1/health', [$health, 'show']);
    $router->get('/api/v1/session', [$session, 'show']);
    $router->post('/api/v1/session/logout', [$session, 'destroy']);
};
