<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Env;
use DateTimeImmutable;
use PDO;
use Throwable;

final class AnalyticsService
{
    private const EVENTS = [
        'signup_completed',
        'portfolio_item_created',
        'employer_application_submitted',
        'order_created',
        'offer_submitted',
        'offer_accepted',
        'project_completed',
        'payment_receipt_submitted',
        'academy_application_submitted',
    ];

    private const PROPERTY_KEYS = [
        'profession_slug',
        'order_status',
        'course_level',
        'payment_type',
        'source',
        'result_code',
    ];

    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * Records only allowlisted event names and low-risk aggregate dimensions.
     * Analytics failures must not break the main business operation.
     *
     * @param array<string, mixed> $properties
     */
    public function record(string $eventName, ?int $actorId = null, array $properties = []): void
    {
        if (!in_array($eventName, self::EVENTS, true)) {
            return;
        }

        $safeProperties = [];
        foreach (self::PROPERTY_KEYS as $key) {
            $value = $properties[$key] ?? null;
            if (is_string($value) && mb_strlen($value) <= 80) {
                $safeProperties[$key] = $value;
            }
        }

        $sessionHash = null;
        $secret = (string) Env::get('APP_KEY', '');
        if ($secret !== '' && session_status() === PHP_SESSION_ACTIVE && session_id() !== '') {
            $sessionHash = hash_hmac('sha256', session_id(), $secret);
        }

        try {
            $statement = $this->database->prepare(
                'INSERT INTO analytics_events (event_name, actor_id, session_key_hash, properties, occurred_at)
                 VALUES (:event_name, :actor_id, :session_key_hash, :properties, UTC_TIMESTAMP())'
            );
            $statement->execute([
                'event_name' => $eventName,
                'actor_id' => $actorId,
                'session_key_hash' => $sessionHash,
                'properties' => $safeProperties === []
                    ? null
                    : json_encode($safeProperties, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
        } catch (Throwable $exception) {
            error_log('[EditorsCommunity Analytics] ' . $exception->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $bindings = [
            'from' => $from->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'to' => $to->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];

        $eventsQuery = $this->database->prepare(
            'SELECT event_name, COUNT(*) AS total
             FROM analytics_events
             WHERE occurred_at >= :from AND occurred_at < :to
             GROUP BY event_name
             ORDER BY total DESC, event_name ASC'
        );
        $eventsQuery->execute($bindings);
        $events = array_map(
            static fn (array $row): array => [
                'event' => (string) $row['event_name'],
                'count' => (int) $row['total'],
            ],
            $eventsQuery->fetchAll()
        );

        $orders = $this->countInRange('orders', 'created_at', $bindings);
        $offers = $this->countInRange('offers', 'created_at', $bindings);
        $completedProjects = $this->countInRange('projects', 'completed_at', $bindings);
        $ordersWithProjects = $this->countConvertedOrders($bindings);
        $pendingEmployerApplications = (int) $this->database
            ->query("SELECT COUNT(*) FROM employer_applications WHERE status = 'pending'")
            ->fetchColumn();

        return [
            'range' => [
                'from_utc' => $bindings['from'],
                'to_utc_exclusive' => $bindings['to'],
            ],
            'metrics' => [
                'orders_created' => $orders,
                'offers_submitted' => $offers,
                'projects_completed' => $completedProjects,
                'orders_with_projects' => $ordersWithProjects,
                'pending_employer_applications' => $pendingEmployerApplications,
                'order_to_project_ratio_percent' => $orders > 0
                    ? round(($ordersWithProjects / $orders) * 100, 2)
                    : 0.0,
            ],
            'events' => $events,
        ];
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

    /**
     * @param array{from:string,to:string} $bindings
     */
    private function countInRange(string $table, string $column, array $bindings): int
    {
        $allowedTables = ['orders', 'offers', 'projects'];
        $allowedColumns = ['created_at', 'completed_at'];

        if (!in_array($table, $allowedTables, true) || !in_array($column, $allowedColumns, true)) {
            throw new \InvalidArgumentException('Unsupported analytics count target.');
        }

        $statement = $this->database->prepare(
            sprintf('SELECT COUNT(*) FROM %s WHERE %s >= :from AND %s < :to', $table, $column, $column)
        );
        $statement->execute($bindings);

        return (int) $statement->fetchColumn();
    }
}
