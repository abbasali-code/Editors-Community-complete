<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use PDO;
use PDOException;

final class OfferService
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(int $editorId, array $input): array
    {
        $orderId = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT);
        if ($orderId === false || $orderId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ سفارش معتبر نیست.', [
                'order_id' => 'invalid_id',
            ]);
        }

        $price = $this->money($input['price'] ?? null);
        if ((float) $price <= 0) {
            throw new HttpException(422, 'validation_error', 'مبلغ پیشنهاد باید بیشتر از صفر باشد.', [
                'price' => 'must_be_positive',
            ]);
        }

        $durationDays = filter_var($input['duration_days'] ?? null, FILTER_VALIDATE_INT);
        if ($durationDays === false || $durationDays < 1 || $durationDays > 3650) {
            throw new HttpException(422, 'validation_error', 'زمان پیشنهادی معتبر نیست.', [
                'duration_days' => 'invalid_range',
            ]);
        }

        $messageValue = $input['message'] ?? null;
        if ($messageValue !== null && !is_string($messageValue)) {
            throw new HttpException(422, 'validation_error', 'متن پیشنهاد معتبر نیست.', [
                'message' => 'invalid_type',
            ]);
        }
        $message = is_string($messageValue) ? trim($messageValue) : null;
        if ($message !== null && mb_strlen($message) > 2000) {
            throw new HttpException(422, 'validation_error', 'متن پیشنهاد بیش از حد طولانی است.', [
                'message' => 'too_long',
            ]);
        }

        try {
            $this->database->beginTransaction();

            $orderQuery = $this->database->prepare(
                'SELECT id, employer_id, title, currency, status
                 FROM orders
                 WHERE id = :id AND deleted_at IS NULL
                 FOR UPDATE'
            );
            $orderQuery->execute(['id' => $orderId]);
            $order = $orderQuery->fetch();

            if (!is_array($order)) {
                throw new HttpException(404, 'order_not_found', 'سفارش پیدا نشد.');
            }
            if ($order['status'] !== 'open') {
                throw new HttpException(409, 'order_not_open', 'این سفارش دیگر پیشنهاد جدید نمی‌پذیرد.');
            }

            $professionMatch = $this->database->prepare(
                'SELECT COUNT(*)
                 FROM order_professions AS op
                 INNER JOIN user_professions AS up ON up.profession_id = op.profession_id
                 WHERE op.order_id = :order_id AND up.user_id = :editor_id'
            );
            $professionMatch->execute([
                'order_id' => $orderId,
                'editor_id' => $editorId,
            ]);

            if ((int) $professionMatch->fetchColumn() < 1) {
                throw new HttpException(403, 'profession_mismatch', 'تخصص‌های پروفایل شما با این سفارش تطبیق ندارد.');
            }

            $statement = $this->database->prepare(
                'INSERT INTO offers
                 (order_id, editor_id, price, currency, duration_days, message, status)
                 VALUES (:order_id, :editor_id, :price, :currency, :duration_days, :message, \'pending\')'
            );
            $statement->execute([
                'order_id' => $orderId,
                'editor_id' => $editorId,
                'price' => $price,
                'currency' => (string) $order['currency'],
                'duration_days' => $durationDays,
                'message' => $message,
            ]);

            $offerId = (int) $this->database->lastInsertId();

            $notification = $this->database->prepare(
                'INSERT INTO notifications (user_id, type, title, body, resource_type, resource_id)
                 VALUES (:user_id, \'offer_received\', \'پیشنهاد جدید دریافت شد\', :body, \'order\', :resource_id)'
            );
            $notification->execute([
                'user_id' => (int) $order['employer_id'],
                'body' => 'برای سفارش «' . (string) $order['title'] . '» پیشنهاد جدیدی ثبت شد.',
                'resource_id' => $orderId,
            ]);

            $this->database->commit();

            (new AnalyticsService($this->database))->record('offer_submitted', $editorId, [
                'source' => 'editor',
            ]);

            return [
                'id' => $offerId,
                'order_id' => (int) $orderId,
                'price' => $price,
                'currency' => (string) $order['currency'],
                'duration_days' => $durationDays,
                'status' => 'pending',
            ];
        } catch (PDOException $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }

            if ($exception->getCode() === '23000') {
                throw new HttpException(409, 'offer_already_exists', 'برای این سفارش قبلاً پیشنهاد ثبت کرده‌اید.');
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
    public function forOrder(int $employerId, int $orderId): array
    {
        $owner = $this->database->prepare(
            'SELECT id FROM orders WHERE id = :order_id AND employer_id = :employer_id AND deleted_at IS NULL'
        );
        $owner->execute([
            'order_id' => $orderId,
            'employer_id' => $employerId,
        ]);

        if ($owner->fetchColumn() === false) {
            throw new HttpException(404, 'order_not_found', 'سفارش پیدا نشد.');
        }

        $statement = $this->database->prepare(
            'SELECT f.id, f.editor_id, u.display_name AS editor_name, f.price, f.currency,
                    f.duration_days, f.message, f.status, f.created_at
             FROM offers AS f
             INNER JOIN users AS u ON u.id = f.editor_id
             WHERE f.order_id = :order_id
             ORDER BY f.created_at ASC'
        );
        $statement->execute(['order_id' => $orderId]);

        return $statement->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function mine(int $editorId, int $limit = 30): array
    {
        $limit = max(1, min($limit, 50));
        $statement = $this->database->prepare(
            'SELECT f.id, f.order_id, o.public_code, o.title AS order_title, f.price,
                    f.currency, f.duration_days, f.message, f.status, f.created_at
             FROM offers AS f
             INNER JOIN orders AS o ON o.id = f.order_id
             WHERE f.editor_id = :editor_id
             ORDER BY f.created_at DESC
             LIMIT :limit'
        );
        $statement->bindValue(':editor_id', $editorId, PDO::PARAM_INT);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * Accepts one offer, rejects the other pending offers and creates the project
     * in a single transaction while the order row is locked.
     *
     * @return array<string, mixed>
     */
    public function accept(int $employerId, int $offerId): array
    {
        try {
            $this->database->beginTransaction();

            $query = $this->database->prepare(
                'SELECT o.id AS order_id, o.employer_id, o.status AS order_status,
                        o.title AS order_title, f.id AS offer_id, f.editor_id,
                        f.price, f.currency, f.duration_days, f.status AS offer_status
                 FROM orders AS o
                 INNER JOIN offers AS f ON f.order_id = o.id
                 WHERE f.id = :offer_id
                 FOR UPDATE'
            );
            $query->execute(['offer_id' => $offerId]);
            $row = $query->fetch();

            if (!is_array($row)) {
                throw new HttpException(404, 'offer_not_found', 'پیشنهاد پیدا نشد.');
            }
            if ((int) $row['employer_id'] !== $employerId) {
                throw new HttpException(403, 'not_order_owner', 'شما مالک این سفارش نیستید.');
            }
            if ($row['order_status'] !== 'open' || $row['offer_status'] !== 'pending') {
                throw new HttpException(409, 'offer_not_available', 'این پیشنهاد دیگر قابل پذیرش نیست.');
            }

            $this->database->prepare(
                'UPDATE offers SET status = \'accepted\' WHERE id = :offer_id AND status = \'pending\''
            )->execute(['offer_id' => $offerId]);

            $this->database->prepare(
                'UPDATE offers SET status = \'rejected\'
                 WHERE order_id = :order_id AND id <> :offer_id AND status = \'pending\''
            )->execute([
                'order_id' => (int) $row['order_id'],
                'offer_id' => $offerId,
            ]);

            $this->database->prepare(
                'UPDATE orders SET status = \'assigned\' WHERE id = :order_id AND status = \'open\''
            )->execute(['order_id' => (int) $row['order_id']]);

            $publicCode = strtoupper(bin2hex(random_bytes(6)));
            $projectInsert = $this->database->prepare(
                'INSERT INTO projects
                 (public_code, order_id, offer_id, employer_id, editor_id, status,
                  agreed_price, currency, agreed_duration_days)
                 VALUES (:public_code, :order_id, :offer_id, :employer_id, :editor_id,
                         \'assigned\', :agreed_price, :currency, :duration_days)'
            );
            $projectInsert->execute([
                'public_code' => $publicCode,
                'order_id' => (int) $row['order_id'],
                'offer_id' => $offerId,
                'employer_id' => $employerId,
                'editor_id' => (int) $row['editor_id'],
                'agreed_price' => (string) $row['price'],
                'currency' => (string) $row['currency'],
                'duration_days' => (int) $row['duration_days'],
            ]);
            $projectId = (int) $this->database->lastInsertId();

            $conversation = $this->database->prepare(
                'INSERT INTO conversations (project_id) VALUES (:project_id)'
            );
            $conversation->execute(['project_id' => $projectId]);
            $conversationId = (int) $this->database->lastInsertId();

            $participant = $this->database->prepare(
                'INSERT INTO conversation_participants (conversation_id, user_id)
                 VALUES (:conversation_id, :user_id)'
            );
            $participant->execute([
                'conversation_id' => $conversationId,
                'user_id' => $employerId,
            ]);
            $participant->execute([
                'conversation_id' => $conversationId,
                'user_id' => (int) $row['editor_id'],
            ]);

            $this->database->prepare(
                'INSERT INTO project_events (project_id, actor_id, event_type, from_status, to_status, note)
                 VALUES (:project_id, :actor_id, \'offer_accepted\', \'open\', \'assigned\', :note)'
            )->execute([
                'project_id' => $projectId,
                'actor_id' => $employerId,
                'note' => 'پیشنهاد انتخاب و پروژه ایجاد شد.',
            ]);

            $this->database->prepare(
                'INSERT INTO notifications (user_id, type, title, body, resource_type, resource_id)
                 VALUES (:user_id, \'project_assigned\', \'پیشنهاد شما پذیرفته شد\', :body, \'project\', :resource_id)'
            )->execute([
                'user_id' => (int) $row['editor_id'],
                'body' => 'پیشنهاد شما برای سفارش «' . (string) $row['order_title'] . '» پذیرفته شد.',
                'resource_id' => $projectId,
            ]);

            $this->database->commit();

            (new AnalyticsService($this->database))->record('offer_accepted', $employerId, [
                'source' => 'employer',
            ]);

            return [
                'project_id' => $projectId,
                'public_code' => $publicCode,
                'order_id' => (int) $row['order_id'],
                'offer_id' => $offerId,
                'editor_id' => (int) $row['editor_id'],
                'status' => 'assigned',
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

    public function reject(int $employerId, int $offerId): void
    {
        try {
            $this->database->beginTransaction();

            $query = $this->database->prepare(
                'SELECT o.id AS order_id, o.employer_id, o.status AS order_status,
                        f.editor_id, f.status AS offer_status
                 FROM orders AS o
                 INNER JOIN offers AS f ON f.order_id = o.id
                 WHERE f.id = :offer_id
                 FOR UPDATE'
            );
            $query->execute(['offer_id' => $offerId]);
            $row = $query->fetch();

            if (!is_array($row)) {
                throw new HttpException(404, 'offer_not_found', 'پیشنهاد پیدا نشد.');
            }
            if ((int) $row['employer_id'] !== $employerId) {
                throw new HttpException(403, 'not_order_owner', 'شما مالک این سفارش نیستید.');
            }
            if ($row['order_status'] !== 'open' || $row['offer_status'] !== 'pending') {
                throw new HttpException(409, 'offer_not_available', 'این پیشنهاد دیگر قابل رد کردن نیست.');
            }

            $this->database->prepare(
                'UPDATE offers SET status = \'rejected\' WHERE id = :offer_id'
            )->execute(['offer_id' => $offerId]);

            $this->database->prepare(
                'INSERT INTO notifications (user_id, type, title, body, resource_type, resource_id)
                 VALUES (:user_id, \'offer_rejected\', \'پیشنهاد شما رد شد\', \'کارفرما پیشنهاد شما را نپذیرفت.\', \'order\', :resource_id)'
            )->execute([
                'user_id' => (int) $row['editor_id'],
                'resource_id' => (int) $row['order_id'],
            ]);

            $this->database->commit();
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    private function money(mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new HttpException(422, 'validation_error', 'مبلغ پیشنهاد معتبر نیست.', [
                'price' => 'invalid_type',
            ]);
        }

        $normalized = (string) $value;
        if (!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/', $normalized)) {
            throw new HttpException(422, 'validation_error', 'مبلغ پیشنهاد باید عددی و حداکثر دو رقم اعشار داشته باشد.', [
                'price' => 'invalid_format',
            ]);
        }

        return $normalized;
    }
}
