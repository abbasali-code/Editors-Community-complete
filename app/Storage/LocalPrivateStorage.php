<?php

declare(strict_types=1);

namespace App\Storage;

use App\Core\HttpException;
use RuntimeException;

final class LocalPrivateStorage
{
    private readonly string $root;

    public function __construct(string $root)
    {
        $root = trim($root);
        if ($root === '') {
            throw new RuntimeException('Private storage path is not configured.');
        }

        $isAbsolute = str_starts_with($root, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $root) === 1;

        if (!$isAbsolute) {
            $root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $root;
        }

        if (!is_dir($root) && !mkdir($root, 0750, true) && !is_dir($root)) {
            throw new RuntimeException('Unable to create private storage directory.');
        }

        $realRoot = realpath($root);
        if ($realRoot === false) {
            throw new RuntimeException('Unable to resolve private storage directory.');
        }

        $documentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string) $_SERVER['DOCUMENT_ROOT']) : false;
        if (
            $documentRoot !== false
            && (
                $realRoot === $documentRoot
                || str_starts_with($realRoot . DIRECTORY_SEPARATOR, rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
            )
        ) {
            throw new RuntimeException('Private storage must be outside the web document root.');
        }

        $this->root = rtrim($realRoot, DIRECTORY_SEPARATOR);
    }

    /**
     * @param array<string, mixed> $upload
     * @return array{object_key:string,original_name:string,mime_type:string,extension:string,size_bytes:int,sha256:string}
     */
    public function store(array $upload, int $maxBytes): array
    {
        $error = filter_var($upload['error'] ?? UPLOAD_ERR_NO_FILE, FILTER_VALIDATE_INT);
        if ($error !== UPLOAD_ERR_OK) {
            $status = $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE ? 413 : 422;
            throw new HttpException($status, 'upload_failed', $this->uploadErrorMessage((int) $error));
        }

        $temporaryPath = $upload['tmp_name'] ?? null;
        if (!is_string($temporaryPath) || $temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
            throw new HttpException(422, 'invalid_upload', 'فایل ارسالی معتبر نیست.');
        }

        $size = filter_var($upload['size'] ?? null, FILTER_VALIDATE_INT);
        if ($size === false || $size < 1) {
            throw new HttpException(422, 'empty_upload', 'فایل خالی یا نامعتبر است.');
        }
        if ($size > $maxBytes) {
            throw new HttpException(413, 'file_too_large', 'حجم فایل از حد مجاز بیشتر است.');
        }

        $rawName = $upload['name'] ?? '';
        if (!is_string($rawName)) {
            throw new HttpException(422, 'invalid_filename', 'نام فایل معتبر نیست.');
        }

        $normalizedName = basename(str_replace('\\', '/', $rawName));
        $extension = strtolower(pathinfo($normalizedName, PATHINFO_EXTENSION));
        if (!preg_match('/^[a-z0-9]{2,6}$/', $extension)) {
            throw new HttpException(415, 'file_type_not_allowed', 'پسوند این فایل پشتیبانی نمی‌شود.');
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
        if (!is_string($mimeType)) {
            throw new HttpException(415, 'file_type_not_allowed', 'نوع فایل قابل تشخیص نیست.');
        }

        $allowed = [
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
            'pdf' => ['application/pdf'],
            'zip' => ['application/zip', 'application/x-zip-compressed'],
            'ai' => ['application/pdf', 'application/postscript'],
            'eps' => ['application/postscript'],
        ];

        if ($extension === 'psd') {
            $signature = file_get_contents($temporaryPath, false, null, 0, 4);
            if ($signature !== '8BPS') {
                throw new HttpException(415, 'file_type_not_allowed', 'محتوای فایل PSD معتبر نیست.');
            }
            $mimeType = 'image/vnd.adobe.photoshop';
        } elseif (!isset($allowed[$extension]) || !in_array($mimeType, $allowed[$extension], true)) {
            throw new HttpException(415, 'file_type_not_allowed', 'نوع یا پسوند این فایل مجاز نیست.');
        }

        $originalName = preg_replace('/[\x00-\x1F\x7F]/u', '', $normalizedName) ?? '';
        $originalName = trim($originalName);
        if ($originalName === '' || !mb_check_encoding($originalName, 'UTF-8')) {
            $originalName = 'attachment.' . $extension;
        }
        $originalName = mb_substr($originalName, 0, 250);

        $datePath = gmdate('Y/m/d');
        $objectKey = $datePath . '/' . bin2hex(random_bytes(24)) . '.' . $extension;
        $directory = $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $datePath);

        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create private storage subdirectory.');
        }

        $destination = $this->pathForKey($objectKey);
        if (!move_uploaded_file($temporaryPath, $destination)) {
            throw new RuntimeException('Unable to move uploaded file to private storage.');
        }

        chmod($destination, 0640);
        $checksum = hash_file('sha256', $destination);
        if (!is_string($checksum)) {
            @unlink($destination);
            throw new RuntimeException('Unable to calculate uploaded file checksum.');
        }

        return [
            'object_key' => $objectKey,
            'original_name' => $originalName,
            'mime_type' => $mimeType,
            'extension' => $extension,
            'size_bytes' => $size,
            'sha256' => $checksum,
        ];
    }

    public function pathForKey(string $objectKey): string
    {
        if (!preg_match('/^\d{4}\/\d{2}\/\d{2}\/[a-f0-9]{48}\.(jpg|jpeg|png|webp|pdf|zip|psd|ai|eps)$/', $objectKey)) {
            throw new RuntimeException('Invalid storage object key.');
        }

        $path = $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $objectKey);
        $parent = realpath(dirname($path));
        if ($parent === false || !str_starts_with($parent . DIRECTORY_SEPARATOR, $this->root . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Storage object path is outside the configured private root.');
        }

        return $path;
    }

    public function delete(string $objectKey): void
    {
        $path = $this->pathForKey($objectKey);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function uploadErrorMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم فایل بیشتر از حد مجاز سرور است.',
            UPLOAD_ERR_PARTIAL => 'آپلود فایل کامل انجام نشد.',
            UPLOAD_ERR_NO_FILE => 'فایلی انتخاب نشده است.',
            UPLOAD_ERR_NO_TMP_DIR => 'پوشهٔ موقت آپلود سرور در دسترس نیست.',
            UPLOAD_ERR_CANT_WRITE => 'ذخیرهٔ موقت فایل روی سرور ناموفق بود.',
            UPLOAD_ERR_EXTENSION => 'یکی از افزونه‌های PHP آپلود را متوقف کرد.',
            default => 'آپلود فایل ناموفق بود.',
        };
    }
}
