<?php

declare(strict_types=1);

namespace MockBank;

/**
 * Sahte banka. Ödeme durumu şu sırayla ilerler:
 * created -> authenticated (3D Secure) -> captured, her adımda declined olabilir.
 */
final readonly class Bank
{
    private const CLOCK_TOLERANCE = 300;
    private const MAX_SMS_TRIES = 3;

    /**
     * normal:       her şey çalışır
     * down:         API 503 döner
     * capture_lost: para çekilir ama mağazaya yanıt olarak 504 döner
     */
    public const MODES = ['normal', 'down', 'capture_lost'];

    private Pages $pages;

    public function __construct(private Config $config, private Store $store)
    {
        $this->pages = new Pages($config);
    }

    public function handle(Request $request): Response
    {
        $route = $request->method . ' ' . $request->path;

        return match (true) {
            $route === 'GET /health' => Response::json(200, ['status' => 'ok', 'bank' => $this->config->name]),
            $route === 'POST /_test/mode' && $this->config->testControl => $this->setMode($request),
            str_starts_with($request->path, '/v1/') => $this->api($request, $route),
            preg_match('#^POST /pay/([0-9a-f]{32})$#', $route, $m) === 1 => $this->submitCard($m[1], $request),
            preg_match('#^POST /pay/([0-9a-f]{32})/3ds$#', $route, $m) === 1 => $this->submitSmsCode($m[1], $request),
            default => Response::html(404, $this->pages->message('Sayfa bulunamadı', 'Bu adres geçerli değil.')),
        };
    }

    private function setMode(Request $request): Response
    {
        $mode = $request->field('mode');
        if (!in_array($mode, self::MODES, true)) {
            return Response::error(400, 'unknown_mode');
        }
        $this->store->setMode($mode);

        return Response::json(200, ['mode' => $mode]);
    }

    // --- Mağazanın çağırdığı, imzalı API ---

    private function api(Request $request, string $route): Response
    {
        if ($this->store->mode() === 'down') {
            return Response::error(503, 'bank_unavailable');
        }
        if (!$this->isSigned($request)) {
            return Response::error(401, 'invalid_signature');
        }

        return match (true) {
            $route === 'POST /v1/payments' => $this->idempotent($request, fn (array $data) => $this->create($data)),
            preg_match('#^GET /v1/payments/([0-9a-f]{32})$#', $route, $m) === 1 => $this->show($m[1]),
            preg_match('#^POST /v1/payments/([0-9a-f]{32})/capture$#', $route, $m) === 1
                => $this->loseResponseIfAsked($this->idempotent($request, fn (array $data) => $this->capture($m[1], $data))),
            preg_match('#^POST /v1/payments/([0-9a-f]{32})/refunds$#', $route, $m) === 1
                => $this->idempotent($request, fn (array $data) => $this->refund($m[1], $data)),
            default => Response::error(404, 'not_found'),
        };
    }

    private function isSigned(Request $request): bool
    {
        $timestamp = $request->header('x-timestamp');
        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::CLOCK_TOLERANCE) {
            return false;
        }

        $message = implode("\n", [
            $request->method,
            $request->path,
            $timestamp,
            $request->header('x-idempotency-key'),
            hash('sha256', $request->body),
        ]);

        return hash_equals($this->config->merchantId, $request->header('x-merchant'))
            && hash_equals(hash_hmac('sha256', $message, $this->config->secret), $request->header('x-signature'));
    }

    /** @param callable(array<string, mixed>): Response $work */
    private function idempotent(Request $request, callable $work): Response
    {
        $key = $request->header('x-idempotency-key');
        if ($key === '') {
            return Response::error(400, 'idempotency_key_required');
        }

        $data = json_decode($request->body, true);
        if (!is_array($data)) {
            return Response::error(400, 'invalid_json');
        }

        $fingerprint = hash('sha256', "{$request->method} {$request->path}\n{$request->body}");

        return $this->store->transaction(function () use ($key, $fingerprint, $data, $work): Response {
            $previous = $this->store->idempotentResponse($key);
            if ($previous !== null) {
                return hash_equals($previous['fingerprint'], $fingerprint)
                    ? new Response((int) $previous['status'], $previous['body'], 'application/json')
                    : Response::error(422, 'idempotency_key_reused');
            }

            $response = $work($data);
            // Geçersiz istekler saklanmaz, mağaza düzeltip aynı anahtarla yeniden gönderebilir.
            if (in_array($response->status, [200, 201, 402], true)) {
                $this->store->rememberResponse($key, $fingerprint, $response);
            }

            return $response;
        });
    }

    /** @param array<string, mixed> $data */
    private function create(array $data): Response
    {
        $amount = $data['amount'] ?? null;
        $installments = $data['installments'] ?? null;
        $orderId = $data['order_id'] ?? null;
        $callbackUrl = $data['callback_url'] ?? null;

        if (
            !is_int($amount) || $amount < 1
            || !is_int($installments) || $installments < 1 || $installments > 12
            || !is_string($orderId) || $orderId === ''
            || !is_string($callbackUrl) || !preg_match('#^https?://#', $callbackUrl)
            || ($data['currency'] ?? null) !== 'TRY'
        ) {
            return Response::error(400, 'invalid_request');
        }

        $id = bin2hex(random_bytes(16));
        $this->store->insertPayment([
            'id' => $id,
            'order_id' => $orderId,
            'amount' => $amount,
            'currency' => 'TRY',
            'installments' => $installments,
            'callback_url' => $callbackUrl,
            'state' => 'created',
        ]);

        return Response::json(201, ['payment_id' => $id, 'form_url' => "{$this->config->publicUrl}/pay/{$id}"]);
    }

    private function show(string $id): Response
    {
        $payment = $this->store->payment($id);

        return $payment === null
            ? Response::error(404, 'not_found')
            : Response::json(200, ['state' => $payment['state'], 'refunded' => (int) $payment['refunded']]);
    }

    /** @param array<string, mixed> $data */
    private function capture(string $id, array $data): Response
    {
        $payment = $this->store->payment($id);
        if ($payment === null) {
            return Response::error(404, 'not_found');
        }
        if ($payment['state'] !== 'authenticated') {
            return Response::error(409, 'invalid_state');
        }
        if (($data['amount'] ?? null) !== (int) $payment['amount']) {
            return Response::error(400, 'amount_mismatch');
        }

        if ($payment['card_outcome'] !== 'approved') {
            $this->store->updatePayment($id, ['state' => 'declined', 'reason' => $payment['card_outcome']]);

            return Response::error(402, $payment['card_outcome']);
        }

        $this->store->updatePayment($id, ['state' => 'captured']);

        return Response::json(200, ['result' => 'approved']);
    }

    /** @param array<string, mixed> $data */
    private function refund(string $id, array $data): Response
    {
        $payment = $this->store->payment($id);
        if ($payment === null) {
            return Response::error(404, 'not_found');
        }
        if ($payment['state'] !== 'captured') {
            return Response::error(409, 'invalid_state');
        }

        $amount = $data['amount'] ?? null;
        if (!is_int($amount) || $amount < 1) {
            return Response::error(400, 'invalid_request');
        }
        if ($amount > (int) $payment['amount'] - (int) $payment['refunded']) {
            return Response::error(402, 'refund_exceeds_payment');
        }

        $this->store->updatePayment($id, ['refunded' => (int) $payment['refunded'] + $amount]);

        return Response::json(200, ['result' => 'approved']);
    }

    private function loseResponseIfAsked(Response $response): Response
    {
        return $this->store->mode() === 'capture_lost' ? Response::error(504, 'gateway_timeout') : $response;
    }

    // --- Müşterinin tarayıcısından gelen istekler ---

    private function submitCard(string $id, Request $request): Response
    {
        return $this->store->transaction(function () use ($id, $request): Response {
            $payment = $this->store->payment($id);
            if ($payment === null || $payment['state'] !== 'created' || $payment['masked_card'] !== '') {
                return $this->expired();
            }

            $number = preg_replace('/\D/', '', $request->field('card_number')) ?? '';
            $reason = $this->cardError($number, $request, (int) $payment['installments']);
            if ($reason !== null) {
                return $this->finish($payment, 'declined', $reason);
            }

            // Kart numarası saklanmaz, yalnızca maskeli hali ve test sonucu tutulur.
            $changes = [
                'masked_card' => substr($number, 0, 6) . '******' . substr($number, -4),
                'card_outcome' => (string) TestCards::outcome($number),
            ];
            $this->store->updatePayment($id, $changes);

            return Response::html(200, $this->pages->smsForm([...$payment, ...$changes]));
        });
    }

    private function cardError(string $number, Request $request, int $installments): ?string
    {
        if (TestCards::outcome($number) === null) {
            return 'not_a_test_card';
        }

        $month = (int) $request->field('exp_month');
        $year = (int) $request->field('exp_year');
        if ($month < 1 || $month > 12 || $year * 100 + $month < (int) gmdate('Ym')) {
            return 'card_expired';
        }
        if (!preg_match('/^\d{3}$/', $request->field('cvv'))) {
            return 'invalid_cvv';
        }
        if ($installments > 1 && !in_array(substr($number, 0, 8), $this->config->ownBins, true)) {
            return 'installment_not_allowed';
        }

        return null;
    }

    private function submitSmsCode(string $id, Request $request): Response
    {
        return $this->store->transaction(function () use ($id, $request): Response {
            $payment = $this->store->payment($id);
            if ($payment === null || $payment['state'] !== 'created' || $payment['masked_card'] === '') {
                return $this->expired();
            }
            if ($request->field('action') === 'cancel') {
                return $this->finish($payment, 'declined', '3ds_cancelled');
            }
            if (hash_equals(TestCards::SMS_CODE, $request->field('code'))) {
                return $this->finish($payment, 'authenticated');
            }

            $tries = (int) $payment['sms_tries'] + 1;
            if ($tries >= self::MAX_SMS_TRIES) {
                return $this->finish($payment, 'declined', '3ds_failed');
            }
            $this->store->updatePayment($id, ['sms_tries' => $tries]);

            return Response::html(200, $this->pages->smsForm($payment, 'Kod yanlış. Kalan deneme: ' . (self::MAX_SMS_TRIES - $tries)));
        });
    }

    /** @param array<string, mixed> $payment */
    private function finish(array $payment, string $state, string $reason = ''): Response
    {
        $this->store->updatePayment($payment['id'], ['state' => $state, 'reason' => $reason]);

        $fields = [
            'payment_id' => (string) $payment['id'],
            'order_id' => (string) $payment['order_id'],
            'amount' => (string) $payment['amount'],
            'currency' => (string) $payment['currency'],
            'installments' => (string) $payment['installments'],
            'status' => $state,
            'reason' => $reason,
        ];
        $fields['signature'] = hash_hmac('sha256', "callback\n" . http_build_query($fields), $this->config->secret);

        return Response::html(200, $this->pages->returnToShop((string) $payment['callback_url'], $fields));
    }

    private function expired(): Response
    {
        return Response::html(409, $this->pages->message('Ödeme sayfası geçersiz', 'Bu ödeme tamamlanmış veya süresi dolmuş. Mağazaya dönüp yeniden deneyin.'));
    }
}
