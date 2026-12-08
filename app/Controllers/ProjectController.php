<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuthGuard;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\ProjectService;
use PDO;

final class ProjectController
{
    private ProjectService $projects;

    public function __construct(private readonly PDO $database)
    {
        $this->projects = new ProjectService($database);
    }

    public function mine(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);

        return Response::json([
            'data' => ['projects' => $this->projects->mine($user['id'])],
        ]);
    }

    public function start(Request $request): Response
    {
        $editor = AuthGuard::requireRole($this->database, 'editor');
        $projectId = $this->projectId($request->json()['project_id'] ?? null);
        $this->projects->start($editor['id'], $projectId);

        return Response::json(['data' => ['started' => true]]);
    }

    public function deliver(Request $request): Response
    {
        $editor = AuthGuard::requireRole($this->database, 'editor');
        $input = $request->json();
        $projectId = $this->projectId($input['project_id'] ?? null);
        $mediaId = $this->projectId($input['media_file_id'] ?? null);
        $note = $input['note'] ?? null;

        if ($note !== null && !is_string($note)) {
            throw new HttpException(422, 'validation_error', 'توضیحات تحویل معتبر نیست.');
        }

        $delivery = $this->projects->submitDelivery($editor['id'], $projectId, $mediaId, $note);

        return Response::json(['data' => ['delivery' => $delivery]], 201);
    }

    public function complete(Request $request): Response
    {
        $employer = AuthGuard::requireRole($this->database, 'employer');
        $projectId = $this->projectId($request->json()['project_id'] ?? null);
        $this->projects->complete($employer['id'], $projectId);

        return Response::json(['data' => ['completed' => true]]);
    }

    public function dispute(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);
        $input = $request->json();
        $projectId = $this->projectId($input['project_id'] ?? null);
        $reason = $input['reason'] ?? null;

        if ($reason !== null && !is_string($reason)) {
            throw new HttpException(422, 'validation_error', 'توضیح اختلاف معتبر نیست.');
        }

        $this->projects->dispute($user['id'], $projectId, $reason);

        return Response::json(['data' => ['disputed' => true]]);
    }

    private function projectId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ پروژه یا فایل معتبر نیست.');
        }

        return (int) $id;
    }
}
