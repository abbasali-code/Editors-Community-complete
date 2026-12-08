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

        $media = $this->media->uploadPrivate($user['id'], $file);

        return Response::json(['data' => ['media' => $media]], 201);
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
