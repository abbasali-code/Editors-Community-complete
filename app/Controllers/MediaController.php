<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuthGuard;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\MediaService;
use PDO;

final class MediaController
{
    private MediaService $media;

    public function __construct(PDO $database)
    {
        $storageConfig = require dirname(__DIR__, 2) . '/config/storage.php';
        $this->media = new MediaService($database, $storageConfig);
        $this->database = $database;
    }

    private readonly PDO $database;

    public function upload(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);
        $file = $_FILES['file'] ?? null;

        if (!is_array($file)) {
            throw new HttpException(422, 'file_required', 'فایل موردنظر را انتخاب کنید.');
        }

        $purpose = $_POST['purpose'] ?? 'general';
        if (!is_string($purpose)) {
            throw new HttpException(422, 'invalid_media_purpose', 'نوع کاربرد فایل معتبر نیست.');
        }

        $media = $this->media->uploadPrivate($user['id'], $file, $purpose);

        return Response::json(['data' => ['media' => $media]], 201);
    }

    public function mine(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);
        $purpose = $request->query()['purpose'] ?? null;
        if ($purpose !== null && !is_string($purpose)) {
            throw new HttpException(422, 'invalid_media_purpose', 'نوع کاربرد فایل معتبر نیست.');
        }

        return Response::json([
            'data' => ['media' => $this->media->mine($user['id'], $purpose)],
        ]);
    }

    public function pending(Request $request): Response
    {
        AuthGuard::requireAdmin($this->database);

        return Response::json([
            'data' => ['media' => $this->media->pendingForReview()],
        ]);
    }

    public function review(Request $request): Response
    {
        $admin = AuthGuard::requireAdmin($this->database);
        $input = $request->json();
        $mediaId = filter_var($input['media_id'] ?? null, FILTER_VALIDATE_INT);
        $result = $input['result'] ?? null;
        $note = $input['note'] ?? null;

        if ($mediaId === false || $mediaId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ فایل معتبر نیست.');
        }
        if (!is_string($result) || !in_array($result, ['clean', 'blocked'], true)) {
            throw new HttpException(422, 'validation_error', 'نتیجهٔ بررسی فایل معتبر نیست.');
        }
        if ($note !== null && !is_string($note)) {
            throw new HttpException(422, 'validation_error', 'توضیح بررسی معتبر نیست.');
        }

        return Response::json([
            'data' => ['media' => $this->media->reviewScanStatus($admin['id'], $mediaId, $result, $note)],
        ]);
    }

    public function publicImage(Request $request): Response
    {
        $mediaId = filter_var($request->query()['id'] ?? null, FILTER_VALIDATE_INT);
        if ($mediaId === false || $mediaId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ تصویر معتبر نیست.');
        }

        $image = $this->media->getPublicImage($mediaId);

        return Response::inlineImage($image['path'], $image['mime_type']);
    }

    public function download(Request $request): Response
    {
        $user = AuthGuard::requireUser($this->database);
        $mediaId = filter_var($request->query()['id'] ?? null, FILTER_VALIDATE_INT);

        if ($mediaId === false || $mediaId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ فایل معتبر نیست.');
        }

        $file = $this->media->getDownload($user['id'], $mediaId);

        return Response::download($file['path'], $file['original_name']);
    }
}
