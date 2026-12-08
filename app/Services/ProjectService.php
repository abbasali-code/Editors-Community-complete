<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use PDO;

final class ProjectService
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function mine(int $userId, int $limit = 30): array
    {
        $limit = max(1, min($limit, 50));
        $statement = $this->database->prepare(
            'SELECT p.id, p.public_code, p.order_id, o.title AS order_title,
                    p.employer_id, p.editor_id, p.status, p.agreed_price,
                    p.currency, p.agreed_duration_days, p.created_at, p.delivered_at
             FROM projects AS p
             INNER JOIN orders AS o ON o.id = p.order_id
             WHERE p.employer_id = :user_id OR p.editor_id = :user_id
             ORDER BY p.updated_at DESC, p.id DESC
             LIMIT :limit'
        );
        // Native PDO prepares require unique names for repeated placeholders.
        $statement = $this->database->prepare(
            'SELECT p.id, p.public_code, p.order_id, o.title AS order_title,
                    p.employer_id, p.editor_id, p.status, p.agreed_price,
                    p.currency, p.agreed_duration_days, p.created_at, p.delivered_at
             FROM projects AS p
             INNER JOIN orders AS o ON o.id = p.order_id
             WHERE p.employer_id = :employer_id OR p.editor_id = :editor_id
             ORDER BY p.updated_at DESC, p.id DESC
             LIMIT :limit'
        );
        $statement->bindValue(':employer_id', $userId, PDO::PARAM_INT);
        $statement->bindValue(':editor_id', $userId, PDO::PARAM_INT);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    public function start(int $editorId, int $projectId): void
    {
        try {
            $this->database->beginTransaction();
            $project = $this->lockProject($projectId);

            if ((int) $project['editor_id'] !== $editorId) {
                throw new HttpException(403, 'project_forbidden', 'این پروژه متعلق به شما نیست.');
            }
            if ($project['status'] !== 'assigned') {
                throw new HttpException(409, 'invalid_project_transition', 'این پروژه در وضعیت قابل شروع نیست.');
            }

            $this->database->prepare(
                'UPDATE projects
                 SET status = \'in_progress\', started_at = UTC_TIMESTAMP()
                 WHERE id = :id AND status = \'assigned\''
            )->execute(['id' => $projectId]);

            $this->recordEvent($projectId, $editorId, 'work_started', 'assigned', 'in_progress');
            $this->notify((int) $project['employer_id'], 'project_started', 'شروع پروژه', 'ادیتور کار روی پروژه را شروع کرد.', 'project', $projectId);
            $this->database->commit();
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @return array{id:int,project_id:int,status:string}
     */
    public function submitDelivery(int $editorId, int $projectId, int $mediaFileId, ?string $note = null): array
    {
        $note = $note === null ? null : trim($note);
        if ($note !== null && mb_strlen($note) > 2000) {
            throw new HttpException(422, 'validation_error', 'توضیحات تحویل بیش از حد طولانی است.', [
                'note' => 'too_long',
            ]);
        }

        try {
            $this->database->beginTransaction();
            $project = $this->lockProject($projectId);

            if ((int) $project['editor_id'] !== $editorId) {
                throw new HttpException(403, 'project_forbidden', 'این پروژه متعلق به شما نیست.');
            }
            if ($project['status'] !== 'in_progress') {
                throw new HttpException(409, 'invalid_project_transition', 'تحویل فقط در زمان انجام پروژه ممکن است.');
            }

            $media = $this->database->prepare(
                'SELECT id FROM media_files
                 WHERE id = :media_id AND owner_id = :owner_id
                   AND visibility = \'private\'
                   AND scan_status IN (\'clean\', \'not_required\')
                   AND deleted_at IS NULL
                 LIMIT 1'
            );
            $media->execute([
                'media_id' => $mediaFileId,
                'owner_id' => $editorId,
            ]);
            if ($media->fetchColumn() === false) {
                throw new HttpException(422, 'delivery_file_unavailable', 'فایل خصوصی معتبر برای تحویل پیدا نشد.');
            }

            $insert = $this->database->prepare(
                'INSERT INTO project_deliveries (project_id, editor_id, media_file_id, note, access_status)
                 VALUES (:project_id, :editor_id, :media_file_id, :note, \'locked\')'
            );
            $insert->execute([
                'project_id' => $projectId,
                'editor_id' => $editorId,
                'media_file_id' => $mediaFileId,
                'note' => $note,
            ]);
            $deliveryId = (int) $this->database->lastInsertId();

            $this->database->prepare(
                'UPDATE projects SET status = \'delivered\', delivered_at = UTC_TIMESTAMP()
                 WHERE id = :id AND status = \'in_progress\''
            )->execute(['id' => $projectId]);

            $this->database->prepare(
                'UPDATE orders SET status = \'delivered\' WHERE id = :id'
            )->execute(['id' => (int) $project['order_id']]);

            $this->recordEvent($projectId, $editorId, 'delivery_submitted', 'in_progress', 'delivered');
            $this->notify((int) $project['employer_id'], 'delivery_submitted', 'فایل نهایی ارسال شد', 'فایل تحویل ثبت شد و پس از تأیید پرداخت قابل دریافت خواهد بود.', 'project', $projectId);

            $this->database->commit();

            return [
                'id' => $deliveryId,
                'project_id' => $projectId,
                'status' => 'locked',
            ];
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    public function complete(int $employerId, int $projectId): void
    {
        try {
            $this->database->beginTransaction();
            $project = $this->lockProject($projectId);

            if ((int) $project['employer_id'] !== $employerId) {
                throw new HttpException(403, 'project_forbidden', 'این پروژه متعلق به شما نیست.');
            }
            if ($project['status'] !== 'delivered') {
                throw new HttpException(409, 'invalid_project_transition', 'پروژه هنوز تحویل نشده است.');
            }

            $released = $this->database->prepare(
                'SELECT COUNT(*) FROM project_deliveries
                 WHERE project_id = :project_id AND access_status = \'released\''
            );
            $released->execute(['project_id' => $projectId]);
            if ((int) $released->fetchColumn() < 1) {
                throw new HttpException(409, 'delivery_locked', 'تا زمان تأیید پرداخت، دریافت خروجی و تکمیل پروژه ممکن نیست.');
            }

            $this->database->prepare(
                'UPDATE projects SET status = \'completed\', completed_at = UTC_TIMESTAMP()
                 WHERE id = :id AND status = \'delivered\''
            )->execute(['id' => $projectId]);
            $this->database->prepare(
                'UPDATE orders SET status = \'completed\' WHERE id = :id'
            )->execute(['id' => (int) $project['order_id']]);
            $this->database->prepare(
                'UPDATE editor_profiles SET completed_projects = completed_projects + 1
                 WHERE user_id = :editor_id'
            )->execute(['editor_id' => (int) $project['editor_id']]);

            $this->recordEvent($projectId, $employerId, 'project_completed', 'delivered', 'completed');
            $this->notify((int) $project['editor_id'], 'project_completed', 'پروژه تکمیل شد', 'کارفرما پروژه را تکمیل‌شده اعلام کرد.', 'project', $projectId);

            $this->database->commit();

            (new AnalyticsService($this->database))->record('project_completed', $employerId, [
                'source' => 'employer',
            ]);
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    public function dispute(int $userId, int $projectId, ?string $reason = null): void
    {
        $reason = $reason === null ? null : trim($reason);
        if ($reason !== null && mb_strlen($reason) > 1000) {
            throw new HttpException(422, 'validation_error', 'توضیح اختلاف بیش از حد طولانی است.', [
                'reason' => 'too_long',
            ]);
        }

        try {
            $this->database->beginTransaction();
            $project = $this->lockProject($projectId);

            if ($userId !== (int) $project['employer_id'] && $userId !== (int) $project['editor_id']) {
                throw new HttpException(403, 'project_forbidden', 'شما عضو این پروژه نیستید.');
            }
            if (!in_array($project['status'], ['assigned', 'in_progress', 'delivered'], true)) {
                throw new HttpException(409, 'invalid_project_transition', 'ثبت اختلاف در این وضعیت ممکن نیست.');
            }

            $this->database->prepare(
                'UPDATE projects SET status = \'disputed\' WHERE id = :id'
            )->execute(['id' => $projectId]);
            $this->database->prepare(
                'UPDATE orders SET status = \'disputed\' WHERE id = :id'
            )->execute(['id' => (int) $project['order_id']]);

            $this->recordEvent($projectId, $userId, 'dispute_opened', (string) $project['status'], 'disputed', $reason);
            $this->notify((int) $project['employer_id'], 'project_disputed', 'پروژه وارد بررسی شد', 'برای این پروژه درخواست بررسی ثبت شده است.', 'project', $projectId);
            $this->notify((int) $project['editor_id'], 'project_disputed', 'پروژه وارد بررسی شد', 'برای این پروژه درخواست بررسی ثبت شده است.', 'project', $projectId);

            $this->database->commit();
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function lockProject(int $projectId): array
    {
        $statement = $this->database->prepare(
            'SELECT id, order_id, employer_id, editor_id, status, agreed_price
             FROM projects WHERE id = :id FOR UPDATE'
        );
        $statement->execute(['id' => $projectId]);
        $project = $statement->fetch();

        if (!is_array($project)) {
            throw new HttpException(404, 'project_not_found', 'پروژه پیدا نشد.');
        }

        return $project;
    }

    private function recordEvent(
        int $projectId,
        int $actorId,
        string $eventType,
        string $fromStatus,
        string $toStatus,
        ?string $note = null
    ): void {
        $statement = $this->database->prepare(
            'INSERT INTO project_events (project_id, actor_id, event_type, from_status, to_status, note)
             VALUES (:project_id, :actor_id, :event_type, :from_status, :to_status, :note)'
        );
        $statement->execute([
            'project_id' => $projectId,
            'actor_id' => $actorId,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'note' => $note,
        ]);
    }

    private function notify(
        int $userId,
        string $type,
        string $title,
        string $body,
        string $resourceType,
        int $resourceId
    ): void {
        $statement = $this->database->prepare(
            'INSERT INTO notifications (user_id, type, title, body, resource_type, resource_id)
             VALUES (:user_id, :type, :title, :body, :resource_type, :resource_id)'
        );
        $statement->execute([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
        ]);
    }
}
