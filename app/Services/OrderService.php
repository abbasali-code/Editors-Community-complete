<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use App\Support\Decimal;
use PDO;
use PDOException;

final class OrderService
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(int $employerId, array $input): array
    {
        $title = $this->requiredString($input, 'title', 5, 180);
        $description = $this->requiredString($input, 'description', 20, 5000);
        $professionIds = $this->professionIds($input['profession_ids'] ?? []);
        $budgetMin = $this->money($input['budget_min'] ?? null, 'budget_min');
        $budgetMax = $this->money($input['budget_max'] ?? null, 'budget_max');

        if ($budgetMin === null && $budgetMax === null) {
            throw new HttpException(422, 'validation_error', 'حداقل یکی از مبلغ‌های بودجه باید مشخص شود.', [
                'budget' => 'required',
            ]);
        }

        if ($budgetMin !== null && $budgetMax !== null && Decimal::compare($budgetMax, $budgetMin) < 0) {
            throw new HttpException(422, 'validation_error', 'حداکثر بودجه نمی‌تواند کمتر از حداقل بودجه باشد.', [
                'budget_max' => 'less_than_minimum',
            ]);
        }

        $durationDays = null;
        if (array_key_exists('duration_days', $input) && $input['duration_days'] !== null && $input['duration_days'] !== '') {
            $durationDays = filter_var($input['duration_days'], FILTER_VALIDATE_INT);
            if ($durationDays === false || $durationDays < 1 || $durationDays > 3650) {
                throw new HttpException(422, 'validation_error', 'مدت سفارش معتبر نیست.', [
                    'duration_days' => 'invalid_range',
                ]);
            }
        }

        $this->assertActiveProfessions($professionIds);

        $publicCode = strtoupper(bin2hex(random_bytes(6)));

        try {
            $this->database->beginTransaction();

            $statement = $this->database->prepare(
                'INSERT INTO orders
                 (public_code, employer_id, title, description, budget_min, budget_max, currency, duration_days, status)
                 VALUES (:public_code, :employer_id, :title, :description, :budget_min, :budget_max, \'IRR\', :duration_days, \'open\')'
            );
            $statement->execute([
                'public_code' => $publicCode,
                'employer_id' => $employerId,
                'title' => $title,
                'description' => $description,
                'budget_min' => $budgetMin,
                'budget_max' => $budgetMax,
                'duration_days' => $durationDays,
            ]);

            $orderId = (int) $this->database->lastInsertId();
            $link = $this->database->prepare(
                'INSERT INTO order_professions (order_id, profession_id)
                 VALUES (:order_id, :profession_id)'
            );

            foreach ($professionIds as $professionId) {
                $link->execute([
                    'order_id' => $orderId,
                    'profession_id' => $professionId,
                ]);
            }

            $this->database->commit();

            (new AnalyticsService($this->database))->record('order_created', $employerId, [
                'source' => 'employer',
            ]);

            return [
                'id' => $orderId,
                'public_code' => $publicCode,
                'title' => $title,
                'status' => 'open',
            ];
        } catch (PDOException $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function openForEditor(int $editorId, int $limit = 30): array
    {
        $limit = max(1, min($limit, 50));
        $statement = $this->database->prepare(
            'SELECT DISTINCT o.id, o.public_code, o.title, o.description,
                    o.budget_min, o.budget_max, o.currency, o.duration_days, o.created_at
             FROM orders AS o
             INNER JOIN order_professions AS op ON op.order_id = o.id
             INNER JOIN user_professions AS up ON up.profession_id = op.profession_id
             WHERE up.user_id = :editor_id
               AND o.status = \'open\'
               AND o.deleted_at IS NULL
             ORDER BY o.created_at DESC
             LIMIT :limit'
        );
        $statement->bindValue(':editor_id', $editorId, PDO::PARAM_INT);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forEmployer(int $employerId, int $limit = 30): array
    {
        $limit = max(1, min($limit, 50));
        $statement = $this->database->prepare(
            'SELECT id, public_code, title, description, budget_min, budget_max,
                    currency, duration_days, status, created_at
             FROM orders
             WHERE employer_id = :employer_id AND deleted_at IS NULL
             ORDER BY created_at DESC
             LIMIT :limit'
        );
        $statement->bindValue(':employer_id', $employerId, PDO::PARAM_INT);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }


    public function cancel(int $employerId, int $orderId): void
    {
        try {
            $this->database->beginTransaction();

            $query = $this->database->prepare(
                'SELECT id, employer_id, status
                 FROM orders
                 WHERE id = :id AND deleted_at IS NULL
                 FOR UPDATE'
            );
            $query->execute(['id' => $orderId]);
            $order = $query->fetch();

            if (!is_array($order)) {
                throw new HttpException(404, 'order_not_found', 'سفارش پیدا نشد.');
            }
            if ((int) $order['employer_id'] !== $employerId) {
                throw new HttpException(403, 'order_forbidden', 'این سفارش متعلق به شما نیست.');
            }
            if ($order['status'] !== 'open') {
                throw new HttpException(409, 'order_not_cancellable', 'فقط سفارش باز و بدون پروژهٔ پذیرفته‌شده قابل لغو است.');
            }

            $this->database->prepare(
                'UPDATE orders SET status = \'cancelled\'
                 WHERE id = :id AND status = \'open\''
            )->execute(['id' => $orderId]);

            $pendingEditors = $this->database->prepare(
                'SELECT editor_id FROM offers WHERE order_id = :order_id AND status = \'pending\''
            );
            $pendingEditors->execute(['order_id' => $orderId]);
            $notify = $this->database->prepare(
                'INSERT INTO notifications (user_id, type, title, body, resource_type, resource_id)
                 VALUES (:user_id, \'order_cancelled\', \'سفارش لغو شد\',
                         \'کارفرما این سفارش را لغو کرده است.\', \'order\', :resource_id)'
            );
            foreach ($pendingEditors->fetchAll(PDO::FETCH_COLUMN) as $editorId) {
                $notify->execute(['user_id' => (int) $editorId, 'resource_id' => $orderId]);
            }

            $this->database->prepare(
                'UPDATE offers SET status = \'rejected\'
                 WHERE order_id = :order_id AND status = \'pending\''
            )->execute(['order_id' => $orderId]);

            $this->database->commit();
        } catch (\\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @param mixed $value
     * @return list<int>
     */
    private function professionIds(mixed $value): array
    {
        if (!is_array($value) || count($value) < 1 || count($value) > 4) {
            throw new HttpException(422, 'validation_error', 'برای سفارش باید بین یک تا چهار تخصص انتخاب کنید.', [
                'profession_ids' => 'invalid_count',
            ]);
        }

        $ids = [];
        foreach ($value as $item) {
            $id = filter_var($item, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new HttpException(422, 'validation_error', 'شناسهٔ تخصص معتبر نیست.', [
                    'profession_ids' => 'invalid_id',
                ]);
            }
            $ids[] = (int) $id;
        }

        $ids = array_values(array_unique($ids));
        if (count($ids) !== count($value)) {
            throw new HttpException(422, 'validation_error', 'تخصص تکراری یا نامعتبر است.', [
                'profession_ids' => 'duplicate_or_invalid',
            ]);
        }

        return $ids;
    }

    /**
     * @param list<int> $professionIds
     */
    private function assertActiveProfessions(array $professionIds): void
    {
        $placeholders = implode(',', array_fill(0, count($professionIds), '?'));
        $statement = $this->database->prepare(
            "SELECT COUNT(*) FROM professions WHERE is_active = 1 AND id IN ($placeholders)"
        );
        $statement->execute($professionIds);

        if ((int) $statement->fetchColumn() !== count($professionIds)) {
            throw new HttpException(422, 'validation_error', 'یکی از تخصص‌های انتخاب‌شده فعال نیست.', [
                'profession_ids' => 'unavailable_profession',
            ]);
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function requiredString(array $input, string $key, int $minLength, int $maxLength): string
    {
        $value = isset($input[$key]) && is_string($input[$key]) ? trim($input[$key]) : '';

        if (mb_strlen($value) < $minLength || mb_strlen($value) > $maxLength) {
            throw new HttpException(422, 'validation_error', 'برخی از اطلاعات سفارش معتبر نیستند.', [
                $key => 'invalid_length',
            ]);
        }

        return $value;
    }

    private function money(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new HttpException(422, 'validation_error', 'مبلغ معتبر نیست.', [
                $field => 'invalid_type',
            ]);
        }

        $normalized = (string) $value;
        if (!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/', $normalized)) {
            throw new HttpException(422, 'validation_error', 'مبلغ باید عددی مثبت و حداکثر دو رقم اعشار داشته باشد.', [
                $field => 'invalid_format',
            ]);
        }

        return $normalized;
    }
}
