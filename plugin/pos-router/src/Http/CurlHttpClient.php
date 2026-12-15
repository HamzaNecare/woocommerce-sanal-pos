<?php

declare(strict_types=1);

namespace PosRouter\Http;

final readonly class CurlHttpClient implements HttpClient
{
    public function __construct(
        private int $connectTimeoutMs = 3000,
        private int $timeoutMs = 10000,
    ) {
    }

    public function send(string $method, string $url, array $headers, string $body = ''): HttpResponse
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $curl = curl_init($url);
        if ($curl === false) {
            throw new TransportError('cURL başlatılamadı.');
        }

        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => $this->connectTimeoutMs,
            CURLOPT_TIMEOUT_MS => $this->timeoutMs,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        if ($body !== '') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($curl);
        if (!is_string($response)) {
            throw new TransportError(sprintf('%s (cURL %d)', curl_error($curl), curl_errno($curl)));
        }

        return new HttpResponse((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $response);
    }
}
