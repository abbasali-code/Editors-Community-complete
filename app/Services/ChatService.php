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
                    (SELECT u2.display_name
                     FROM conversation_participants AS cp2
                     INNER JOIN users AS u2 ON u2.id = cp2.user_id
                     WHERE cp2.conversation_id = c.id AND cp2.user_id <> :other_user_id
                     LIMIT 1) AS other_party_name,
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
        $statement->bindValue(':other_user_id', $userId, PDO::PARAM_INT);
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

        $rows = array_reverse($statement->fetchAll());
        if ($rows === []) {
            return [];
        }

        $messageIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
        $attachmentsQuery = $this->database->prepare(
            "SELECT ma.message_id, mf.id, mf.original_name, mf.mime_type,
                    mf.extension, mf.size_bytes
             FROM message_attachments AS ma
             INNER JOIN media_files AS mf ON mf.id = ma.media_file_id
             WHERE ma.message_id IN ($placeholders) AND mf.deleted_at IS NULL
             ORDER BY ma.message_id ASC, ma.media_file_id ASC"
        );
        $attachmentsQuery->execute($messageIds);

        $attachmentsByMessage = [];
        foreach ($attachmentsQuery->fetchAll() as $attachment) {
            $messageId = (int) $attachment['message_id'];
            $attachmentsByMessage[$messageId] ??= [];
            $attachmentsByMessage[$messageId][] = [
                'id' => (int) $attachment['id'],
                'original_name' => (string) $attachment['original_name'],
                'mime_type' => (string) $attachment['mime_type'],
                'extension' => (string) $attachment['extension'],
                'size_bytes' => (int) $attachment['size_bytes'],
            ];
        }

        foreach ($rows as &$row) {
            $row['attachments'] = $attachmentsByMessage[(int) $row['id']] ?? [];
        }
        unset($row);

        return $rows;
    }

    /**
     * @return array{id:int,conversation_id:int,sender_id:int,created_at:string}
     */
    /**
     * @param list<int> $mediaIds
     * @return array{id:int,conversation_id:int,sender_id:int,created_at:string}
     */
    public function sendText(int $userId, int $conversationId, string $body, array $mediaIds = []): array
    {
        $body = trim($body);
        $mediaIds = array_values(array_unique($mediaIds));

        if (($body === '' && $mediaIds === []) || mb_strlen($body) > 4000) {
            throw new HttpException(422, 'validation_error', 'پیام باید متن یا دست‌کم یک فایل پیوست داشته باشد.', [
                'body' => 'empty_message',
            ]);
        }
        if (count($mediaIds) > 5 || count($mediaIds) !== count(array_unique($mediaIds))) {
            throw new HttpException(422, 'validation_error', 'حداکثر پنج فایل متفاوت را می‌توانید به پیام پیوست کنید.', [
                'media_file_ids' => 'invalid_count',
            ]);
        }

        try {
            $this->database->beginTransaction();

            $this->assertParticipant($userId, $conversationId, true);

            if ($mediaIds !== []) {
                $placeholders = implode(',', array_fill(0, count($mediaIds), '?'));
                $mediaQuery = $this->database->prepare(
                    "SELECT id FROM media_files
                     WHERE owner_id = ? AND purpose = 'chat' AND visibility = 'private'
                       AND scan_status = 'clean'
                       AND deleted_at IS NULL AND id IN ($placeholders)"
                );
                $mediaQuery->execute(array_merge([$userId], $mediaIds));
                $availableMediaIds = array_map('intval', $mediaQuery->fetchAll(PDO::FETCH_COLUMN));

                if (count($availableMediaIds) !== count($mediaIds)) {
                    throw new HttpException(422, 'invalid_message_attachment', 'یکی از فایل‌های پیوست متعلق به شما نیست یا در دسترس نیست.');
                }
            }

            $messageType = $body === '' ? 'file' : 'text';
            $insert = $this->database->prepare(
                'INSERT INTO messages (conversation_id, sender_id, message_type, body)
                 VALUES (:conversation_id, :sender_id, :message_type, :body)'
            );
            $insert->execute([
                'conversation_id' => $conversationId,
                'sender_id' => $userId,
                'message_type' => $messageType,
                'body' => $body === '' ? null : $body,
            ]);
            $messageId = (int) $this->database->lastInsertId();

            if ($mediaIds !== []) {
                $attachmentInsert = $this->database->prepare(
                    'INSERT INTO message_attachments (message_id, media_file_id)
                     VALUES (:message_id, :media_file_id)'
                );
                foreach ($mediaIds as $mediaId) {
                    $attachmentInsert->execute([
                        'message_id' => $messageId,
                        'media_file_id' => $mediaId,
                    ]);
                }
            }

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
