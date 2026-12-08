<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/autoload.php';

use App\Core\AuthGuard;
use App\Core\Database;
use App\Core\Env;
use App\Core\HttpException;
use App\Core\Request;
use App\Services\AdminService;
use App\Services\AuthService;
use App\Services\ChatService;
use App\Services\OfferService;
use App\Services\OrderService;
use App\Services\NotificationService;
use App\Services\PortfolioService;
use App\Services\ProfileService;
use App\Services\LeaderboardService;
use App\Services\PaymentService;
use App\Services\ProjectService;
use App\Services\MediaService;
use App\Storage\LocalPrivateStorage;
use App\Support\Decimal;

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

$profiles = new ProfileService($database);
$initialEditorProfile = $profiles->show($editorOne['id']);
$assert($initialEditorProfile['user']['role'] === 'editor', 'Profile service must return the current editor account.');

$updatedEditorProfile = $profiles->update($editorOne['id'], [
    'display_name' => 'Updated Integration Editor',
    'bio' => 'A test profile biography.',
    'city' => 'Natanz',
    'is_available' => false,
]);
$assert($updatedEditorProfile['user']['display_name'] === 'Updated Integration Editor', 'Editor must be able to update their own display name.');
$assert($updatedEditorProfile['profile']['is_available'] === 0, 'Editor availability should be updated.');
$assert($updatedEditorProfile['profile']['city'] === 'Natanz', 'Editor city should be updated.');

$professionRows = $database->query(
    'SELECT id FROM professions WHERE is_active = 1 ORDER BY id ASC LIMIT 5'
)->fetchAll(PDO::FETCH_COLUMN);
$professionRows = array_map('intval', $professionRows);
$assert(count($professionRows) === 5, 'At least five active professions must be seeded.');

$selectedProfessions = $profiles->updateProfessions($editorOne['id'], [$thumbnailId, $uiUxId]);
$assert(count($selectedProfessions) === 2, 'Editor can save up to four selected professions.');

$expectHttp(
    static fn () => $profiles->updateProfessions($editorOne['id'], $professionRows),
    422,
    'Editor profession selection must reject more than four professions.'
);

$leaderboards = new LeaderboardService($database);
$thumbnailLeaderboard = $leaderboards->topEditors('thumbnail');
$assert(count($thumbnailLeaderboard['editors']) >= 2, 'Profession leaderboard must include matching active editors.');
$assert(count($thumbnailLeaderboard['editors']) <= 10, 'Profession leaderboard must be limited to ten editors.');

$expectHttp(
    static fn () => $leaderboards->topEditors('non-existent-profession'),
    404,
    'Leaderboard must reject unknown profession slugs.'
);

$assert($employer['status'] === 'pending', 'Employer account must remain pending until admin approval.');

$expectHttp(
    static fn () => $auth->login([
        'identifier' => $employer['username'],
        'password' => $password,
    ], '127.0.0.1'),
    403,
    'Pending employer accounts must not be able to sign in.'
);

