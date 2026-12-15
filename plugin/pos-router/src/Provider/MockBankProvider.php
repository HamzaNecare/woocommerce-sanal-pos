<?php

declare(strict_types=1);

namespace PosRouter\Provider;

use Closure;
use PosRouter\Core\InvalidCallback;
use PosRouter\Core\Money;
use PosRouter\Core\ProviderConfig;
use PosRouter\Http\HttpClient;
use PosRouter\Http\HttpResponse;
use PosRouter\Http\TransportError;

/** mock-bank klasöründeki sahte bankanın istemcisi. */
final readonly class MockBankProvider implements PosProvider
{
    private const CALLBACK_FIELDS = ['payment_id', 'order_id', 'amount', 'currency', 'installments', 'status', 'reason'];

    /** @param (Closure(): int)|null $clock */
    public function __construct(
        private ProviderConfig $config,
        private HttpClient $http,
        private ?Closure $clock = null,
    ) {
    }

    public function config(): ProviderConfig
    {
        return $this->config;
    }

    public function hosted(): bool
    {
        return false;
    }

    public function createSession(SessionRequest $request): Session
    {
        try {
            $response = $this->call('POST', '/v1/payments', $request->attemptId, [
                'order_id' => $request->orderId,
                'amount' => $request->amount->minor,
                'currency' => $request->amount->currency,
                'installments' => $request->installments,
                'callback_url' => $request->callbackUrl,
            ]);
        } catch (TransportError $e) {
            throw new ProviderUnavailable($e->getMessage(), previous: $e);
        }

        $data = $response->json();
        if ($response->status !== 201 || !is_string($data['payment_id'] ?? null) || !is_string($data['form_url'] ?? null)) {
            throw new ProviderUnavailable("Oturum açılamadı: HTTP {$response->status} " . $this->error($response));
        }

        return new Session($data['payment_id'], $data['form_url'], hosted: false);
    }

    public function verifyCallback(array $fields): ThreeDSecureResult
    {
        $signed = [];
        foreach (self::CALLBACK_FIELDS as $name) {
            if (!is_string($fields[$name] ?? null)) {
                throw new InvalidCallback("Banka dönüşünde eksik alan: {$name}");
            }
            $signed[$name] = $fields[$name];
        }

        $signature = $fields['signature'] ?? null;
        $expected = hash_hmac('sha256', "callback\n" . http_build_query($signed), $this->config->secret);
        if (!is_string($signature) || !hash_equals($expected, $signature)) {
            throw new InvalidCallback('Banka dönüşünün imzası geçersiz.');
        }

        return new ThreeDSecureResult(
            reference: $signed['payment_id'],
            authenticated: $signed['status'] === 'authenticated',
            reason: $signed['reason'] === '' ? null : $signed['reason'],
            paymentId: $signed['payment_id'],
            orderId: $signed['order_id'],
            amount: new Money((int) $signed['amount'], $signed['currency']),
            installments: (int) $signed['installments'],
        );
    }

    /** Bu banka çekimden önce bloke koymaz, kaldıracak bir şey yok. */
    public function release(string $paymentId): bool
    {
        return true;
    }

    public function capture(string $paymentId, Money $amount, string $idempotencyKey): OperationResult
    {
        return $this->operation($paymentId, 'capture', $amount, $idempotencyKey);
    }

    public function refund(string $paymentId, Money $amount, string $idempotencyKey): OperationResult
    {
        return $this->operation($paymentId, 'refunds', $amount, $idempotencyKey);
    }

    public function status(string $paymentId): PaymentStatus
    {
        try {
            $response = $this->call('GET', '/v1/payments/' . rawurlencode($paymentId));
        } catch (TransportError) {
            return PaymentStatus::Unknown;
        }

        $state = $response->json()['state'] ?? null;

        return $response->status === 200 && is_string($state)
            ? PaymentStatus::tryFrom($state) ?? PaymentStatus::Unknown
            : PaymentStatus::Unknown;
    }

    private function operation(string $paymentId, string $action, Money $amount, string $idempotencyKey): OperationResult
    {
        try {
            $response = $this->call('POST', '/v1/payments/' . rawurlencode($paymentId) . '/' . $action, $idempotencyKey, [
                'amount' => $amount->minor,
                'currency' => $amount->currency,
            ]);
        } catch (TransportError $e) {
            return OperationResult::unknown($e->getMessage());
        }

        // Yalnızca bankanın açıkça söylediği sonuca güvenilir. Geri kalan her şey "bilinmiyor".
        return match (true) {
            $response->status === 200 && ($response->json()['result'] ?? null) === 'approved' => OperationResult::approved(),
            $response->status === 402 => OperationResult::declined($this->error($response)),
            default => OperationResult::unknown("HTTP {$response->status} " . $this->error($response)),
        };
    }

    /** @param array<string, scalar> $payload */
    private function call(string $method, string $path, string $idempotencyKey = '', array $payload = []): HttpResponse
    {
        $body = $payload === [] ? '' : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) ($this->clock === null ? time() : ($this->clock)());
        $message = implode("\n", [$method, $path, $timestamp, $idempotencyKey, hash('sha256', $body)]);

        return $this->http->send($method, rtrim($this->config->baseUrl, '/') . $path, [
            'Content-Type' => 'application/json',
            'X-Merchant' => $this->config->merchantId,
            'X-Timestamp' => $timestamp,
            'X-Idempotency-Key' => $idempotencyKey,
            'X-Signature' => hash_hmac('sha256', $message, $this->config->secret),
        ], $body);
    }

    private function error(HttpResponse $response): string
    {
        $error = $response->json()['error'] ?? null;

        return is_string($error) ? $error : 'unknown_error';
    }
}
