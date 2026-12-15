<?php

declare(strict_types=1);

namespace PosRouter\Provider;

use InvalidArgumentException;
use PosRouter\Core\Address;
use PosRouter\Core\InvalidCallback;
use PosRouter\Core\Money;
use PosRouter\Core\ProviderConfig;
use PosRouter\Core\Uuid;
use PosRouter\Http\HttpClient;
use PosRouter\Http\TransportError;

/**
 * iyzico'nun kendi ödeme sayfası (Checkout Form), ön provizyonlu.
 *
 * Müşteri onayladığında para çekilmez, kart limitinden bloke edilir. Çekimi mağaza /payment/postauth
 * ile yapar. Checkout Form'un normal sürümü parayı müşteri onayında çektiği için kullanılmaz: mağaza
 * o sırada sipariş tutarını kontrol edemezdi.
 *
 * iyzico çekim ve iadede idempotency anahtarı kabul etmiyor. Bu yüzden sonucu belirsiz kalan bir
 * işlem tekrar gönderilmeden önce iyzico'ya sorulur.
 */
final readonly class IyzicoProvider implements PosProvider
{
    public const SANDBOX_URL = 'https://sandbox-api.iyzipay.com';

    private const START = '/payment/iyzipos/checkoutform/initialize/preauth/ecom';
    private const RESULT = '/payment/iyzipos/checkoutform/auth/ecom/detail';
    private const CAPTURE = '/payment/postauth';
    private const PAYMENT = '/payment/detail';
    private const CANCEL = '/payment/cancel';
    private const REFUND = '/v2/payment/refund';
    private const REPORT = '/v2/reporting/payment/details';

    /** Yanıt imzalarında alanların sırası */
    private const SIGNED_PAYMENT = ['paymentId', 'currency', 'basketId', 'conversationId', 'paidPrice', 'price'];
    private const SIGNED_RESULT = ['paymentStatus', 'paymentId', 'currency', 'basketId', 'conversationId', 'paidPrice', 'price', 'token'];
    private const SIGNED_REFUND = ['paymentId', 'price', 'currency', 'conversationId'];

    /** Bankayla iletişim hatası veya zaman aşımı: para hareket etmiş olabilir */
    private const UNCERTAIN_ERRORS = ['10214', '10219', '10228'];

    /**
     * TC kimlik no iyzico'da zorunlu alan. Müşteriden istenmez, iyzico'nun kendi WooCommerce
     * eklentisinin de gönderdiği sabit değer gönderilir.
     */
    private const NO_IDENTITY_NUMBER = '11111111111';

    /**
     * @param ProviderConfig $config merchantId: API anahtarı, secret: gizli anahtar
     * @param string $clientIp İsteği başlatan kişinin IP adresi, iyzico'da zorunlu alan
     */
    public function __construct(
        private ProviderConfig $config,
        private HttpClient $http,
        private string $clientIp,
    ) {
    }

    public function config(): ProviderConfig
    {
        return $this->config;
    }

    public function hosted(): bool
    {
        return true;
    }

    public function createSession(SessionRequest $request): Session
    {
        $price = $request->amount->toDecimal();
        $customer = $request->customer;

        try {
            $data = $this->post(self::START, array_filter([
                'conversationId' => $request->attemptId,
                'price' => $price,
                'paidPrice' => $price,
                'currency' => $request->amount->currency,
                'basketId' => $request->orderId,
                'paymentGroup' => 'PRODUCT',
                'callbackUrl' => $request->callbackUrl,
                'enabledInstallments' => [$request->installments],
                'buyer' => [
                    'id' => "order-{$request->orderId}",
                    'name' => $customer->name,
                    'surname' => $customer->surname,
                    'identityNumber' => self::NO_IDENTITY_NUMBER,
                    'email' => $customer->email,
                    'registrationAddress' => $customer->billing->line,
                    'city' => $customer->billing->city,
                    'country' => $customer->billing->country,
                    'ip' => $this->clientIp,
                ],
                'billingAddress' => $this->address($customer->billing),
                'shippingAddress' => $customer->shipping === null ? null : $this->address($customer->shipping),
                // Tek kalem gönderilir: indirim ve kargo yüzünden kalemlerin toplamı sipariş tutarını
                // tutmayabilir, iyzico böyle bir isteği reddeder.
                'basketItems' => [[
                    'id' => $request->orderId,
                    'name' => "Sipariş #{$request->orderId}",
                    'category1' => 'Sipariş',
                    'itemType' => $customer->shipping === null ? 'VIRTUAL' : 'PHYSICAL',
                    'price' => $price,
                ]],
            ]));
        } catch (TransportError $e) {
            throw new ProviderUnavailable($e->getMessage(), previous: $e);
        }

        $token = $data['token'] ?? null;
        $url = $data['paymentPageUrl'] ?? null;
        if (!$this->succeeded($data) || !is_string($token) || !is_string($url) || !preg_match('~^https?://~', $url)) {
            throw new ProviderUnavailable('Oturum açılamadı: ' . $this->error($data));
        }
        if (!$this->isSigned($data, ['conversationId', 'token'])) {
            throw new ProviderUnavailable('Oturum yanıtının imzası geçersiz.');
        }

        return new Session($token, $url, hosted: true);
    }

    /** Dönüşte yalnızca token gelir. Sonuç iyzico'dan ayrıca istenir ve imzası doğrulanır. */
    public function verifyCallback(array $fields): ThreeDSecureResult
    {
        $token = $fields['token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new InvalidCallback('iyzico dönüşünde token yok.');
        }

        try {
            $data = $this->post(self::RESULT, ['conversationId' => Uuid::v4(), 'token' => $token]);
        } catch (TransportError $e) {
            throw new ProviderUnavailable($e->getMessage(), previous: $e);
        }

        $status = $data['paymentStatus'] ?? null;
        if ($status === 'FAILURE' || $this->isBankError($data)) {
            return new ThreeDSecureResult($token, false, $this->declineReason($data));
        }
        if (!$this->succeeded($data) || $status !== 'SUCCESS') {
            throw new ProviderUnavailable('Ödeme sonucu henüz belli değil: ' . $this->error($data));
        }

        $amount = $this->amount($data, 'paidPrice');
        if (!$this->isSigned($data, self::SIGNED_RESULT) || $this->text($data, 'token') !== $token || $amount === null) {
            throw new InvalidCallback('iyzico yanıtının imzası geçersiz.');
        }

        // 1: onaylı, 0: incelemede, -1: riskli. İncelemedeki ödeme için mal gönderilmemeli, o da reddedilir.
        $trusted = ($data['fraudStatus'] ?? null) === 1;

        return new ThreeDSecureResult(
            reference: $token,
            authenticated: $trusted,
            reason: $trusted ? null : 'declined',
            paymentId: $this->text($data, 'paymentId'),
            orderId: $this->text($data, 'basketId'),
            amount: $amount,
            installments: (int) ($data['installment'] ?? 0),
            fundsHeld: true,
        );
    }

    public function capture(string $paymentId, Money $amount, string $idempotencyKey): OperationResult
    {
        try {
            $data = $this->post(self::CAPTURE, [
                'conversationId' => $idempotencyKey,
                'paymentId' => $paymentId,
                'paidPrice' => $amount->toDecimal(),
                'currency' => $amount->currency,
                'ip' => $this->clientIp,
            ]);
        } catch (TransportError $e) {
            return OperationResult::unknown($e->getMessage());
        }

        if ($this->succeeded($data)) {
            return $this->isSigned($data, self::SIGNED_PAYMENT)
                && $this->text($data, 'paymentId') === $paymentId
                && $this->amount($data, 'paidPrice')?->equals($amount)
                    ? OperationResult::approved()
                    : OperationResult::unknown('Çekim yanıtı doğrulanamadı.');
        }

        // Önceki istek işlenmiş, yalnızca yanıtı kaybolmuş olabilir. O zaman ikinci istek hata verir
        // ama para çekilmiştir, bu yüzden hataya değil ödemenin durumuna bakılır.
        return match ($this->status($paymentId)) {
            PaymentStatus::Captured => OperationResult::approved(),
            PaymentStatus::Authenticated, PaymentStatus::Declined => $this->failure($data, $this->declineReason($data)),
            PaymentStatus::Created, PaymentStatus::Unknown => OperationResult::unknown($this->error($data)),
        };
    }

    public function release(string $paymentId): bool
    {
        try {
            return $this->succeeded($this->post(self::CANCEL, [
                'conversationId' => Uuid::v4(),
                'paymentId' => $paymentId,
                'ip' => $this->clientIp,
            ]));
        } catch (TransportError) {
            return false;
        }
    }

    public function status(string $paymentId): PaymentStatus
    {
        try {
            $data = $this->post(self::PAYMENT, ['conversationId' => Uuid::v4(), 'paymentId' => $paymentId]);
        } catch (TransportError) {
            return PaymentStatus::Unknown;
        }

        if (
            !$this->succeeded($data)
            || !$this->isSigned($data, self::SIGNED_PAYMENT)
            || $this->text($data, 'paymentId') !== $paymentId
        ) {
            return PaymentStatus::Unknown;
        }
        if (($data['paymentStatus'] ?? null) === 'FAILURE') {
            return PaymentStatus::Declined;
        }

        return match (str_replace('_', '', $this->text($data, 'phase'))) {
            'PREAUTH' => PaymentStatus::Authenticated,
            'POSTAUTH', 'AUTH' => PaymentStatus::Captured,
            default => PaymentStatus::Unknown,
        };
    }

    public function refund(string $paymentId, Money $amount, string $idempotencyKey): OperationResult
    {
        try {
            $previous = $this->findRefund($paymentId, $idempotencyKey);
            if ($previous !== null) {
                return $previous;
            }

            $data = $this->post(self::REFUND, [
                'conversationId' => $idempotencyKey,
                'paymentId' => $paymentId,
                'price' => $amount->toDecimal(),
                'currency' => $amount->currency,
                'ip' => $this->clientIp,
            ]);
        } catch (TransportError $e) {
            return OperationResult::unknown($e->getMessage());
        }

        if ($this->succeeded($data)) {
            return $this->isSigned($data, self::SIGNED_REFUND)
                && $this->text($data, 'paymentId') === $paymentId
                && $this->amount($data, 'price')?->equals($amount)
                    ? OperationResult::approved()
                    : OperationResult::unknown('İade yanıtı doğrulanamadı.');
        }

        return $this->failure($data, match ($this->text($data, 'errorCode')) {
            '10223' => 'requires_day_end',
            '10245' => 'refund_exceeds_payment',
            // iyzico iadeyi mağazanın iyzico bakiyesinden yapar. Bakiye yetmezse iade de iptal de reddedilir.
            '5117' => 'merchant_balance_insufficient',
            default => 'refund_declined',
        });
    }

    /**
     * Bu anahtarla daha önce yapılmış iadeyi iyzico'nun raporunda arar.
     *
     * @return OperationResult|null Böyle bir iade yoksa null
     * @throws TransportError
     */
    private function findRefund(string $paymentId, string $key): ?OperationResult
    {
        $data = $this->send('GET', self::REPORT, '?' . http_build_query(['paymentId' => $paymentId]));
        if (!$this->succeeded($data)) {
            return OperationResult::unknown('Önceki iadeler sorulamadı: ' . $this->error($data));
        }

        foreach ($data['payments'] ?? [] as $payment) {
            foreach ($payment['itemTransactions'] ?? [] as $item) {
                foreach ($item['refunds'] ?? [] as $refund) {
                    if (($refund['refundConversationId'] ?? null) === $key) {
                        return (int) ($refund['refundStatus'] ?? 0) === 1
                            ? OperationResult::approved()
                            : OperationResult::unknown('Önceki iade henüz sonuçlanmamış.');
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws TransportError
     */
    private function post(string $path, array $payload): array
    {
        return $this->send('POST', $path, body: json_encode(
            ['locale' => 'tr', ...$payload],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    /**
     * @return array<string, mixed>
     * @throws TransportError
     */
    private function send(string $method, string $path, string $query = '', string $body = ''): array
    {
        $random = bin2hex(random_bytes(8));
        // Sorgu dizesi imzaya girmez.
        $signature = hash_hmac('sha256', $random . $path . $body, $this->config->secret);
        $credentials = "apiKey:{$this->config->merchantId}&randomKey:{$random}&signature:{$signature}";

        $response = $this->http->send($method, rtrim($this->config->baseUrl, '/') . $path . $query, [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Authorization' => 'IYZWSv2 ' . base64_encode($credentials),
            'x-iyzi-rnd' => $random,
        ], $body);

        $data = $response->json();
        if (!is_string($data['status'] ?? null)) {
            throw new TransportError("iyzico beklenmeyen yanıt verdi: HTTP {$response->status}");
        }

        return $data;
    }

    /** @return array<string, string> */
    private function address(Address $address): array
    {
        return [
            'contactName' => $address->name,
            'address' => $address->line,
            'city' => $address->city,
            'country' => $address->country,
            'zipCode' => $address->zipCode,
        ];
    }

    /** @param array<string, mixed> $data */
    private function succeeded(array $data): bool
    {
        return ($data['status'] ?? null) === 'success';
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $fields
     */
    private function isSigned(array $data, array $fields): bool
    {
        $values = array_map(fn (string $field): string => match ($field) {
            // İmzada tutarların sonundaki sıfırlar atılır: 10.50 -> 10.5, 10.00 -> 10
            'price', 'paidPrice' => rtrim(rtrim($this->amount($data, $field)?->toDecimal() ?? '', '0'), '.'),
            default => $this->text($data, $field),
        }, $fields);

        return hash_equals(hash_hmac('sha256', implode(':', $values), $this->config->secret), $this->text($data, 'signature'));
    }

    /** @param array<string, mixed> $data */
    private function amount(array $data, string $field): ?Money
    {
        if (!is_numeric($data[$field] ?? null)) {
            return null;
        }
        try {
            return Money::fromDecimal(number_format((float) $data[$field], 2, '.', ''), $this->text($data, 'currency'));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** @param array<string, mixed> $data */
    private function text(array $data, string $field): string
    {
        return is_scalar($data[$field] ?? null) ? (string) $data[$field] : '';
    }

    /**
     * Banka kaynaklı hataların kodu 10000 ile başlar. Diğerleri istek, hesap veya ağ sorunudur.
     *
     * @param array<string, mixed> $data
     */
    private function isBankError(array $data): bool
    {
        $code = $this->text($data, 'errorCode');

        return preg_match('/^10\d{3}$/', $code) === 1 && !in_array($code, self::UNCERTAIN_ERRORS, true);
    }

    /** @param array<string, mixed> $data */
    private function failure(array $data, string $reason): OperationResult
    {
        return in_array($this->text($data, 'errorCode'), self::UNCERTAIN_ERRORS, true)
            ? OperationResult::unknown($this->error($data))
            : OperationResult::declined($reason);
    }

    /**
     * Kayıp, çalıntı ve riskli kartlarda asıl neden bilerek söylenmez, iyzico da böyle öneriyor.
     *
     * @param array<string, mixed> $data
     */
    private function declineReason(array $data): string
    {
        return match ($this->text($data, 'errorCode')) {
            '10051' => 'insufficient_funds',
            '10054', '10229' => 'card_expired',
            '10084', '10212' => 'invalid_cvv',
            default => 'declined',
        };
    }

    /** @param array<string, mixed> $data */
    private function error(array $data): string
    {
        return trim($this->text($data, 'errorCode') . ' ' . $this->text($data, 'errorMessage')) ?: 'bilinmeyen yanıt';
    }
}
