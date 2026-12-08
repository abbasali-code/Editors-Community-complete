<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuthGuard;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\AnalyticsService;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class AnalyticsController
{
    private AnalyticsService $analytics;

    public function __construct(private readonly PDO $database)
    {
        $this->analytics = new AnalyticsService($database);
    }

    public function overview(Request $request): Response
    {
        AuthGuard::requireAdmin($this->database);

        $query = $request->query();
        $timezone = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $timezone);

        $from = $this->parseDate($query['from'] ?? null)
            ?? $now->modify('-29 days')->setTime(0, 0);
        $toDate = $this->parseDate($query['to'] ?? null)
            ?? $now->setTime(0, 0);

        // The user-supplied "to" date is inclusive; SQL receives the next midnight as exclusive bound.
        $to = $toDate->modify('+1 day');

        if ($from >= $to || $from->diff($to)->days > 366) {
            return Response::json([
                'error' => [
                    'code' => 'invalid_date_range',
                    'message' => 'بازهٔ گزارش باید معتبر و حداکثر یک سال باشد.',
                    'fields' => (object) [],
                ],
            ], 422);
        }

        return Response::json([
            'data' => $this->analytics->overview($from, $to),
        ]);
    }

    private function parseDate(mixed $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new HttpException(422, 'invalid_date', 'تاریخ باید با قالب YYYY-MM-DD ارسال شود.');
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();

        if (
            !$date instanceof DateTimeImmutable
            || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $value
        ) {
            throw new HttpException(422, 'invalid_date', 'تاریخ واردشده معتبر نیست.');
        }

        return $date;
    }

    /**
     * @param array{from:string,to:string} $bindings
     */
    private function countConvertedOrders(array $bindings): int
    {
        $statement = $this->database->prepare(
            'SELECT COUNT(*)
             FROM projects AS p
             INNER JOIN orders AS o ON o.id = p.order_id
             WHERE o.created_at >= :from AND o.created_at < :to'
        );
        $statement->execute($bindings);

        return (int) $statement->fetchColumn();
    }
}
