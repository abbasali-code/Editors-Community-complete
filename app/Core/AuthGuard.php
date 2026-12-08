<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

final class AuthGuard
{
    /**
     * @return array{id:int,username:string,display_name:string,role:string}
     */
    public static function requireUser(PDO $database): array
    {
        $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);

        if ($userId === false || $userId < 1) {
            throw new HttpException(401, 'authentication_required', 'برای ادامه باید وارد حساب خود شوید.');
        }

        $statement = $database->prepare(
            'SELECT id, username, display_name, role, status
             FROM users
             WHERE id = :id AND deleted_at IS NULL
             LIMIT 1'
        );
        $statement->execute(['id' => $userId]);
        $user = $statement->fetch();

        if (!is_array($user) || $user['status'] !== 'active') {
            unset($_SESSION['user_id']);
            throw new HttpException(401, 'session_invalid', 'نشست شما معتبر نیست؛ دوباره وارد شوید.');
        }

        return [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'display_name' => (string) $user['display_name'],
            'role' => (string) $user['role'],
        ];
    }

    /**
     * @return array{id:int,username:string,display_name:string,role:string}
     */
    public static function requireRole(PDO $database, string $requiredRole): array
    {
        $user = self::requireUser($database);

        if ($user['role'] !== $requiredRole) {
            throw new HttpException(403, 'role_forbidden', 'دسترسی لازم برای این عملیات را ندارید.');
        }

        return $user;
    }

    /**
     * @return array{id:int,username:string,display_name:string,role:string}
     */
    public static function requireAdmin(PDO $database): array
    {
        return self::requireRole($database, 'admin');
    }
}
