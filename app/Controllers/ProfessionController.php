<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Response;
use PDO;

final class ProfessionController
{
    public function __construct(private readonly PDO $database)
    {
    }

    public function index(): Response
    {
        $statement = $this->database->query(
            'SELECT id, slug, title_fa, title_en
             FROM professions
             WHERE is_active = 1
             ORDER BY sort_order ASC, id ASC'
        );

        return Response::json([
            'data' => [
                'professions' => $statement->fetchAll(),
                'max_per_editor' => 4,
            ],
        ]);
    }
}
