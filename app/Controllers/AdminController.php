<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuthGuard;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdminService;
use PDO;

final class AdminController
{
    private AdminService $admin;

    public function __construct(private readonly PDO $database)
    {
        $this->admin = new AdminService($database);
    }

    public function employerApplications(Request $request): Response
    {
        AuthGuard::requireAdmin($this->database);
        $query = $request->query();
        $status = $query['status'] ?? 'pending';
        if (!is_string($status)) {
            throw new HttpException(422, 'validation_error', 'وضعیت درخواست معتبر نیست.');
        }

        return Response::json([
            'data' => [
                'applications' => $this->admin->employerApplications($status),
            ],
        ]);
    }

    public function reviewEmployerApplication(Request $request): Response
    {
        $admin = AuthGuard::requireAdmin($this->database);
        $input = $request->json();

        $applicationId = filter_var($input['application_id'] ?? null, FILTER_VALIDATE_INT);
        $decision = $input['decision'] ?? null;
        $note = $input['note'] ?? null;

        if ($applicationId === false || $applicationId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ درخواست معتبر نیست.');
        }
        if (!is_string($decision)) {
            throw new HttpException(422, 'validation_error', 'نتیجهٔ بررسی معتبر نیست.');
        }
        if ($note !== null && !is_string($note)) {
            throw new HttpException(422, 'validation_error', 'توضیح بررسی معتبر نیست.');
        }

        return Response::json([
            'data' => [
                'review' => $this->admin->reviewEmployerApplication(
                    $admin['id'],
                    $applicationId,
                    $decision,
                    $note
                ),
            ],
        ]);
    }
}