$adminStatement = $database->prepare(
    'INSERT INTO users (username, display_name, password_hash, role, status)
     VALUES (:username, :display_name, :password_hash, \'admin\', \'active\')'
);
$adminStatement->execute([
    'username' => 'it_' . $unique . '_admin',
    'display_name' => 'Integration Admin',
    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
]);
$adminId = (int) $database->lastInsertId();

$applicationQuery = $database->prepare(
    'SELECT id FROM employer_applications WHERE user_id = :user_id AND status = \'pending\' LIMIT 1'
);
$applicationQuery->execute(['user_id' => $employer['id']]);
$applicationId = (int) $applicationQuery->fetchColumn();
$assert($applicationId > 0, 'Employer registration must create a pending application.');

$_SESSION['user_id'] = $adminId;
$admin = AuthGuard::requireAdmin($database);
$assert($admin['id'] === $adminId, 'Database-backed role guard must identify the active admin.');

$adminService = new AdminService($database);
$pendingApplications = $adminService->employerApplications('pending');
$assert(count($pendingApplications) >= 1, 'Admin must be able to list pending employer applications.');

$review = $adminService->reviewEmployerApplication($adminId, $applicationId, 'approved', 'Approved by integration test.');
$assert($review['account_status'] === 'active', 'Approved employer application must activate the account.');

$expectHttp(
    static fn () => $adminService->reviewEmployerApplication($adminId, $applicationId, 'approved'),
    409,
    'Employer application must not be reviewed twice.'
);

$loggedInEmployer = $auth->login([
    'identifier' => $employer['username'],
    'password' => $password,
], '127.0.0.1');
$assert($loggedInEmployer['id'] === $employer['id'], 'Approved employer must be able to sign in.');
$assert(($_SESSION['_csrf_token'] ?? null) === null, 'CSRF token must be rotated after successful login.');

$notifications = new NotificationService($database);
$employerInbox = $notifications->listForUser($employer['id']);
$assert($employerInbox['unread_count'] >= 1, 'Approved employer must receive an application decision notification.');
if ($employerInbox['items'] !== []) {
    $notifications->markRead($employer['id'], (int) $employerInbox['items'][0]['id']);
}
$expectHttp(
    static fn () => $notifications->markRead($unrelatedEditor['id'], (int) $employerInbox['items'][0]['id']),
    404,
    'A user must not mark another user notification as read.'
);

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

$cancelOrder = $orderService->create($employer['id'], [
    'title' => 'Integration test cancellable order',
    'description' => 'A sample order used to verify safe employer cancellation.',
    'budget_min' => '1000.00',
    'profession_ids' => [$thumbnailId],
]);
$orderService->cancel($employer['id'], $cancelOrder['id']);
$cancelledOrderQuery = $database->prepare('SELECT status FROM orders WHERE id = :id');
$cancelledOrderQuery->execute(['id' => $cancelOrder['id']]);
$assert($cancelledOrderQuery->fetchColumn() === 'cancelled', 'Employer cancellation must keep an auditable cancelled order.');
$expectHttp(
    static fn () => $orderService->cancel($employer['id'], $cancelOrder['id']),
    409,
    'An already cancelled order must not be cancelled twice.'
);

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
$employerConversations = (new ChatService($database))->conversationsFor($employer['id']);
$assert(
    count($employerConversations) === 1
        && $employerConversations[0]['other_party_name'] === 'Updated Integration Editor',
    'Conversation list must include the other participant display name.'
);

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

// Prepare an isolated private filesystem for real download authorization tests.
$testStorageRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ec-private-media-' . $unique;
$storage = new LocalPrivateStorage($testStorageRoot);
$mediaService = new MediaService($database, [
    'private_path' => $testStorageRoot,
    'max_upload_bytes' => 10485760,
]);

$createPrivateMedia = static function (int $ownerId, string $suffix, string $purpose = 'general') use ($database, $storage, $testStorageRoot): int {
    $datePath = gmdate('Y/m/d');
    $extension = $purpose === 'portfolio' ? 'png' : 'pdf';
    $mimeType = $purpose === 'portfolio' ? 'image/png' : 'application/pdf';
    $fileContent = $purpose === 'portfolio'
        ? base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/lJ8AAAAASUVORK5CYII=', true)
        : "%PDF-1.4\n% Integration test private file\n%%EOF\n";

    if (!is_string($fileContent)) {
        throw new RuntimeException('Unable to build integration-test fixture file.');
    }

    $objectKey = $datePath . '/' . bin2hex(random_bytes(24)) . '.' . $extension;
    $directory = $testStorageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $datePath);

    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create integration-test storage directory.');
    }

    $path = $storage->pathForKey($objectKey);
    if (file_put_contents($path, $fileContent) === false) {
        throw new RuntimeException('Unable to create integration-test private file.');
    }

    $statement = $database->prepare(
        'INSERT INTO media_files
         (owner_id, storage_disk, object_key, original_name, mime_type, extension,
          size_bytes, visibility, purpose, scan_status)
         VALUES (:owner_id, \'local_private\', :object_key, :original_name,
                 :mime_type, :extension, :size_bytes, \'private\', :purpose, \'clean\')'
    );
    $statement->execute([
        'owner_id' => $ownerId,
        'object_key' => $objectKey,
        'original_name' => $suffix . '.pdf',
        'mime_type' => $mimeType,
        'extension' => $extension,
        'size_bytes' => strlen($fileContent),
        'purpose' => $purpose,
    ]);

    return (int) $database->lastInsertId();
};

$chat = new ChatService($database);
$chatAttachmentId = $createPrivateMedia($employer['id'], 'chat-attachment', 'chat');
$employerChatMedia = $mediaService->mine($employer['id'], 'chat');
$editorChatMedia = $mediaService->mine($editorOne['id'], 'chat');
$assert(count($employerChatMedia) === 1, 'User media listing must return only the selected owner and purpose.');
$assert(count($editorChatMedia) === 0, 'User media listing must not expose another account private media.');
$sentMessage = $chat->sendText($employer['id'], $conversationId, 'Integration test message.');
$sentAttachmentMessage = $chat->sendText($employer['id'], $conversationId, '', [$chatAttachmentId]);
$assert($sentMessage['id'] > 0, 'Conversation participant must be able to send a text message.');
$assert($sentAttachmentMessage['id'] > 0, 'Conversation participant must be able to send an attachment-only message.');

