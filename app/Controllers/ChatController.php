<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuthGuard;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\ChatService;
use PDO;

final class ChatController
{
    private ChatService $chat;

    public function __construct(private readonly PDO $database)
    {
        $this->chat = new ChatService($database);
    }

    public function conversations(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);

        return Response::json([
            'data' => ['conversations' => $this->chat->conversationsFor($user['id'])],
        ]);
    }

    public function messages(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);
        $query = $request->query();
        $conversationId = filter_var($query['conversation_id'] ?? null, FILTER_VALIDATE_INT);
        $limit = filter_var($query['limit'] ?? 40, FILTER_VALIDATE_INT);
        $beforeId = isset($query['before_id']) ? filter_var($query['before_id'], FILTER_VALIDATE_INT) : null;

        if ($conversationId === false || $conversationId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ گفت‌وگو معتبر نیست.');
        }

        if ($beforeId === false || ($beforeId !== null && $beforeId < 1)) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ پیام برای صفحه‌بندی معتبر نیست.');
        }

        return Response::json([
            'data' => [
                'messages' => $this->chat->messages(
                    $user['id'],
                    $conversationId,
                    $limit === false ? 40 : $limit,
                    $beforeId
                ),
            ],
        ]);
    }

    public function send(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);
        $input = $request->json();
        $conversationId = filter_var($input['conversation_id'] ?? null, FILTER_VALIDATE_INT);
        $body = $input['body'] ?? '';
        $mediaIdsInput = $input['media_file_ids'] ?? [];

        if ($conversationId === false || $conversationId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ گفت‌وگو معتبر نیست.');
        }
        if (!is_string($body) || !is_array($mediaIdsInput)) {
            throw new HttpException(422, 'validation_error', 'متن پیام یا فهرست فایل‌های پیوست معتبر نیست.');
        }

        $mediaIds = [];
        foreach ($mediaIdsInput as $mediaIdValue) {
            $mediaId = filter_var($mediaIdValue, FILTER_VALIDATE_INT);
            if ($mediaId === false || $mediaId < 1) {
                throw new HttpException(422, 'validation_error', 'شناسهٔ یکی از فایل‌های پیوست معتبر نیست.');
            }
            $mediaIds[] = (int) $mediaId;
        }

        $message = $this->chat->sendText($user['id'], $conversationId, $body, $mediaIds);

        return Response::json(['data' => ['message' => $message]], 201);
    }

    public function markRead(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);
        $conversationId = filter_var($request->json()['conversation_id'] ?? null, FILTER_VALIDATE_INT);

        if ($conversationId === false || $conversationId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ گفت‌وگو معتبر نیست.');
        }

        $this->chat->markRead($user['id'], $conversationId);

        return Response::json(['data' => ['read' => true]]);
    }
}
