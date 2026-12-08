<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\AuthService;

final class AuthController
{
    public function __construct(private readonly AuthService $authService)
    {
    }

    public function register(Request $request): Response
    {
        $user = $this->authService->register($request->json());

        return Response::json([
            'data' => [
                'user' => $user,
                'message' => $user['role'] === 'employer'
                    ? 'درخواست کارفرمایی ثبت شد و پس از بررسی مدیر فعال می‌شود.'
                    : 'حساب ادیتور با موفقیت ایجاد شد.',
            ],
        ], 201);
    }

    public function login(Request $request): Response
    {
        $user = $this->authService->login(
            $request->json(),
            (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown')
        );

        return Response::json([
            'data' => [
                'user' => $user,
            ],
        ]);
    }
}
