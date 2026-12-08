<?php

declare(strict_types=1);

namespace App\Core;

final class Response
{
    /**
     * @param array<string, string> $headers
     */
    private function __construct(
        private readonly int $status,
        private readonly string $content,
        private readonly array $headers,
        private readonly ?string $filePath = null
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function json(array $payload, int $status = 200): self
    {
        $content = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );

        return new self($status, $content, ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public static function html(string $content, int $status = 200): self
    {
        return new self($status, $content, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function download(string $filePath, string $fileName): self
    {
        $safeName = basename(str_replace('\\', '/', $fileName));
        $safeName = preg_replace('/[\r\n"\\\\]/', '_', $safeName) ?? 'download';
        $asciiName = preg_replace('/[^A-Za-z0-9._-]/', '_', $safeName) ?? 'download';
        if ($asciiName === '' || $asciiName === '.' || $asciiName === '..') {
            $asciiName = 'download';
        }

        $headers = [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($safeName),
            'Content-Length' => (string) (filesize($filePath) ?: 0),
            'X-Content-Type-Options' => 'nosniff',
        ];

        return new self(200, '', $headers, $filePath);
    }

    public static function inlineImage(string $filePath, string $mimeType): self
    {
        $allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($mimeType, $allowedTypes, true) || !is_file($filePath) || !is_readable($filePath)) {
            throw new \\InvalidArgumentException('Unsupported public image response.');
        }

        return new self(200, '', [
            'Content-Type' => $mimeType,
            'Content-Length' => (string) (filesize($filePath) ?: 0),
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], $filePath);
    }

    public function statusCode(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->content;
    }

    public function send(): never
    {
        http_response_code($this->status);

        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        header('Cache-Control: no-store');

        if ($this->filePath !== null) {
            if (!is_file($this->filePath) || !is_readable($this->filePath)) {
                http_response_code(404);
                exit;
            }

            readfile($this->filePath);
            exit;
        }

        echo $this->content;
        exit;
    }
}
