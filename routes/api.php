<?php

declare(strict_types=1);

use App\Controllers\AdminController;
use App\Controllers\AnalyticsController;
use App\Controllers\ChatController;
use App\Controllers\PaymentController;
use App\Controllers\LeaderboardController;
use App\Controllers\MediaController;
use App\Controllers\NotificationController;
use App\Controllers\ProjectController;
use App\Controllers\AuthController;
use App\Controllers\HealthController;
use App\Controllers\OfferController;
use App\Controllers\OrderController;
use App\Controllers\ProfessionController;
use App\Controllers\PortfolioController;
use App\Controllers\ProfileController;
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
    $orderController = static function () use ($databaseConnection): OrderController {
        return new OrderController($databaseConnection());
    };
    $offerController = static function () use ($databaseConnection): OfferController {
        return new OfferController($databaseConnection());
    };
    $chatController = static function () use ($databaseConnection): ChatController {
        return new ChatController($databaseConnection());
    };
    $projectController = static function () use ($databaseConnection): ProjectController {
        return new ProjectController($databaseConnection());
    };
    $paymentController = static function () use ($databaseConnection): PaymentController {
        return new PaymentController($databaseConnection());
    };
    $adminController = static function () use ($databaseConnection): AdminController {
        return new AdminController($databaseConnection());
    };
    $notificationController = static function () use ($databaseConnection): NotificationController {
        return new NotificationController($databaseConnection());
    };
    $mediaController = static function () use ($databaseConnection): MediaController {
        return new MediaController($databaseConnection());
    };
    $leaderboardController = static function () use ($databaseConnection): LeaderboardController {
        return new LeaderboardController($databaseConnection());
    };
    $profileController = static function () use ($databaseConnection): ProfileController {
        return new ProfileController($databaseConnection());
    };
    $portfolioController = static function () use ($databaseConnection): PortfolioController {
        return new PortfolioController($databaseConnection());
    };

    $authController = static function (): AuthController {
        $databaseConfig = require dirname(__DIR__) . '/config/database.php';

        return new AuthController(
            new AuthService(Database::connection($databaseConfig))
        );
    };

    $router->get('/api/v1/health', [$health, 'show']);
    $router->get('/api/v1/session', [$session, 'show']);
    $router->get('/api/v1/me/profile', static fn (Request $request): Response => $profileController()->show($request));
    $router->post('/api/v1/me/profile', static fn (Request $request): Response => $profileController()->update($request));
    $router->post('/api/v1/me/professions', static fn (Request $request): Response => $profileController()->updateProfessions($request));
    $router->get('/api/v1/professions', static fn (Request $request): Response => $professionController()->index());
    $router->get('/api/v1/leaderboards', static fn (Request $request): Response => $leaderboardController()->topEditors($request));
    $router->post('/api/v1/session/logout', [$session, 'destroy']);
    $router->post('/api/v1/auth/register', static fn (Request $request): Response => $authController()->register($request));
    $router->post('/api/v1/auth/login', static fn (Request $request): Response => $authController()->login($request));
    $router->get('/api/v1/admin/analytics/overview', static fn (Request $request): Response => $analyticsController()->overview($request));

    $router->post('/api/v1/orders', static fn (Request $request): Response => $orderController()->create($request));
    $router->get('/api/v1/orders/open', static fn (Request $request): Response => $orderController()->openForEditor($request));
    $router->get('/api/v1/orders/mine', static fn (Request $request): Response => $orderController()->mine($request));
    $router->post('/api/v1/orders/cancel', static fn (Request $request): Response => $orderController()->cancel($request));
    $router->post('/api/v1/offers', static fn (Request $request): Response => $offerController()->create($request));
    $router->get('/api/v1/offers/mine', static fn (Request $request): Response => $offerController()->mine($request));
    $router->get('/api/v1/offers', static fn (Request $request): Response => $offerController()->forOrder($request));
    $router->post('/api/v1/offers/accept', static fn (Request $request): Response => $offerController()->accept($request));
    $router->post('/api/v1/offers/reject', static fn (Request $request): Response => $offerController()->reject($request));

    $router->get('/api/v1/conversations', static fn (Request $request): Response => $chatController()->conversations($request));
    $router->get('/api/v1/messages', static fn (Request $request): Response => $chatController()->messages($request));
    $router->post('/api/v1/messages', static fn (Request $request): Response => $chatController()->send($request));
    $router->post('/api/v1/messages/read', static fn (Request $request): Response => $chatController()->markRead($request));

    $router->get('/api/v1/projects/mine', static fn (Request $request): Response => $projectController()->mine($request));
    $router->post('/api/v1/projects/start', static fn (Request $request): Response => $projectController()->start($request));
    $router->post('/api/v1/projects/deliver', static fn (Request $request): Response => $projectController()->deliver($request));
    $router->post('/api/v1/projects/complete', static fn (Request $request): Response => $projectController()->complete($request));
    $router->post('/api/v1/projects/dispute', static fn (Request $request): Response => $projectController()->dispute($request));

    $router->post('/api/v1/payments/receipt', static fn (Request $request): Response => $paymentController()->submitReceipt($request));
    $router->get('/api/v1/admin/payments/pending', static fn (Request $request): Response => $paymentController()->pending($request));
    $router->post('/api/v1/admin/payments/review', static fn (Request $request): Response => $paymentController()->review($request));
    $router->get('/api/v1/admin/employer-applications', static fn (Request $request): Response => $adminController()->employerApplications($request));
    $router->post('/api/v1/admin/employer-applications/review', static fn (Request $request): Response => $adminController()->reviewEmployerApplication($request));

    $router->get('/api/v1/notifications', static fn (Request $request): Response => $notificationController()->index($request));
    $router->post('/api/v1/notifications/read', static fn (Request $request): Response => $notificationController()->markRead($request));
    $router->post('/api/v1/notifications/read-all', static fn (Request $request): Response => $notificationController()->markAllRead($request));

    $router->get('/api/v1/media/public-image', static fn (Request $request): Response => $mediaController()->publicImage($request));
    $router->post('/api/v1/media/upload', static fn (Request $request): Response => $mediaController()->upload($request));
    $router->get('/api/v1/media/mine', static fn (Request $request): Response => $mediaController()->mine($request));

    $router->get('/api/v1/portfolio', static fn (Request $request): Response => $portfolioController()->publicForEditor($request));
    $router->get('/api/v1/portfolio/mine', static fn (Request $request): Response => $portfolioController()->mine($request));
    $router->post('/api/v1/portfolio', static fn (Request $request): Response => $portfolioController()->create($request));
    $router->post('/api/v1/portfolio/update', static fn (Request $request): Response => $portfolioController()->update($request));
    $router->post('/api/v1/portfolio/delete', static fn (Request $request): Response => $portfolioController()->delete($request));
    $router->get('/api/v1/admin/media/pending', static fn (Request $request): Response => $mediaController()->pending($request));
    $router->post('/api/v1/admin/media/review', static fn (Request $request): Response => $mediaController()->review($request));
    $router->get('/api/v1/media/download', static fn (Request $request): Response => $mediaController()->download($request));
};
