<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuthGuard;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\NotificationService;
use PDO;

final class NotificationController
{
    private NotificationService $notifications;

    public function __construct(private readonly PDO $database)
    {
        $this->notifications = new NotificationService($database);
    }

    public function index(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);

        return Response::json([
            'data' => $this->notifications->listForUser($user['id']),
        ]);
    }

    public function markRead(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);
        $notificationId = filter_var($request->json()['notification_id'] ?? null, FILTER_VALIDATE_INT);

        if ($notificationId === false || $notificationId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ اعلان معتبر نیست.');
        }

        $this->notifications->markRead($user['id'], $notificationId);

        return Response::json(['data' => ['read' => true]]);
    }

    public function markAllRead(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);

        return Response::json([
            'data' => ['updated' => $this->notifications->markAllRead($user['id'])],
        ]);
    }
}
