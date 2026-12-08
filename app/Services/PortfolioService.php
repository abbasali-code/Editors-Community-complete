<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use PDO;

final class PortfolioService
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function mine(int $editorId): array
    {
        $statement = $this->database->prepare(
            'SELECT id, title, description, visibility, sort_order, created_at, updated_at
             FROM portfolio_items
             WHERE editor_id = :editor_id AND deleted_at IS NULL
             ORDER BY sort_order ASC, created_at DESC'
        );
        $statement->execute(['editor_id' => $editorId]);

        return $this->attachMedia($statement->fetchAll());
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function publicForEditor(int $editorId): array
    {
        $editor = $this->database->prepare(
            'SELECT id FROM users
             WHERE id = :id AND role = \'editor\' AND status = \'active\' AND deleted_at IS NULL'
        );
        $editor->execute(['id' => $editorId]);
        if ($editor->fetchColumn() === false) {
            throw new HttpException(404, 'editor_not_found', 'پروفایل ادیتور پیدا نشد.');
        }

        $statement = $this->database->prepare(
            'SELECT id, editor_id, title, description, visibility, sort_order, created_at, updated_at
             FROM portfolio_items
             WHERE editor_id = :editor_id AND visibility = \'public\' AND deleted_at IS NULL
             ORDER BY sort_order ASC, created_at DESC'
        );
        $statement->execute(['editor_id' => $editorId]);

        return $this->attachMedia($statement->fetchAll());
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function create(int $editorId, array $input): array
    {
        $title = $this->requiredString($input, 'title', 3, 180);
        $description = $this->optionalString($input, 'description', 5000);
        $visibility = $input['visibility'] ?? 'public';
        $mediaIds = $this->mediaIds($input['media_file_ids'] ?? []);

        if (!in_array($visibility, ['public', 'private', 'unlisted'], true)) {
            throw new HttpException(422, 'validation_error', 'وضعیت نمایش نمونه‌کار معتبر نیست.');
        }

        if ($visibility === 'public' && $mediaIds === []) {
            throw new HttpException(422, 'validation_error', 'برای انتشار عمومی نمونه‌کار، حداقل یک تصویر لازم است.');
        }

        try {
            $this->database->beginTransaction();
            $this->assertEditor($editorId);
            $this->assertPortfolioMedia($editorId, $mediaIds);

            $statement = $this->database->prepare(
                'INSERT INTO portfolio_items (editor_id, title, description, visibility)
                 VALUES (:editor_id, :title, :description, :visibility)'
            );
            $statement->execute([
                'editor_id' => $editorId,
                'title' => $title,
                'description' => $description,
                'visibility' => $visibility,
            ]);
            $itemId = (int) $this->database->lastInsertId();

            $this->replaceMedia($itemId, $mediaIds);
            $this->syncMediaVisibility($mediaIds);

            $this->database->commit();

            (new AnalyticsService($this->database))->record('portfolio_item_created', $editorId, [
                'source' => 'editor',
            ]);

            return $this->findOwned($editorId, $itemId);
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function update(int $editorId, array $input): array
    {
        $itemId = filter_var($input['portfolio_id'] ?? null, FILTER_VALIDATE_INT);
        if ($itemId === false || $itemId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ نمونه‌کار معتبر نیست.');
        }

        $title = $this->requiredString($input, 'title', 3, 180);
        $description = $this->optionalString($input, 'description', 5000);
        $visibility = $input['visibility'] ?? 'public';
        $mediaIds = $this->mediaIds($input['media_file_ids'] ?? []);

        if (!in_array($visibility, ['public', 'private', 'unlisted'], true)) {
            throw new HttpException(422, 'validation_error', 'وضعیت نمایش نمونه‌کار معتبر نیست.');
        }
        if ($visibility === 'public' && $mediaIds === []) {
            throw new HttpException(422, 'validation_error', 'برای انتشار عمومی نمونه‌کار، حداقل یک تصویر لازم است.');
        }

        try {
            $this->database->beginTransaction();
            $this->assertEditor($editorId);

            $current = $this->database->prepare(
                'SELECT id FROM portfolio_items
                 WHERE id = :id AND editor_id = :editor_id AND deleted_at IS NULL
                 FOR UPDATE'
            );
            $current->execute(['id' => $itemId, 'editor_id' => $editorId]);
            if ($current->fetchColumn() === false) {
                throw new HttpException(404, 'portfolio_not_found', 'نمونه‌کار پیدا نشد.');
            }

            $oldMedia = $this->database->prepare(
                'SELECT media_file_id FROM portfolio_media WHERE portfolio_item_id = :item_id'
            );
            $oldMedia->execute(['item_id' => $itemId]);
            $oldMediaIds = array_map('intval', $oldMedia->fetchAll(PDO::FETCH_COLUMN));

            $this->assertPortfolioMedia($editorId, $mediaIds);

            $this->database->prepare(
                'UPDATE portfolio_items
                 SET title = :title, description = :description, visibility = :visibility
                 WHERE id = :id'
            )->execute([
                'title' => $title,
                'description' => $description,
                'visibility' => $visibility,
                'id' => $itemId,
            ]);

            $this->replaceMedia($itemId, $mediaIds);
            $this->syncMediaVisibility(array_values(array_unique(array_merge($oldMediaIds, $mediaIds))));

            $this->database->commit();

            return $this->findOwned($editorId, $itemId);
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    public function delete(int $editorId, int $itemId): void
    {
        try {
            $this->database->beginTransaction();

            $query = $this->database->prepare(
                'SELECT id FROM portfolio_items
                 WHERE id = :id AND editor_id = :editor_id AND deleted_at IS NULL
                 FOR UPDATE'
            );
            $query->execute(['id' => $itemId, 'editor_id' => $editorId]);
            if ($query->fetchColumn() === false) {
                throw new HttpException(404, 'portfolio_not_found', 'نمونه‌کار پیدا نشد.');
            }

            $media = $this->database->prepare(
                'SELECT media_file_id FROM portfolio_media WHERE portfolio_item_id = :item_id'
            );
            $media->execute(['item_id' => $itemId]);
            $mediaIds = array_map('intval', $media->fetchAll(PDO::FETCH_COLUMN));

            $this->database->prepare(
                'UPDATE portfolio_items SET deleted_at = UTC_TIMESTAMP() WHERE id = :id'
            )->execute(['id' => $itemId]);

            $this->syncMediaVisibility($mediaIds);

            $this->database->commit();
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    private function assertEditor(int $editorId): void
    {
        $statement = $this->database->prepare(
            'SELECT id FROM users
             WHERE id = :id AND role = \'editor\' AND status = \'active\' AND deleted_at IS NULL
             FOR UPDATE'
        );
        $statement->execute(['id' => $editorId]);
        if ($statement->fetchColumn() === false) {
            throw new HttpException(403, 'editor_required', 'فقط ادیتور فعال می‌تواند نمونه‌کار مدیریت کند.');
        }
    }

    /**
     * @param list<int> $mediaIds
     */
    private function assertPortfolioMedia(int $editorId, array $mediaIds): void
    {
        if ($mediaIds === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($mediaIds), '?'));
        $query = $this->database->prepare(
            "SELECT id FROM media_files
             WHERE owner_id = ? AND purpose = 'portfolio'
               AND scan_status = 'clean' AND deleted_at IS NULL
               AND mime_type IN ('image/jpeg', 'image/png', 'image/webp')
               AND id IN ($placeholders)"
        );
        $query->execute(array_merge([$editorId], $mediaIds));
        if (count($query->fetchAll(PDO::FETCH_COLUMN)) !== count($mediaIds)) {
            throw new HttpException(422, 'invalid_portfolio_media', 'یکی از تصاویر متعلق به شما نیست، تأیید نشده یا برای نمونه‌کار مجاز نیست.');
        }
    }

    /**
     * @param list<int> $mediaIds
     */
    private function replaceMedia(int $itemId, array $mediaIds): void
    {
        $this->database->prepare('DELETE FROM portfolio_media WHERE portfolio_item_id = :item_id')
            ->execute(['item_id' => $itemId]);

        if ($mediaIds === []) {
            return;
        }

        $insert = $this->database->prepare(
            'INSERT INTO portfolio_media (portfolio_item_id, media_file_id, sort_order)
             VALUES (:item_id, :media_id, :sort_order)'
        );
        foreach ($mediaIds as $index => $mediaId) {
            $insert->execute([
                'item_id' => $itemId,
                'media_id' => $mediaId,
                'sort_order' => $index,
            ]);
        }
    }

    /**
     * @param list<int> $mediaIds
     */
    private function syncMediaVisibility(array $mediaIds): void
    {
        if ($mediaIds === []) {
            return;
        }

        $statement = $this->database->prepare(
            'UPDATE media_files AS mf
             SET mf.visibility = CASE
                 WHEN EXISTS (
                    SELECT 1
                    FROM portfolio_media AS pm
                    INNER JOIN portfolio_items AS pi ON pi.id = pm.portfolio_item_id
                    WHERE pm.media_file_id = mf.id
                      AND pi.visibility = \'public\'
                      AND pi.deleted_at IS NULL
                 ) THEN \'public\'
                 ELSE \'private\'
             END
             WHERE mf.id = :media_id AND mf.purpose = \'portfolio\''
        );

        foreach (array_values(array_unique($mediaIds)) as $mediaId) {
            $statement->execute(['media_id' => $mediaId]);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function findOwned(int $editorId, int $itemId): array
    {
        $statement = $this->database->prepare(
            'SELECT id, title, description, visibility, sort_order, created_at, updated_at
             FROM portfolio_items
             WHERE id = :id AND editor_id = :editor_id AND deleted_at IS NULL'
        );
        $statement->execute(['id' => $itemId, 'editor_id' => $editorId]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            throw new HttpException(404, 'portfolio_not_found', 'نمونه‌کار پیدا نشد.');
        }

        return $this->attachMedia([$row])[0];
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private function attachMedia(array $items): array
    {
        if ($items === []) {
            return [];
        }

        $ids = array_map(static fn (array $item): int => (int) $item['id'], $items);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $query = $this->database->prepare(
            "SELECT pm.portfolio_item_id, mf.id, mf.original_name, mf.mime_type,
                    mf.size_bytes, mf.visibility
             FROM portfolio_media AS pm
             INNER JOIN media_files AS mf ON mf.id = pm.media_file_id
             WHERE pm.portfolio_item_id IN ($placeholders)
               AND mf.deleted_at IS NULL
             ORDER BY pm.portfolio_item_id ASC, pm.sort_order ASC"
        );
        $query->execute($ids);

        $mediaByItem = [];
        foreach ($query->fetchAll() as $row) {
            $itemId = (int) $row['portfolio_item_id'];
            $mediaByItem[$itemId] ??= [];
            $mediaByItem[$itemId][] = [
                'id' => (int) $row['id'],
                'original_name' => (string) $row['original_name'],
                'mime_type' => (string) $row['mime_type'],
                'size_bytes' => (int) $row['size_bytes'],
                'visibility' => (string) $row['visibility'],
            ];
        }

        foreach ($items as &$item) {
            $item['media'] = $mediaByItem[(int) $item['id']] ?? [];
        }
        unset($item);

        return $items;
    }

    /**
     * @param mixed $value
     * @return list<int>
     */
    private function mediaIds(mixed $value): array
    {
        if (!is_array($value) || count($value) > 10) {
            throw new HttpException(422, 'validation_error', 'حداکثر ده فایل را می‌توانید به نمونه‌کار متصل کنید.');
        }

        $ids = [];
        foreach ($value as $item) {
            $id = filter_var($item, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new HttpException(422, 'validation_error', 'شناسهٔ فایل معتبر نیست.');
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));

        if (count($ids) !== count($value)) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ فایل تکراری است.');
        }

        return $ids;
    }

    /**
     * @param array<string,mixed> $input
     */
    private function requiredString(array $input, string $key, int $minLength, int $maxLength): string
    {
        $value = isset($input[$key]) && is_string($input[$key]) ? trim($input[$key]) : '';
        if (mb_strlen($value) < $minLength || mb_strlen($value) > $maxLength) {
            throw new HttpException(422, 'validation_error', 'عنوان نمونه‌کار معتبر نیست.');
        }

        return $value;
    }

    /**
     * @param array<string,mixed> $input
     */
    private function optionalString(array $input, string $key, int $maxLength): ?string
    {
        $value = $input[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new HttpException(422, 'validation_error', 'توضیحات نمونه‌کار معتبر نیست.');
        }
        $value = is_string($value) ? trim($value) : null;

        if ($value !== null && mb_strlen($value) > $maxLength) {
            throw new HttpException(422, 'validation_error', 'توضیحات نمونه‌کار بیش از حد طولانی است.');
        }

        return $value;
    }
}
