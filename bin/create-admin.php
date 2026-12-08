<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Env;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/autoload.php';
Env::load(dirname(__DIR__) . '/.env');

function prompt(string $label): string
{
    fwrite(STDOUT, $label);
    $value = fgets(STDIN);

    return $value === false ? '' : trim($value);
}

function promptSecret(): string
{
    $isInteractive = function_exists('stream_isatty') && stream_isatty(STDIN);

    if ($isInteractive && DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec')) {
        fwrite(STDOUT, 'Admin password (hidden): ');
        shell_exec('stty -echo');
        try {
            $value = fgets(STDIN);
        } finally {
            shell_exec('stty echo');
            fwrite(STDOUT, PHP_EOL);
        }

        return $value === false ? '' : rtrim($value, "\r\n");
    }

    $environmentPassword = getenv('EC_ADMIN_PASSWORD');
    if ($environmentPassword !== false && $environmentPassword !== '') {
        return (string) $environmentPassword;
    }

    throw new RuntimeException(
        'A secure interactive terminal is required. Run this command from SSH, or provide EC_ADMIN_PASSWORD through a protected process environment.'
    );
}

try {
    $username = strtolower(prompt('Admin username: '));
    $displayName = prompt('Admin display name: ');

    if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) {
        throw new RuntimeException('Username must be 3-40 characters using lowercase letters, digits, dot, underscore or hyphen.');
    }
    if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 100) {
        throw new RuntimeException('Display name must be between 2 and 100 characters.');
    }

    $password = promptSecret();
    if (mb_strlen($password) < 16 || strlen($password) > 72) {
        throw new RuntimeException('Admin password must be at least 16 characters and no more than 72 bytes.');
    }

    $databaseConfig = require dirname(__DIR__) . '/config/database.php';
    $database = Database::connection($databaseConfig);

    $adminCount = (int) $database
        ->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND deleted_at IS NULL")
        ->fetchColumn();

    if ($adminCount > 0) {
        throw new RuntimeException(
            'An active administrator already exists. This script only creates the first administrator; manage additional admins through a future protected admin workflow.'
        );
    }

    $statement = $database->prepare(
        'INSERT INTO users (username, display_name, password_hash, role, status)
         VALUES (:username, :display_name, :password_hash, \'admin\', \'active\')'
    );
    $statement->execute([
        'username' => $username,
        'display_name' => $displayName,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    ]);

    fwrite(STDOUT, 'First administrator created successfully. User ID: ' . $database->lastInsertId() . PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Admin bootstrap failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
