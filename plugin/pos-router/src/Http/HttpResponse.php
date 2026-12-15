<?php

declare(strict_types=1);

namespace PosRouter\Http;

final readonly class HttpResponse
{
    public function __construct(
        public int $status,
        public string $body,
    ) {
    }

    /** @return array<string, mixed> Gövde geçerli bir JSON nesnesi değilse boş dizi */
    public function json(): array
    {
        $data = json_decode($this->body, true);

        return is_array($data) ? $data : [];
    }
}
