<?php

declare(strict_types=1);

namespace PosRouter\Tests\Sandbox;

use PHPUnit\Framework\TestCase;
use PosRouter\Core\Money;
use PosRouter\Core\ProviderConfig;
use PosRouter\Core\RateTable;
use PosRouter\Core\Uuid;
use PosRouter\Http\CurlHttpClient;
use PosRouter\Provider\IyzicoProvider;
use PosRouter\Provider\Outcome;
use PosRouter\Provider\PaymentStatus;
use PosRouter\Provider\ProviderUnavailable;
use PosRouter\Provider\SessionRequest;
use PosRouter\Tests\Support\Customers;

/**
 * Gerçek iyzico sandbox'ına bağlanır. .env dosyasında IYZICO_API_KEY ve IYZICO_SECRET_KEY yoksa atlanır.
 *
 * Ödeme sayfasındaki kart adımı tarayıcı gerektirdiği için burada ön provizyon doğrudan API ile açılır.
 * Kart, iyzico'nun yayımladığı test kartıdır.
 */
final class IyzicoSandboxTest extends TestCase
{
    private string $apiKey;
    private string $secret;
    private IyzicoProvider $iyzico;

    protected function setUp(): void
    {
        $this->apiKey = (string) getenv('IYZICO_API_KEY');
        $this->secret = (string) getenv('IYZICO_SECRET_KEY');
        if (!str_starts_with($this->apiKey, 'sandbox-') || !str_starts_with($this->secret, 'sandbox-')) {
            self::markTestSkipped('iyzico sandbox anahtarı yok.');
        }

        $rates = RateTable::parse('1=2.00');
        $this->iyzico = new IyzicoProvider(
            new ProviderConfig('iyzico', 'iyzico', IyzicoProvider::SANDBOX_URL, $this->apiKey, $this->secret, [], $rates, $rates),
            new CurlHttpClient(timeoutMs: 30000),
            '127.0.0.1',
        );
    }

    public function testOpensAPaymentPage(): void
    {
        $session = $this->iyzico->createSession(new SessionRequest(
            Uuid::v4(),
            '7',
            new Money(125050),
            1,
            'http://localhost:8080/wc-api/pos_router_callback/?provider=iyzico&order=7',
            Customers::sample(),
        ));

        self::assertNotSame('', $session->reference);
        self::assertStringEndsWith('.iyzipay.com', (string) parse_url($session->url, PHP_URL_HOST));

        // Kart henüz girilmedi, sonuç ne onay ne ret sayılmalı.
        $this->expectException(ProviderUnavailable::class);
        $this->iyzico->verifyCallback(['token' => $session->reference]);
    }

    public function testCapturesAndRefundsAPreauthorizedPayment(): void
    {
        $paymentId = $this->preauthorize('100.50');
        self::assertSame(PaymentStatus::Authenticated, $this->iyzico->status($paymentId));

        self::assertSame(Outcome::Approved, $this->iyzico->capture($paymentId, new Money(10050), Uuid::v4())->outcome);
        self::assertSame(PaymentStatus::Captured, $this->iyzico->status($paymentId));
        self::assertSame(Outcome::Approved, $this->iyzico->capture($paymentId, new Money(10050), Uuid::v4())->outcome);

        $key = Uuid::v4();
        $first = $this->iyzico->refund($paymentId, new Money(6000), $key);
        if ($first->reason === 'merchant_balance_insufficient') {
            // iyzico iadeyi mağazanın bakiyesinden yapar. Yeni açılmış sandbox hesabında bakiye olmayabilir.
            self::markTestSkipped('Sandbox hesabının bakiyesi iade için yetersiz (iyzico 5117).');
        }
        self::assertSame(Outcome::Approved, $first->outcome);
        self::assertSame(Outcome::Approved, $this->iyzico->refund($paymentId, new Money(6000), $key)->outcome);
        // Aynı anahtar tek iade sayıldıysa kalan 40,50 TL iade edilebilir.
        self::assertSame(Outcome::Approved, $this->iyzico->refund($paymentId, new Money(4050), Uuid::v4())->outcome);
    }

    public function testReleasesAPreauthorizedPayment(): void
    {
        $paymentId = $this->preauthorize('100.50');

        self::assertTrue($this->iyzico->release($paymentId));
        self::assertNotSame(PaymentStatus::Captured, $this->iyzico->status($paymentId));
    }

    private function preauthorize(string $price): string
    {
        $address = ['contactName' => 'Deniz Örnek', 'address' => 'Deneme Mah.', 'city' => 'Antalya', 'country' => 'TR'];
        $path = '/payment/preauth';
        $body = json_encode([
            'locale' => 'tr',
            'conversationId' => Uuid::v4(),
            'price' => $price,
            'paidPrice' => $price,
            'currency' => 'TRY',
            'installment' => 1,
            'basketId' => '7',
            'paymentCard' => [
                'cardHolderName' => 'Deniz Örnek',
                'cardNumber' => '5528790000000008',
                'expireMonth' => '12',
                'expireYear' => (string) ((int) gmdate('Y') + 2),
                'cvc' => '123',
            ],
            'buyer' => [
                'id' => '7',
                'name' => 'Deniz',
                'surname' => 'Örnek',
                'identityNumber' => '11111111111',
                'email' => 'musteri@example.com',
                'registrationAddress' => 'Deneme Mah.',
                'city' => 'Antalya',
                'country' => 'TR',
                'ip' => '127.0.0.1',
            ],
            'billingAddress' => $address,
            'basketItems' => [['id' => '7', 'name' => 'Sipariş', 'category1' => 'Sipariş', 'itemType' => 'VIRTUAL', 'price' => $price]],
        ], JSON_THROW_ON_ERROR);

        $random = bin2hex(random_bytes(8));
        $signature = hash_hmac('sha256', $random . $path . $body, $this->secret);
        $response = (new CurlHttpClient(timeoutMs: 30000))->send('POST', IyzicoProvider::SANDBOX_URL . $path, [
            'Content-Type' => 'application/json',
            'Authorization' => 'IYZWSv2 ' . base64_encode("apiKey:{$this->apiKey}&randomKey:{$random}&signature:{$signature}"),
            'x-iyzi-rnd' => $random,
        ], $body)->json();

        self::assertSame('success', $response['status'] ?? null, $response['errorMessage'] ?? 'yanıt okunamadı');

        return (string) $response['paymentId'];
    }
}
