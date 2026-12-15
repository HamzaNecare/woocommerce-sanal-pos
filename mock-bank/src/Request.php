<?php

declare(strict_types=1);

namespace MockBank;

final readonly class Request
{
    /**
     * @param array<string, string> $headers Küçük harfli başlık adları
     * @param array<string, mixed> $form
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $headers,
        public string $body,
        public array $form,
    ) {
    }

    public static function fromGlobals(): self
    {
        return new self(
            $_SERVER['REQUEST_METHOD'],
            (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
            array_change_key_case(getallheaders()),
            (string) file_get_contents('php://input'),
            $_POST,
        );
    }

    public function header(string $name): string
    {
        return $this->headers[$name] ?? '';
    }

    public function field(string $name): string
    {
        $value = $this->form[$name] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
