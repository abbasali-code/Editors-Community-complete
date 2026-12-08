<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuthGuard;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\ProfileService;
use PDO;

final class ProfileController
{
    private ProfileService $profiles;

    public function __construct(PDO $database)
    {
        $this->profiles = new ProfileService($database);
        $this->database = $database;
    }

    private readonly PDO $database;

    public function show(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);

        return Response::json([
            'data' => $this->profiles->show($user['id']),
        ]);
    }

    public function update(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);

        return Response::json([
            'data' => $this->profiles->update($user['id'], $request->json()),
        ]);
    }

    public function updateProfessions(Request $request): Response
    {
        $editor = AuthGuard::requireRole($this->database, 'editor');
        $professions = $request->json()['profession_ids'] ?? null;

        if (!is_array($professions)) {
            throw new HttpException(422, 'validation_error', 'فهرست تخصص‌ها معتبر نیست.');
        }

        return Response::json([
            'data' => [
                'profession_ids' => $this->profiles->updateProfessions($editor['id'], $professions),
            ],
        ]);
    }
}
