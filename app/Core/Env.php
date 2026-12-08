<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class Env
{
    public static function load(string $filePath): void
    {
        if (!is_file($filePath)) {
            return;
        }

        $values = parse_ini_file($filePath, false, INI_SCANNER_RAW);
        if (!is_array($values)) {
            throw new RuntimeException('Unable to parse environment file.');
        }

        foreach ($values as $key => $value) {
            if (!is_string($key) || getenv($key) !== false || $value === null) {
                continue;
            }

            $normalized = trim((string) $value);
            putenv($key . '=' . $normalized);
            $_ENV[$key] = $normalized;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);

        return $value === false ? $default : (string) $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);

        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
