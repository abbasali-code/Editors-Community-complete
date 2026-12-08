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
    public function uploadPrivate(int $ownerId, array $upload, string $purpose = 'general'): array
    {
        $allowedPurposes = ['general', 'portfolio', 'chat', 'order_reference', 'payment_receipt', 'delivery'];
        if (!in_array($purpose, $allowedPurposes, true)) {
            throw new HttpException(422, 'invalid_media_purpose', 'نوع کاربرد فایل معتبر نیست.');
        }

        $stored = $this->storage->store($upload, $this->maxUploadBytes);

        try {
            $statement = $this->database->prepare(
                'INSERT INTO media_files
                 (owner_id, storage_disk, object_key, original_name, mime_type, extension,
                  size_bytes, sha256, visibility, purpose, scan_status)
                 VALUES (:owner_id, \'local_private\', :object_key, :original_name, :mime_type,
                         :extension, :size_bytes, :sha256, \'private\', :purpose, \'pending\')'
            );
            $statement->execute([
                'owner_id' => $ownerId,
                'object_key' => $stored['object_key'],
                'original_name' => $stored['original_name'],
                'mime_type' => $stored['mime_type'],
                'extension' => $stored['extension'],
                'size_bytes' => $stored['size_bytes'],
                'sha256' => $stored['sha256'],
                'purpose' => $purpose,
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
     * @return list<array<string,mixed>>
     */
    public function mine(int $userId, ?string $purpose = null, int $limit = 50): array
    {
        $allowedPurposes = ['general', 'portfolio', 'chat', 'order_reference', 'payment_receipt', 'delivery'];
        if ($purpose !== null && !in_array($purpose, $allowedPurposes, true)) {
            throw new HttpException(422, 'invalid_media_purpose', 'نوع کاربرد فایل معتبر نیست.');
        }

        $limit = max(1, min($limit, 100));
        $sql = 'SELECT id, original_name, mime_type, extension, size_bytes,
                       purpose, scan_status, created_at
                FROM media_files
                WHERE owner_id = :owner_id AND deleted_at IS NULL';
        if ($purpose !== null) {
            $sql .= ' AND purpose = :purpose';
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT :limit';

        $statement = $this->database->prepare($sql);
        $statement->bindValue(':owner_id', $userId, PDO::PARAM_INT);
        if ($purpose !== null) {
            $statement->bindValue(':purpose', $purpose);
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * Public portfolio media only. No session is needed; all other media stays private.
     *
     * @return array{path:string,mime_type:string,size_bytes:int}
     */
    public function getPublicImage(int $mediaId): array
    {
        $statement = $this->database->prepare(
            'SELECT storage_disk, object_key, mime_type, size_bytes
             FROM media_files
             WHERE id = :id
               AND visibility = \'public\'
               AND purpose = \'portfolio\'
               AND scan_status = \'clean\'
               AND deleted_at IS NULL
             LIMIT 1'
        );
        $statement->execute(['id' => $mediaId]);
        $media = $statement->fetch();

        if (!is_array($media)) {
            throw new HttpException(404, 'public_media_not_found', 'تصویر عمومی پیدا نشد.');
        }
        if (!in_array($media['mime_type'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new HttpException(415, 'public_media_type_forbidden', 'این نوع رسانه برای نمایش عمومی مجاز نیست.');
        }
        if ($media['storage_disk'] !== 'local_private') {
            throw new HttpException(501, 'storage_driver_unavailable', 'روش ذخیره‌سازی این تصویر در دسترس نیست.');
        }

        try {
            $path = $this->storage->pathForKey((string) $media['object_key']);
        } catch (RuntimeException) {
            throw new HttpException(404, 'public_media_not_found', 'تصویر عمومی پیدا نشد.');
        }

        if (!is_file($path) || !is_readable($path)) {
            throw new HttpException(404, 'public_media_not_found', 'تصویر عمومی پیدا نشد.');
        }

        return [
            'path' => $path,
            'mime_type' => (string) $media['mime_type'],
            'size_bytes' => (int) $media['size_bytes'],
        ];
    }

    /**
     * @return array{path:string,original_name:string,mime_type:string,size_bytes:int}
     */
    public function getDownload(int $userId, int $mediaId): array
    {
        $statement = $this->database->prepare(
            'SELECT m.id, m.owner_id, m.storage_disk, m.object_key, m.original_name,
                    m.mime_type, m.size_bytes, m.visibility, m.purpose, m.scan_status, m.deleted_at,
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

        if ($media['scan_status'] === 'blocked'
            || ($media['scan_status'] !== 'clean' && $media['requester_role'] !== 'admin')) {
            throw new HttpException(423, 'media_not_ready', 'این فایل تا پایان بررسی در دسترس نیست.');
        }

        $allowed = (
                $media['visibility'] === 'public'
                && $media['purpose'] === 'portfolio'
            )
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

    /**
     * @return list<array<string, mixed>>
     */
    public function pendingForReview(int $limit = 40): array
    {
        $limit = max(1, min($limit, 100));
        $statement = $this->database->prepare(
            'SELECT m.id, m.owner_id, u.username, u.display_name,
                    m.original_name, m.mime_type, m.extension, m.size_bytes,
                    m.sha256, m.created_at
             FROM media_files AS m
             INNER JOIN users AS u ON u.id = m.owner_id
             WHERE m.scan_status = \'pending\' AND m.deleted_at IS NULL
             ORDER BY m.created_at ASC, m.id ASC
             LIMIT :limit'
        );
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * Records the result of a file safety review. The caller must be an authenticated admin.
     *
     * @return array{id:int,scan_status:string}
     */
    public function reviewScanStatus(int $adminId, int $mediaId, string $result, ?string $note = null): array
    {
        if (!in_array($result, ['clean', 'blocked'], true)) {
            throw new HttpException(422, 'validation_error', 'نتیجهٔ بررسی فایل معتبر نیست.');
        }

        $note = $note === null ? null : trim($note);
        if ($note !== null && mb_strlen($note) > 1000) {
            throw new HttpException(422, 'validation_error', 'توضیح بررسی بیش از حد طولانی است.');
        }

        try {
            $this->database->beginTransaction();

            $query = $this->database->prepare(
                'SELECT id, owner_id, scan_status
                 FROM media_files
                 WHERE id = :id AND deleted_at IS NULL
                 FOR UPDATE'
            );
            $query->execute(['id' => $mediaId]);
            $media = $query->fetch();

            if (!is_array($media)) {
                throw new HttpException(404, 'media_not_found', 'فایل پیدا نشد.');
            }
            if ($media['scan_status'] !== 'pending') {
                throw new HttpException(409, 'media_already_reviewed', 'وضعیت بررسی این فایل قبلاً تعیین شده است.');
            }

            $this->database->prepare(
                'UPDATE media_files SET scan_status = :scan_status WHERE id = :id'
            )->execute([
                'scan_status' => $result,
                'id' => $mediaId,
            ]);

            $this->database->prepare(
                'INSERT INTO admin_audit_logs (admin_id, action, target_type, target_id, details)
                 VALUES (:admin_id, :action, \'media_file\', :target_id, :details)'
            )->execute([
                'admin_id' => $adminId,
                'action' => 'media_scan_' . $result,
                'target_id' => $mediaId,
                'details' => json_encode(['note' => $note], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);

            $this->database->prepare(
                'INSERT INTO notifications (user_id, type, title, body, resource_type, resource_id)
                 VALUES (:user_id, :type, :title, :body, \'media\', :resource_id)'
            )->execute([
                'user_id' => (int) $media['owner_id'],
                'type' => 'media_' . $result,
                'title' => $result === 'clean' ? 'فایل تأیید شد' : 'فایل تأیید نشد',
                'body' => $result === 'clean'
                    ? 'فایل پس از بررسی برای استفاده در سامانه فعال شد.'
                    : 'فایل پس از بررسی قابل استفاده نیست.',
                'resource_id' => $mediaId,
            ]);

            $this->database->commit();

            return [
                'id' => $mediaId,
                'scan_status' => $result,
            ];
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    private function hasLinkedAccess(int $userId, int $mediaId): bool
    {
        $statement = $this->database->prepare(
            'SELECT
                EXISTS(
                    SELECT 1
                    FROM message_attachments AS ma
                    INNER JOIN messages AS msg ON msg.id = ma.message_id
                    INNER JOIN media_files AS chat_media ON chat_media.id = ma.media_file_id
                    INNER JOIN conversation_participants AS cp
                        ON cp.conversation_id = msg.conversation_id
                    WHERE ma.media_file_id = :media_id_chat AND cp.user_id = :user_id_chat
                      AND chat_media.purpose = \'chat\'
                      AND msg.deleted_at IS NULL
                ) AS chat_access,
                EXISTS(
                    SELECT 1
                    FROM project_deliveries AS pd
                    INNER JOIN projects AS p ON p.id = pd.project_id
                    INNER JOIN media_files AS delivery_media ON delivery_media.id = pd.media_file_id
                    WHERE pd.media_file_id = :media_id_delivery
                      AND delivery_media.purpose = \'delivery\'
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
