<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\LeaderboardService;
use PDO;

final class LeaderboardController
{
    private LeaderboardService $leaderboards;

    public function __construct(PDO $database)
    {
        $this->leaderboards = new LeaderboardService($database);
    }

    public function topEditors(Request $request): Response
    {
        $profession = $request->query()['profession'] ?? null;
        if (!is_string($profession)) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ تخصص الزامی است.');
        }

        return Response::json([
            'data' => $this->leaderboards->topEditors($profession),
        ]);
    }
}
