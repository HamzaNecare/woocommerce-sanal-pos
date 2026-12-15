<?php

declare(strict_types=1);

namespace PosRouter\Tests\Support;

use PosRouter\Core\ProviderConfig;
use PosRouter\Core\RateTable;
use PosRouter\Http\HttpClient;
use PosRouter\Http\HttpResponse;
use PosRouter\Http\TransportError;
use PosRouter\Provider\IyzicoProvider;

/**
 * iyzico'nun belgelerindeki davranışın bellekteki taklidi. İstek imzasını denetler, yanıtları imzalar.
 * Gerçek sandbox'a karşı kontrol tests/Sandbox klasöründedir.
 */
final class FakeIyzico implements HttpClient
{
    private const API_KEY = 'sandbox-test-key';
    private const SECRET = 'sandbox-test-secret';

    /** @var list<array{path: string, payload: array<string, mixed>}> */
    public array $requests = [];

    /** @var array<string, array<string, mixed>> token => ödeme */
    public array $payments = [];

    /** @var list<array{refundConversationId: string, refundPrice: string, refundStatus: int}> */
    public array $refunds = [];

    /** Bu adrese giden istek işlenir ama yanıtı kaybolur */
    public ?string $loseResponseOf = null;

    /** Doluysa iade bu hata koduyla reddedilir */
    public ?string $refundError = null;

    /** Bu adrese ulaşılamaz */
    public ?string $unreachable = null;

    /** @var array<string, mixed>|null Her isteğe imzasız olarak verilecek hazır yanıt */
    public ?array $cannedResponse = null;

    public function provider(string $secret = self::SECRET): IyzicoProvider
    {
        $rates = RateTable::parse('1=2.00');

        return new IyzicoProvider(
            new ProviderConfig('iyzico', 'iyzico', 'https://iyzico.test', self::API_KEY, $secret, [], $rates, $rates),
            $this,
            '203.0.113.7',
        );
    }

    /** @param array<string, mixed> $changes */
    public function customerPays(string $token, array $changes = []): void
    {
        $this->payments[$token] = [...$this->payments[$token], 'paymentStatus' => 'SUCCESS', 'phase' => 'PRE_AUTH', ...$changes];
    }

    /** @return list<array<string, mixed>> */
    public function payloadsOf(string $path): array
    {
        return array_values(array_map(
            static fn (array $r): array => $r['payload'],
            array_filter($this->requests, static fn (array $r): bool => $r['path'] === $path),
        ));
    }

    public function send(string $method, string $url, array $headers, string $body = ''): HttpResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $payload = $body === '' ? $query : json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $this->requests[] = ['path' => $path, 'payload' => $payload];

        if ($path === $this->unreachable) {
            throw new TransportError('ulaşılamadı');
        }
        if ($this->cannedResponse !== null) {
            return new HttpResponse(200, json_encode($this->cannedResponse, JSON_THROW_ON_ERROR));
        }

        $random = $headers['x-iyzi-rnd'];
        $signature = hash_hmac('sha256', $random . $path . $body, self::SECRET);
        $expected = 'IYZWSv2 ' . base64_encode('apiKey:' . self::API_KEY . "&randomKey:{$random}&signature:{$signature}");
        $response = $headers['Authorization'] === $expected
            ? $this->respond($path, $payload)
            : self::error('1000', 'Geçersiz imza');

        if ($path === $this->loseResponseOf) {
            throw new TransportError('zaman aşımı');
        }

