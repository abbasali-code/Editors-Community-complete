<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use PDO;

final class PaymentService
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function submitManualReceipt(
        int $employerId,
        int $projectId,
        string $amount,
        int $receiptMediaId,
        string $paymentType = 'final'
    ): array {
        $amount = $this->normalizeMoney($amount);
        if ((float) $amount <= 0) {
            throw new HttpException(422, 'validation_error', 'مبلغ پرداخت باید بیشتر از صفر باشد.', [
                'amount' => 'must_be_positive',
            ]);
        }

        if (!in_array($paymentType, ['deposit', 'milestone', 'final', 'other'], true)) {
            throw new HttpException(422, 'validation_error', 'نوع پرداخت معتبر نیست.', [
                'payment_type' => 'invalid_choice',
            ]);
        }

        try {
            $this->database->beginTransaction();

            $projectQuery = $this->database->prepare(
                'SELECT id, employer_id, status, currency
                 FROM projects WHERE id = :id FOR UPDATE'
            );
            $projectQuery->execute(['id' => $projectId]);
            $project = $projectQuery->fetch();

            if (!is_array($project)) {
                throw new HttpException(404, 'project_not_found', 'پروژه پیدا نشد.');
            }
            if ((int) $project['employer_id'] !== $employerId) {
                throw new HttpException(403, 'project_forbidden', 'این پروژه متعلق به شما نیست.');
            }
            if (!in_array($project['status'], ['in_progress', 'delivered'], true)) {
                throw new HttpException(409, 'payment_not_available', 'در این وضعیت امکان ثبت پرداخت وجود ندارد.');
            }

            $mediaQuery = $this->database->prepare(
                'SELECT id FROM media_files
                 WHERE id = :media_id AND owner_id = :owner_id
                   AND visibility = \'private\'
                   AND scan_status IN (\'clean\', \'not_required\')
                   AND deleted_at IS NULL
                 LIMIT 1'
            );
            $mediaQuery->execute([
                'media_id' => $receiptMediaId,
                'owner_id' => $employerId,
            ]);
            if ($mediaQuery->fetchColumn() === false) {
                throw new HttpException(422, 'receipt_file_unavailable', 'فایل رسید خصوصی و معتبر پیدا نشد.');
            }

            $statement = $this->database->prepare(
                'INSERT INTO payment_records
                 (project_id, payer_id, payment_type, amount, currency, provider,
                  idempotency_key, receipt_media_id, status, submitted_at)
                 VALUES (:project_id, :payer_id, :payment_type, :amount, :currency,
                         \'manual\', :idempotency_key, :receipt_media_id, \'submitted\', UTC_TIMESTAMP())'
            );
            $statement->execute([
                'project_id' => $projectId,
                'payer_id' => $employerId,
                'payment_type' => $paymentType,
                'amount' => $amount,
                'currency' => (string) $project['currency'],
                'idempotency_key' => bin2hex(random_bytes(24)),
                'receipt_media_id' => $receiptMediaId,
            ]);
            $paymentId = (int) $this->database->lastInsertId();

            $this->database->prepare(
                'INSERT INTO notifications (user_id, type, title, body, resource_type, resource_id)
                 VALUES (:user_id, \'payment_submitted\', \'رسید پرداخت ثبت شد\',
                         \'رسید پرداخت شما برای بررسی ثبت شد.\', \'payment\', :resource_id)'
            )->execute([
                'user_id' => $employerId,
                'resource_id' => $paymentId,
            ]);

            $this->database->commit();

            (new AnalyticsService($this->database))->record('payment_receipt_submitted', $employerId, [
                'payment_type' => $paymentType,
                'source' => 'manual',
            ]);

            return [
                'id' => $paymentId,
                'project_id' => $projectId,
                'amount' => $amount,
                'currency' => (string) $project['currency'],
                'status' => 'submitted',
            ];
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @return array{payment_id:int,status:string,approved_total:string,delivery_released:bool}
     */
    public function review(int $adminId, int $paymentId, string $decision, ?string $note = null): array
    {
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new HttpException(422, 'validation_error', 'نتیجهٔ بررسی معتبر نیست.');
        }

        $note = $note === null ? null : trim($note);
        if ($note !== null && mb_strlen($note) > 1000) {
            throw new HttpException(422, 'validation_error', 'توضیح بررسی بیش از حد طولانی است.', [
                'note' => 'too_long',
            ]);
        }

        try {
            $this->database->beginTransaction();

            $paymentQuery = $this->database->prepare(
                'SELECT pr.id, pr.project_id, pr.payer_id, pr.amount, pr.status,
                        p.employer_id, p.editor_id, p.agreed_price
                 FROM payment_records AS pr
                 INNER JOIN projects AS p ON p.id = pr.project_id
                 WHERE pr.id = :payment_id
                 FOR UPDATE'
            );
            $paymentQuery->execute(['payment_id' => $paymentId]);
            $payment = $paymentQuery->fetch();

            if (!is_array($payment)) {
                throw new HttpException(404, 'payment_not_found', 'رکورد پرداخت پیدا نشد.');
            }
            if ($payment['status'] !== 'submitted') {
                throw new HttpException(409, 'payment_already_reviewed', 'این رسید قبلاً بررسی شده است.');
            }

            $this->database->prepare(
                'UPDATE payment_records
                 SET status = :status, reviewed_by = :reviewed_by,
                     review_note = :review_note, reviewed_at = UTC_TIMESTAMP()
                 WHERE id = :id AND status = \'submitted\''
            )->execute([
                'status' => $decision,
                'reviewed_by' => $adminId,
                'review_note' => $note,
                'id' => $paymentId,
            ]);

            $sumQuery = $this->database->prepare(
                'SELECT COALESCE(SUM(amount), 0.00)
                 FROM payment_records
                 WHERE project_id = :project_id AND status = \'approved\''
            );
            $sumQuery->execute(['project_id' => (int) $payment['project_id']]);
            $approvedTotal = (string) $sumQuery->fetchColumn();

            $isFullyPaid = bccomp(
                number_format((float) $approvedTotal, 2, '.', ''),
                number_format((float) $payment['agreed_price'], 2, '.', ''),
                2
            ) >= 0;

            if ($decision === 'approved' && $isFullyPaid) {
                $this->database->prepare(
                    'UPDATE project_deliveries
                     SET access_status = \'released\', released_at = UTC_TIMESTAMP()
                     WHERE project_id = :project_id AND access_status = \'locked\''
                )->execute(['project_id' => (int) $payment['project_id']]);
            }

            $event = $decision === 'approved' ? 'payment_approved' : 'payment_rejected';
            $this->database->prepare(
                'INSERT INTO project_events (project_id, actor_id, event_type, note)
                 VALUES (:project_id, :actor_id, :event_type, :note)'
            )->execute([
                'project_id' => (int) $payment['project_id'],
                'actor_id' => $adminId,
                'event_type' => $event,
                'note' => $note,
            ]);

            $notifyTitle = $decision === 'approved' ? 'رسید پرداخت تأیید شد' : 'رسید پرداخت رد شد';
            $notifyBody = $decision === 'approved'
                ? ($isFullyPaid ? 'پرداخت کامل تأیید شد؛ فایل‌های تحویل آزاد شدند.' : 'پرداخت تأیید شد؛ برای آزادسازی خروجی، پرداخت باقی‌مانده لازم است.')
                : 'رسید پرداخت تأیید نشد؛ جزئیات را در پروژه بررسی کنید.';

            $this->database->prepare(
                'INSERT INTO notifications (user_id, type, title, body, resource_type, resource_id)
                 VALUES (:user_id, :type, :title, :body, \'project\', :resource_id)'
            )->execute([
                'user_id' => (int) $payment['payer_id'],
                'type' => $event,
                'title' => $notifyTitle,
                'body' => $notifyBody,
                'resource_id' => (int) $payment['project_id'],
            ]);

            $this->database->commit();

            return [
                'payment_id' => $paymentId,
                'status' => $decision,
                'approved_total' => $approvedTotal,
                'delivery_released' => $decision === 'approved' && $isFullyPaid,
            ];
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    private function normalizeMoney(string $amount): string
    {
        $amount = trim($amount);
        if (!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/', $amount)) {
            throw new HttpException(422, 'validation_error', 'مبلغ پرداخت معتبر نیست.', [
                'amount' => 'invalid_format',
            ]);
        }

        return $amount;
    }
}
