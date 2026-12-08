<?php

declare(strict_types=1);

namespace App\Core;

final class Csrf
{
    public static function token(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new \RuntimeException('Session must be started before generating a CSRF token.');
        }

        if (!isset($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['_csrf_token'];
    }

    public static function verify(Request $request): void
    {
        $provided = $request->header('x-csrf-token');
        $known = $_SESSION['_csrf_token'] ?? null;

        if (!is_string($provided) || !is_string($known) || !hash_equals($known, $provided)) {
            throw new HttpException(419, 'csrf_mismatch', 'درخواست منقضی شده است؛ صفحه را تازه‌سازی کنید.');
        }
    }
}
