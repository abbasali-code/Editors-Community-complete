<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use PDO;

final class ChatService
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function conversationsFor(int $userId, int $limit = 30): array
    {
        $limit = max(1, min($limit, 50));
        $statement = $this->database->prepare(
            'SELECT c.id, c.order_id, c.project_id, c.updated_at,
                    (SELECT COUNT(*) FROM messages AS m
                     WHERE m.conversation_id = c.id AND m.deleted_at IS NULL) AS message_count,
                    (SELECT m.body FROM messages AS m
                     WHERE m.conversation_id = c.id AND m.deleted_at IS NULL
                     ORDER BY m.id DESC LIMIT 1) AS last_message
             FROM conversations AS c
             INNER JOIN conversation_participants AS cp
                ON cp.conversation_id = c.id AND cp.user_id = :user_id
             ORDER BY c.updated_at DESC, c.id DESC
             LIMIT :limit'
        );
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function messages(int $userId, int $conversationId, int $limit = 40, ?int $beforeId = null): array
    {
        $this->assertParticipant($userId, $conversationId);
        $limit = max(1, min($limit, 100));

        $sql = 'SELECT m.id, m.sender_id, u.display_name AS sender_name,
                       m.message_type, m.body, m.created_at, m.edited_at
                FROM messages AS m
                INNER JOIN users AS u ON u.id = m.sender_id
                WHERE m.conversation_id = :conversation_id
                  AND m.deleted_at IS NULL';

        if ($beforeId !== null && $beforeId > 0) {
            $sql .= ' AND m.id < :before_id';
        }

        $sql .= ' ORDER BY m.id DESC LIMIT :limit';
        $statement = $this->database->prepare($sql);
        $statement->bindValue(':conversation_id', $conversationId, PDO::PARAM_INT);
        if ($beforeId !== null && $beforeId > 0) {
            $statement->bindValue(':before_id', $beforeId, PDO::PARAM_INT);
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        $rows = $statement->fetchAll();

        return array_reverse($rows);
    }

    /**
     * @return array{id:int,conversation_id:int,sender_id:int,created_at:string}
     */
    public function sendText(int $userId, int $conversationId, string $body): array
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 4000) {
            throw new HttpException(422, 'validation_error', 'متن پیام باید بین ۱ تا ۴۰۰۰ نویسه باشد.', [
                'body' => 'invalid_length',
            ]);
        }

        try {
            $this->database->beginTransaction();

            $this->assertParticipant($userId, $conversationId, true);

            $insert = $this->database->prepare(
                'INSERT INTO messages (conversation_id, sender_id, message_type, body)
                 VALUES (:conversation_id, :sender_id, \'text\', :body)'
            );
            $insert->execute([
                'conversation_id' => $conversationId,
                'sender_id' => $userId,
                'body' => $body,
            ]);
            $messageId = (int) $this->database->lastInsertId();

            $this->database->prepare(
                'UPDATE conversations SET updated_at = UTC_TIMESTAMP() WHERE id = :id'
            )->execute(['id' => $conversationId]);

            $recipients = $this->database->prepare(
                'SELECT user_id FROM conversation_participants
                 WHERE conversation_id = :conversation_id AND user_id <> :sender_id'
            );
            $recipients->execute([
                'conversation_id' => $conversationId,
                'sender_id' => $userId,
            ]);

            $notify = $this->database->prepare(
                'INSERT INTO notifications (user_id, type, title, body, resource_type, resource_id)
                 VALUES (:user_id, \'new_message\', \'پیام جدید دریافت شد\',
                         \'در یکی از گفت‌وگوهای شما پیام جدیدی ثبت شده است.\',
                         \'conversation\', :resource_id)'
            );

            foreach ($recipients->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
                $notify->execute([
                    'user_id' => (int) $recipientId,
                    'resource_id' => $conversationId,
                ]);
            }

            $this->database->commit();

            return [
                'id' => $messageId,
                'conversation_id' => $conversationId,
                'sender_id' => $userId,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    public function markRead(int $userId, int $conversationId): void
    {
        $this->assertParticipant($userId, $conversationId);

        $statement = $this->database->prepare(
            'UPDATE conversation_participants
             SET last_read_at = UTC_TIMESTAMP()
             WHERE conversation_id = :conversation_id AND user_id = :user_id'
        );
        $statement->execute([
            'conversation_id' => $conversationId,
            'user_id' => $userId,
        ]);
    }

    private function assertParticipant(int $userId, int $conversationId, bool $forUpdate = false): void
    {
        $sql = 'SELECT user_id FROM conversation_participants
                WHERE conversation_id = :conversation_id AND user_id = :user_id';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $statement = $this->database->prepare($sql);
        $statement->execute([
            'conversation_id' => $conversationId,
            'user_id' => $userId,
        ]);

        if ($statement->fetchColumn() === false) {
            throw new HttpException(403, 'conversation_forbidden', 'شما عضو این گفت‌وگو نیستید.');
        }
    }
}