$editorMessages = $chat->messages($editorOne['id'], $conversationId);
$assert(count($editorMessages) === 2, 'Other conversation participant must be able to read both messages.');
$assert(count($editorMessages[1]['attachments'] ?? []) === 1, 'Chat message should expose its attachment metadata.');
$expectHttp(
    static fn () => $chat->messages($unrelatedEditor['id'], $conversationId),
    403,
    'Non-participants must not read conversation messages.'
);
$expectHttp(
    static fn () => $mediaService->getDownload($unrelatedEditor['id'], $chatAttachmentId),
    403,
    'Non-participants must not download chat attachments.'
);
$chatDownload = $mediaService->getDownload($editorOne['id'], $chatAttachmentId);
$assert(is_file($chatDownload['path']), 'Conversation participant must be able to download chat attachment.');
$chat->markRead($editorOne['id'], $conversationId);

$deliveryMediaId = $createPrivateMedia($editorOne['id'], 'delivery', 'delivery');
$receiptOneMediaId = $createPrivateMedia($employer['id'], 'receipt-one', 'payment_receipt');
$receiptTwoMediaId = $createPrivateMedia($employer['id'], 'receipt-two', 'payment_receipt');
$pendingMediaId = $createPrivateMedia($employer['id'], 'pending-file');
$portfolioMediaOne = $createPrivateMedia($editorOne['id'], 'portfolio-one', 'portfolio');
$portfolioMediaTwo = $createPrivateMedia($editorOne['id'], 'portfolio-two', 'portfolio');
$portfolioMediaThree = $createPrivateMedia($editorOne['id'], 'portfolio-three', 'portfolio');

$portfolioService = new PortfolioService($database);
$portfolioItemOne = $portfolioService->create($editorOne['id'], [
    'title' => 'Integration portfolio item one',
    'description' => 'Public sample work for automated integration tests.',
    'visibility' => 'public',
    'media_file_ids' => [$portfolioMediaOne],
]);
$portfolioItemTwo = $portfolioService->create($editorOne['id'], [
    'title' => 'Integration portfolio item two',
    'description' => 'Second public sample work for academy eligibility.',
    'visibility' => 'public',
    'media_file_ids' => [$portfolioMediaTwo],
]);
$portfolioItemThree = $portfolioService->create($editorOne['id'], [
    'title' => 'Integration portfolio item three',
    'description' => 'Third public sample work for academy eligibility.',
    'visibility' => 'public',
    'media_file_ids' => [$portfolioMediaThree],
]);
$assert($portfolioItemOne['visibility'] === 'public', 'Public portfolio item must be created.');
$publicPortfolio = $portfolioService->publicForEditor($editorOne['id']);
$assert(count($publicPortfolio) === 3, 'Public portfolio list must include only published items.');
$assert($publicPortfolio[0]['media'][0]['visibility'] === 'public', 'Published portfolio media must become public.');

$publicPortfolioImage = $mediaService->getPublicImage($portfolioMediaOne);
$assert(is_file($publicPortfolioImage['path']), 'Public portfolio image endpoint must resolve a public image.');

$expectHttp(
    static fn () => $mediaService->getPublicImage($chatAttachmentId),
    404,
    'Chat attachments must never be exposed through the public portfolio image endpoint.'
);

$expectHttp(
    static fn () => $portfolioService->create($editorOne['id'], [
        'title' => 'Invalid reused private media',
        'visibility' => 'public',
        'media_file_ids' => [$chatAttachmentId],
    ]),
    422,
    'Chat media must not be reused as public portfolio content.'
);

$database->prepare('UPDATE media_files SET scan_status = \'pending\' WHERE id = :id')
    ->execute(['id' => $pendingMediaId]);

$expectHttp(
    static fn () => $mediaService->getDownload($employer['id'], $pendingMediaId),
    423,
    'Unreviewed uploads must remain quarantined.'
);
$adminPendingDownload = $mediaService->getDownload($adminId, $pendingMediaId);
$assert(is_file($adminPendingDownload['path']), 'Administrator must be able to download pending media for manual review.');

