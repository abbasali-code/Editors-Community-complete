<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/autoload.php';

use App\Core\Database;
use App\Core\Env;
use App\Core\HttpException;
use App\Core\Request;
use App\Services\AuthService;
use App\Services\OfferService;
use App\Services\OrderService;
use ReflectionClass;

Env::load(dirname(__DIR__) . '/.env');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$databaseConfig = require dirname(__DIR__) . '/config/database.php';
$database = Database::connection($databaseConfig);

$failures = [];
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

/**
 * @param callable(): mixed $callback
 */
$expectHttp = static function (callable $callback, int $expectedStatus, string $message) use ($assert): void {
    try {
        $callback();
        $assert(false, $message . ' (no exception was thrown)');
    } catch (HttpException $exception) {
        $assert($exception->status === $expectedStatus, $message . ' (unexpected HTTP status)');
    }
};

$unique = bin2hex(random_bytes(6));
$password = 'Test-Only-Password-2026!';

$professionQuery = $database->prepare(
    'SELECT id FROM professions WHERE slug = :slug AND is_active = 1 LIMIT 1'
);
$professionQuery->execute(['slug' => 'thumbnail']);
$thumbnailId = (int) $professionQuery->fetchColumn();
$professionQuery->execute(['slug' => 'ui-ux']);
$uiUxId = (int) $professionQuery->fetchColumn();

$assert($thumbnailId > 0 && $uiUxId > 0, 'Seeded professions must exist.');

$auth = new AuthService($database);

$editorOne = $auth->register([
    'username' => 'it_' . $unique . '_ed1',
    'display_name' => 'Integration Editor One',
    'password' => $password,
    'password_confirmation' => $password,
    'role' => 'editor',
    'professions' => [$thumbnailId],
]);

$editorTwo = $auth->register([
    'username' => 'it_' . $unique . '_ed2',
    'display_name' => 'Integration Editor Two',
    'password' => $password,
    'password_confirmation' => $password,
    'role' => 'editor',
    'professions' => [$thumbnailId],
]);

$unrelatedEditor = $auth->register([
    'username' => 'it_' . $unique . '_ed3',
    'display_name' => 'Integration Editor Three',
    'password' => $password,
    'password_confirmation' => $password,
    'role' => 'editor',
    'professions' => [$uiUxId],
]);

$employer = $auth->register([
    'username' => 'it_' . $unique . '_employer',
    'display_name' => 'Integration Employer',
    'password' => $password,
    'password_confirmation' => $password,
    'role' => 'employer',
    'full_name' => 'Integration Test Employer',
    'city' => 'Test City',
    'contact_channel' => 'email',
    'contact_value' => 'integration-' . $unique . '@example.invalid',
    'description' => 'Integration test account; no real contact details.',
]);

$assert($employer['status'] === 'pending', 'Employer account must remain pending until admin approval.');

$expectHttp(
    static fn () => $auth->login([
        'identifier' => $employer['username'],
        'password' => $password,
    ], '127.0.0.1'),
    403,
    'Pending employer accounts must not be able to sign in.'
);

// Simulate the approval result directly because the admin review module is not implemented yet.
$database->prepare('UPDATE users SET status = \'active\' WHERE id = :id')
    ->execute(['id' => $employer['id']]);
$database->prepare(
    'UPDATE employer_applications SET status = \'approved\' WHERE user_id = :user_id AND status = \'pending\''
)->execute(['user_id' => $employer['id']]);

$loggedInEmployer = $auth->login([
    'identifier' => $employer['username'],
    'password' => $password,
], '127.0.0.1');
$assert($loggedInEmployer['id'] === $employer['id'], 'Approved employer must be able to sign in.');
$assert(($_SESSION['_csrf_token'] ?? null) === null, 'CSRF token must be rotated after successful login.');

$request = new Request('POST', '/test', [], ['x-csrf-token' => 'test'], '{}');
$assert($request->json() === [], 'JSON object body must decode to an associative array.');

$orderService = new OrderService($database);
$offerService = new OfferService($database);

$invalidBudgetInput = [
    'title' => 'Invalid budget order',
    'description' => 'This order is expected to fail due to budget ordering.',
    'budget_min' => '9999999999999.99',
    'budget_max' => '9999999999999.98',
    'profession_ids' => [$thumbnailId],
];
$expectHttp(
    static fn () => $orderService->create($employer['id'], $invalidBudgetInput),
    422,
    'Budget ordering must be checked using exact decimal comparison.'
);

$order = $orderService->create($employer['id'], [
    'title' => 'Integration test thumbnail order',
    'description' => 'A sample order used by the automated integration test.',
    'budget_min' => '1000.00',
    'budget_max' => '5000.00',
    'duration_days' => 20,
    'profession_ids' => [$thumbnailId],
]);

$assert($order['status'] === 'open', 'Created order must be open.');

