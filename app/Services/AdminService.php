<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use PDO;

final class AdminService
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function employerApplications(string $status = 'pending', int $limit = 30): array
    {
        if (!in_array($status, ['pending', 'approved', 'rejected', 'all'], true)) {
            throw new HttpException(422, 'validation_error', 'وضعیت درخواست معتبر نیست.');
        }

        $limit = max(1, min($limit, 100));
        $sql = 'SELECT ea.id, ea.user_id, ea.full_name, ea.city,
                       ea.contact_channel, ea.contact_value, ea.description,
                       ea.status, ea.review_note, ea.created_at, ea.reviewed_at,
                       u.username, u.display_name
                FROM employer_applications AS ea
                INNER JOIN users AS u ON u.id = ea.user_id';

        if ($status !== 'all') {
            $sql .= ' WHERE ea.status = :status';
        }

        $sql .= ' ORDER BY ea.created_at DESC LIMIT :limit';
        $statement = $this->database->prepare($sql);
        if ($status !== 'all') {
            $statement->bindValue(':status', $status);
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * @return array{application_id:int,user_id:int,application_status:string,account_status:string}
     */
    public function reviewEmployerApplication(
        int $adminId,
        int $applicationId,
        string $decision,
        ?string $note = null
    ): array {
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

            $statement = $this->database->prepare(
                'SELECT ea.id, ea.user_id, ea.status, u.role, u.status AS account_status
                 FROM employer_applications AS ea
                 INNER JOIN users AS u ON u.id = ea.user_id
                 WHERE ea.id = :application_id
                 FOR UPDATE'
            );
            $statement->execute(['application_id' => $applicationId]);
            $application = $statement->fetch();

            if (!is_array($application)) {
                throw new HttpException(404, 'application_not_found', 'درخواست کارفرما پیدا نشد.');
            }
            if ($application['role'] !== 'employer' || $application['account_status'] !== 'pending') {
                throw new HttpException(409, 'application_account_mismatch', 'وضعیت حساب با درخواست کارفرما سازگار نیست.');
            }
            if ($application['status'] !== 'pending') {
                throw new HttpException(409, 'application_already_reviewed', 'این درخواست قبلاً بررسی شده است.');
            }

            $accountStatus = $decision === 'approved' ? 'active' : 'rejected';

            $this->database->prepare(
                'UPDATE employer_applications
                 SET status = :status, review_note = :note,
                     reviewed_by = :admin_id, reviewed_at = UTC_TIMESTAMP()
                 WHERE id = :id AND status = \'pending\''
            )->execute([
                'status' => $decision,
                'note' => $note,
                'admin_id' => $adminId,
                'id' => $applicationId,
            ]);

            $this->database->prepare(
                'UPDATE users SET status = :status WHERE id = :user_id AND status = \'pending\''
            )->execute([
                'status' => $accountStatus,
                'user_id' => (int) $application['user_id'],
            ]);

            $this->database->prepare(
                'INSERT INTO admin_audit_logs (admin_id, action, target_type, target_id, details)
                 VALUES (:admin_id, :action, \'employer_application\', :target_id, :details)'
            )->execute([
                'admin_id' => $adminId,
                'action' => 'employer_application_' . $decision,
                'target_id' => $applicationId,
                'details' => json_encode([
                    'user_id' => (int) $application['user_id'],
                    'account_status' => $accountStatus,
                ], JSON_THROW_ON_ERROR),
            ]);

            $this->database->prepare(
                'INSERT INTO notifications (user_id, type, title, body, resource_type, resource_id)
                 VALUES (:user_id, :type, :title, :body, \'employer_application\', :resource_id)'
            )->execute([
                'user_id' => (int) $application['user_id'],
                'type' => 'employer_application_' . $decision,
                'title' => $decision === 'approved' ? 'درخواست کارفرمایی تأیید شد' : 'درخواست کارفرمایی رد شد',
                'body' => $decision === 'approved'
                    ? 'حساب کارفرمایی شما فعال شد و اکنون می‌توانید وارد شوید.'
                    : 'درخواست کارفرمایی شما تأیید نشد. در صورت نیاز با مدیریت ارتباط بگیرید.',
                'resource_id' => $applicationId,
            ]);

            $this->database->commit();

            return [
                'application_id' => $applicationId,
                'user_id' => (int) $application['user_id'],
                'application_status' => $decision,
                'account_status' => $accountStatus,
            ];
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }
}