$scanReview = $mediaService->reviewScanStatus($adminId, $pendingMediaId, 'clean', 'Reviewed in integration test.');
$assert($scanReview['scan_status'] === 'clean', 'Admin file review must mark a pending file as clean.');
$assert(
    is_file($mediaService->getDownload($employer['id'], $pendingMediaId)['path']),
    'Reviewed clean files must become downloadable by their owner.'
);

$projects = new ProjectService($database);
$payments = new PaymentService($database);

$projects->start($editorOne['id'], $project['project_id']);
$delivery = $projects->submitDelivery(
    $editorOne['id'],
    $project['project_id'],
    $deliveryMediaId,
    'Final delivery from integration test.'
);
$assert($delivery['status'] === 'locked', 'New delivery must start locked.');

$editorDeliveryDownload = $mediaService->getDownload($editorOne['id'], $deliveryMediaId);
$assert(is_file($editorDeliveryDownload['path']), 'Editor must be able to retrieve their own private delivery.');
$expectHttp(
    static fn () => $mediaService->getDownload($employer['id'], $deliveryMediaId),
    403,
    'Employer must not download a locked project delivery.'
);

$expectHttp(
    static fn () => $projects->complete($employer['id'], $project['project_id']),
    409,
    'Employer must not complete a project while delivery is locked.'
);

$partialPayment = $payments->submitManualReceipt(
    $employer['id'],
    $project['project_id'],
    '1000.00',
    $receiptOneMediaId,
    'deposit'
);
$partialReview = $payments->review($adminId, $partialPayment['id'], 'approved', 'Partial receipt verified.');
$assert($partialReview['delivery_released'] === false, 'Partial approved payment must not release the final delivery.');

$deliveryStatusQuery = $database->prepare(
    'SELECT access_status FROM project_deliveries WHERE id = :delivery_id'
);
$deliveryStatusQuery->execute(['delivery_id' => $delivery['id']]);
$assert($deliveryStatusQuery->fetchColumn() === 'locked', 'Delivery must remain locked after a partial payment.');

$finalPayment = $payments->submitManualReceipt(
    $employer['id'],
    $project['project_id'],
    '1500.00',
    $receiptTwoMediaId,
    'final'
);
$finalReview = $payments->review($adminId, $finalPayment['id'], 'approved', 'Remaining amount verified.');
$assert($finalReview['delivery_released'] === true, 'Fully approved payment total must release the final delivery.');

$deliveryStatusQuery->execute(['delivery_id' => $delivery['id']]);
$assert($deliveryStatusQuery->fetchColumn() === 'released', 'Delivery must be released after full payment approval.');

$employerDeliveryDownload = $mediaService->getDownload($employer['id'], $deliveryMediaId);
$assert(is_file($employerDeliveryDownload['path']), 'Employer must be able to download delivery after full payment approval.');
$expectHttp(
    static fn () => $mediaService->getDownload($unrelatedEditor['id'], $deliveryMediaId),
    403,
    'Unrelated editor must not download another project delivery.'
);

$projects->complete($employer['id'], $project['project_id']);
$completedStatus = $database->prepare('SELECT status FROM projects WHERE id = :id');
$completedStatus->execute(['id' => $project['project_id']]);
$assert($completedStatus->fetchColumn() === 'completed', 'Employer must be able to complete a fully paid project.');

$completedCount = $database->prepare(
    'SELECT completed_projects FROM editor_profiles WHERE user_id = :editor_id'
);
$completedCount->execute(['editor_id' => $editorOne['id']]);
$assert((int) $completedCount->fetchColumn() === 1, 'Editor completed-project counter must be incremented.');

$auditCount = $database->prepare(
    'SELECT COUNT(*) FROM admin_audit_logs WHERE admin_id = :admin_id AND target_type = \'payment\''
);
$auditCount->execute(['admin_id' => $adminId]);
$assert((int) $auditCount->fetchColumn() === 2, 'Payment decisions must be recorded in admin audit logs.');

$analyticsQuery = $database->prepare(
    'SELECT COUNT(*) FROM analytics_events WHERE actor_id = :actor_id AND event_name = \'order_created\''
);
$analyticsQuery->execute(['actor_id' => $employer['id']]);
$assert((int) $analyticsQuery->fetchColumn() >= 1, 'Order creation must produce an allowlisted analytics event.');

// Exercise exact decimal comparison at the upper supported precision.
$comparison = Decimal::compare('9999999999999.99', '9999999999999.98');
$assert($comparison > 0, 'Money comparison must preserve cent precision at maximum magnitude.');

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Database integration tests passed." . PHP_EOL);
