<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

final class AuthGuard
{
    /**
     * Returns the current active administrator. Role is always loaded from the database.
     *
     * @return array{id:int,username:string,display_name:string,role:string}
     */
    public static function requireAdmin(PDO $database): array
    {
        $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);

        if ($userId === false || $userId < 1) {
            throw new HttpException(401, 'authentication_required', 'برای دسترسی به این بخش باید وارد حساب مدیر شوید.');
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

        if ($user['role'] !== 'admin') {
            throw new HttpException(403, 'admin_required', 'دسترسی به این بخش مجاز نیست.');
        }

        return [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'display_name' => (string) $user['display_name'],
            'role' => (string) $user['role'],
        ];
    }
}