$matchingOrders = $orderService->openForEditor($editorOne['id']);
$unrelatedOrders = $orderService->openForEditor($unrelatedEditor['id']);
$assert(count($matchingOrders) === 1, 'Matching editor must see the order.');
$assert(count($unrelatedOrders) === 0, 'Unrelated editor must not see the order.');

$offerOne = $offerService->create($editorOne['id'], [
    'order_id' => $order['id'],
    'price' => '2500.00',
    'duration_days' => 10,
    'message' => 'I can complete this project.',
]);

$offerTwo = $offerService->create($editorTwo['id'], [
    'order_id' => $order['id'],
    'price' => '3000.00',
    'duration_days' => 12,
    'message' => 'I can also complete this project.',
]);

$expectHttp(
    static fn () => $offerService->create($unrelatedEditor['id'], [
        'order_id' => $order['id'],
        'price' => '2800.00',
        'duration_days' => 11,
    ]),
    403,
    'Editors without a matching profession must not submit offers.'
);

$expectHttp(
    static fn () => $offerService->create($editorOne['id'], [
        'order_id' => $order['id'],
        'price' => '2600.00',
        'duration_days' => 9,
    ]),
    409,
    'Duplicate offers by the same editor must return HTTP 409.'
);

$offersForEmployer = $offerService->forOrder($employer['id'], $order['id']);
$assert(count($offersForEmployer) === 2, 'Employer should see both submitted offers.');

$project = $offerService->accept($employer['id'], $offerOne['id']);
$assert($project['status'] === 'assigned', 'Accepted offer must create an assigned project.');

$projectRow = $database->prepare(
    'SELECT status, editor_id, employer_id FROM projects WHERE id = :id'
);
$projectRow->execute(['id' => $project['project_id']]);
$projectData = $projectRow->fetch();
$assert(is_array($projectData) && $projectData['status'] === 'assigned', 'Project must be persisted as assigned.');
$assert((int) $projectData['editor_id'] === $editorOne['id'], 'Project must belong to the selected editor.');

$orderStatus = $database->prepare('SELECT status FROM orders WHERE id = :id');
$orderStatus->execute(['id' => $order['id']]);
$assert($orderStatus->fetchColumn() === 'assigned', 'Order must transition to assigned after offer acceptance.');

$offerStatuses = $database->prepare(
    'SELECT id, status FROM offers WHERE order_id = :order_id ORDER BY id ASC'
);
$offerStatuses->execute(['order_id' => $order['id']]);
$statusRows = $offerStatuses->fetchAll();
$statuses = [];
foreach ($statusRows as $statusRow) {
    $statuses[(int) $statusRow['id']] = $statusRow['status'];
}
$assert(($statuses[$offerOne['id']] ?? null) === 'accepted', 'Selected offer must be accepted.');
$assert(($statuses[$offerTwo['id']] ?? null) === 'rejected', 'Other pending offer must be rejected.');

$expectHttp(
    static fn () => $offerService->accept($employer['id'], $offerTwo['id']),
    409,
    'A second offer must not be accepted after the order is assigned.'
);

$conversationQuery = $database->prepare(
    'SELECT id FROM conversations WHERE project_id = :project_id'
);
$conversationQuery->execute(['project_id' => $project['project_id']]);
$conversationId = (int) $conversationQuery->fetchColumn();
$assert($conversationId > 0, 'Project conversation must be created.');

$participantQuery = $database->prepare(
    'SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = :conversation_id'
);
$participantQuery->execute(['conversation_id' => $conversationId]);
$assert((int) $participantQuery->fetchColumn() === 2, 'Project conversation must have both participants.');

$notificationQuery = $database->prepare(
    'SELECT COUNT(*) FROM notifications WHERE resource_type = \'project\' AND resource_id = :project_id'
);
$notificationQuery->execute(['project_id' => $project['project_id']]);
$assert((int) $notificationQuery->fetchColumn() >= 1, 'Editor must receive a project assignment notification.');

$analyticsQuery = $database->prepare(
    'SELECT COUNT(*) FROM analytics_events WHERE actor_id = :actor_id AND event_name = \'order_created\''
);
$analyticsQuery->execute(['actor_id' => $employer['id']]);
$assert((int) $analyticsQuery->fetchColumn() >= 1, 'Order creation must produce an allowlisted analytics event.');

// Exercise exact decimal comparison at the upper supported precision.
$orderReflection = new ReflectionClass(OrderService::class);
$orderWithoutConstructor = $orderReflection->newInstanceWithoutConstructor();
$compareMethod = $orderReflection->getMethod('compareMoney');
$comparison = $compareMethod->invoke($orderWithoutConstructor, '9999999999999.99', '9999999999999.98');
$assert(is_int($comparison) && $comparison > 0, 'Money comparison must preserve cent precision at maximum magnitude.');

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Database integration tests passed." . PHP_EOL);
