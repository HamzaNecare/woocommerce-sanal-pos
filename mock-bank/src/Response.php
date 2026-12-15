<?php

declare(strict_types=1);

namespace MockBank;

final readonly class Response
{
    public function __construct(
        public int $status,
        public string $body,
        public string $contentType,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function json(int $status, array $data): self
    {
        return new self($status, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json');
    }

    public static function error(int $status, string $error): self
    {
        return self::json($status, ['error' => $error]);
    }

    public static function html(int $status, string $html): self
    {
        return new self($status, $html, 'text/html; charset=utf-8');
    }

    public function send(): void
    {
        http_response_code($this->status);
        header('Content-Type: ' . $this->contentType);
        header('Cache-Control: no-store');
        echo $this->body;
    }
}