        return new HttpResponse(200, json_encode($response, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function respond(string $path, array $payload): array
    {
        return match ($path) {
            '/payment/iyzipos/checkoutform/initialize/preauth/ecom' => $this->start($payload),
            '/payment/iyzipos/checkoutform/auth/ecom/detail' => $this->result($payload),
            '/payment/postauth' => $this->capture($payload),
            '/payment/detail' => $this->payment($this->tokenOf($payload)),
            '/payment/cancel' => $this->cancel($payload),
            '/v2/payment/refund' => $this->refund($payload),
            '/v2/reporting/payment/details' => [
                'status' => 'success',
                'payments' => [['itemTransactions' => [['refunds' => $this->refunds]]]],
            ],
            default => self::error('11', 'Bilinmeyen adres'),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function start(array $payload): array
    {
        $number = count($this->payments) + 1;
        $token = "token-{$number}";
        $this->payments[$token] = [
            'paymentId' => (string) (1000 + $number),
            'price' => (float) $payload['price'],
            'paidPrice' => (float) $payload['paidPrice'],
            'currency' => $payload['currency'],
            'basketId' => $payload['basketId'],
            'installment' => 1,
            'fraudStatus' => 1,
        ];

        return self::sign([
            'status' => 'success',
            'conversationId' => $payload['conversationId'],
            'token' => $token,
            'paymentPageUrl' => "https://iyzico.test/pay?token={$token}",
        ], [$payload['conversationId'], $token]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function result(array $payload): array
    {
        $payment = $this->payments[$payload['token']] ?? null;
        if (!isset($payment['paymentStatus'])) {
            return self::error('5122', 'Ödeme tamamlanmamış');
        }

        $p = ['status' => 'success', 'conversationId' => $payload['conversationId'], 'token' => $payload['token'], ...$payment];

        return self::sign($p, [
            $p['paymentStatus'], $p['paymentId'], $p['currency'], $p['basketId'], $p['conversationId'],
            (string) $p['paidPrice'], (string) $p['price'], $p['token'],
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function capture(array $payload): array
    {
        $token = $this->tokenOf($payload);
        if ($this->payments[$token]['phase'] !== 'PRE_AUTH') {
            return self::error('5088', 'Ön provizyon bulunamadı');
        }
        if (isset($this->payments[$token]['captureError'])) {
            return self::error($this->payments[$token]['captureError'], 'Banka hatası');
        }
        $this->payments[$token]['phase'] = 'POST_AUTH';

        return $this->payment($token);
    }

    /** @return array<string, mixed> */
    private function payment(string $token): array
    {
        $p = ['status' => 'success', 'conversationId' => 'c', ...$this->payments[$token]];

        return self::sign($p, [
            $p['paymentId'], $p['currency'], $p['basketId'], $p['conversationId'], (string) $p['paidPrice'], (string) $p['price'],
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function cancel(array $payload): array
    {
        $this->payments[$this->tokenOf($payload)]['phase'] = 'CANCELLED';

        return ['status' => 'success'];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function refund(array $payload): array
    {
        if ($this->refundError !== null) {
            return self::error($this->refundError, 'Üye işyerinin bakiyesi bu iadeyi yapmak için yetersiz');
        }
        $this->refunds[] = [
            'refundConversationId' => $payload['conversationId'],
            'refundPrice' => $payload['price'],
            'refundStatus' => 1,
        ];
        $price = (float) $payload['price'];

        return self::sign([
            'status' => 'success',
            'paymentId' => $payload['paymentId'],
            'price' => $price,
            'currency' => 'TRY',
            'conversationId' => $payload['conversationId'],
        ], [$payload['paymentId'], (string) $price, 'TRY', $payload['conversationId']]);
    }

    /** @param array<string, mixed> $payload */
    private function tokenOf(array $payload): string
    {
        return (string) array_search($payload['paymentId'], array_map(
            static fn (array $p): string => $p['paymentId'],
            $this->payments,
        ), true);
    }

    /**
     * @param array<string, mixed> $response
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function sign(array $response, array $values): array
    {
        return [...$response, 'signature' => hash_hmac('sha256', implode(':', $values), self::SECRET)];
    }

    /** @return array<string, string> */
    private static function error(string $code, string $message): array
    {
        return ['status' => 'failure', 'errorCode' => $code, 'errorMessage' => $message];
    }
}
