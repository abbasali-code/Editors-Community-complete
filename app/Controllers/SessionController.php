<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Core\SessionManager;

final class SessionController
{
    public function show(Request $request): Response
    {
        return Response::json([
            'data' => [
                'authenticated' => isset($_SESSION['user_id']),
                'csrf_token' => Csrf::token(),
            ],
        ]);
    }

    public function destroy(Request $request): Response
    {
        SessionManager::destroy();

        return Response::json([
            'data' => ['logged_out' => true],
        ]);
    }
}
