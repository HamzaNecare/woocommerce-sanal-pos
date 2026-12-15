<?php

declare(strict_types=1);

namespace PosRouter\Http;

interface HttpClient
{
    /**
     * @param array<string, string> $headers
     * @throws TransportError
     */
    public function send(string $method, string $url, array $headers, string $body = ''): HttpResponse;
}
