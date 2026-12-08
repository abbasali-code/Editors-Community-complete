<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use App\Storage\LocalPrivateStorage;
use PDO;
use RuntimeException;

final class MediaService
{
    private LocalPrivateStorage $storage;

    /**
     * @param array{private_path:string,max_upload_bytes:int} $config
     */
    public function __construct(
        private readonly PDO $database,
        array $config
    ) {
        $this->storage = new LocalPrivateStorage($config['private_path']);
        $this->maxUploadBytes = max(1024, (int) $config['max_upload_bytes']);
    }

    private readonly int $maxUploadBytes;

    /**
     * @param array<string, mixed> $upload
     * @return array{id:int,original_name:string,mime_type:string,extension:string,size_bytes:int,visibility:string}
     */
    public function uploadPrivate(int $ownerId, array $upload): array
    {
        $stored = $this->storage->store($upload, $this->maxUploadBytes);

        try {
            $statement = $this->database->prepare(
                'INSERT INTO media_files
                 (owner_id, storage_disk, object_key, original_name, mime_type, extension,
                  size_bytes, sha256, visibility, scan_status)
                 VALUES (:owner_id, \'local_private\', :object_key, :original_name, :mime_type,
                         :extension, :size_bytes, :sha256, \'private\', \'not_required\')'
            );
            $statement->execute([
                'owner_id' => $ownerId,
                'object_key' => $stored['object_key'],
                'original_name' => $stored['original_name'],
                'mime_type' => $stored['mime_type'],
                'extension' => $stored['extension'],
                'size_bytes' => $stored['size_bytes'],
                'sha256' => $stored['sha256'],
            ]);

            return [
                'id' => (int) $this->database->lastInsertId(),
                'original_name' => $stored['original_name'],
                'mime_type' => $stored['mime_type'],
                'extension' => $stored['extension'],
                'size_bytes' => $stored['size_bytes'],
                'visibility' => 'private',
            ];
        } catch (\Throwable $exception) {
            $this->storage->delete($stored['object_key']);
            throw $exception;
        }
    }

    /**
     * @return array{path:string,original_name:string,mime_type:string,size_bytes:int}
     */
    public function getDownload(int $userId, int $mediaId): array
    {
        $statement = $this->database->prepare(
            'SELECT m.id, m.owner_id, m.storage_disk, m.object_key, m.original_name,
                    m.mime_type, m.size_bytes, m.visibility, m.scan_status, m.deleted_at,
                    u.role AS requester_role
             FROM media_files AS m
             INNER JOIN users AS u ON u.id = :requester_id
             WHERE m.id = :media_id
             LIMIT 1'
        );
        $statement->execute([
            'requester_id' => $userId,
            'media_id' => $mediaId,
        ]);
        $media = $statement->fetch();

        if (!is_array($media) || $media['deleted_at'] !== null) {
            throw new HttpException(404, 'media_not_found', 'فایل پیدا نشد.');
        }

        if (!in_array($media['scan_status'], ['clean', 'not_required'], true)) {
            throw new HttpException(423, 'media_not_ready', 'این فایل تا پایان بررسی در دسترس نیست.');
        }

        $allowed = $media['visibility'] === 'public'
            || (int) $media['owner_id'] === $userId
            || $media['requester_role'] === 'admin';

        if (!$allowed) {
            $allowed = $this->hasLinkedAccess($userId, $mediaId);
        }

        if (!$allowed) {
            throw new HttpException(403, 'media_forbidden', 'شما اجازهٔ دریافت این فایل را ندارید.');
        }

        if ($media['storage_disk'] !== 'local_private') {
            throw new HttpException(501, 'storage_driver_unavailable', 'روش ذخیره‌سازی این فایل در حال حاضر در دسترس نیست.');
        }

        try {
            $path = $this->storage->pathForKey((string) $media['object_key']);
        } catch (RuntimeException) {
            throw new HttpException(404, 'media_not_found', 'فایل پیدا نشد.');
        }

        if (!is_file($path)) {
            throw new HttpException(404, 'media_not_found', 'فایل پیدا نشد.');
        }

        return [
            'path' => $path,
            'original_name' => (string) $media['original_name'],
            'mime_type' => (string) $media['mime_type'],
            'size_bytes' => (int) $media['size_bytes'],
        ];
    }

    private function hasLinkedAccess(int $userId, int $mediaId): bool
    {
        $statement = $this->database->prepare(
            'SELECT
                EXISTS(
                    SELECT 1
                    FROM message_attachments AS ma
                    INNER JOIN messages AS msg ON msg.id = ma.message_id
                    INNER JOIN conversation_participants AS cp
                        ON cp.conversation_id = msg.conversation_id
                    WHERE ma.media_file_id = :media_id_chat AND cp.user_id = :user_id_chat
                      AND msg.deleted_at IS NULL
                ) AS chat_access,
                EXISTS(
                    SELECT 1
                    FROM project_deliveries AS pd
                    INNER JOIN projects AS p ON p.id = pd.project_id
                    WHERE pd.media_file_id = :media_id_delivery
                      AND (
                        p.editor_id = :user_id_editor
                        OR (p.employer_id = :user_id_employer AND pd.access_status = \'released\')
                      )
                ) AS delivery_access'
        );
        $statement->execute([
            'media_id_chat' => $mediaId,
            'user_id_chat' => $userId,
            'media_id_delivery' => $mediaId,
            'user_id_editor' => $userId,
            'user_id_employer' => $userId,
        ]);
        $result = $statement->fetch();

        return is_array($result)
            && ((int) $result['chat_access'] === 1 || (int) $result['delivery_access'] === 1);
    }
}
