<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use PDO;

final class NotificationService
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @return array{items:list<array<string,mixed>>,unread_count:int}
     */
    public function listForUser(int $userId, int $limit = 40): array
    {
        $limit = max(1, min($limit, 100));
        $statement = $this->database->prepare(
            'SELECT id, type, title, body, resource_type, resource_id, read_at, created_at
             FROM notifications
             WHERE user_id = :user_id
             ORDER BY created_at DESC, id DESC
             LIMIT :limit'
        );
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        $count = $this->database->prepare(
            'SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND read_at IS NULL'
        );
        $count->execute(['user_id' => $userId]);

        return [
            'items' => $statement->fetchAll(),
            'unread_count' => (int) $count->fetchColumn(),
        ];
    }

    public function markRead(int $userId, int $notificationId): void
    {
        $statement = $this->database->prepare(
            'UPDATE notifications
             SET read_at = COALESCE(read_at, UTC_TIMESTAMP())
             WHERE id = :id AND user_id = :user_id'
        );
        $statement->execute([
            'id' => $notificationId,
            'user_id' => $userId,
        ]);

        if ($statement->rowCount() === 0) {
            $exists = $this->database->prepare(
                'SELECT id FROM notifications WHERE id = :id AND user_id = :user_id'
            );
            $exists->execute(['id' => $notificationId, 'user_id' => $userId]);
            if ($exists->fetchColumn() === false) {
                throw new HttpException(404, 'notification_not_found', 'اعلان پیدا نشد.');
            }
        }
    }

    public function markAllRead(int $userId): int
    {
        $statement = $this->database->prepare(
            'UPDATE notifications
             SET read_at = UTC_TIMESTAMP()
             WHERE user_id = :user_id AND read_at IS NULL'
        );
        $statement->execute(['user_id' => $userId]);

        return $statement->rowCount();
    }
}
