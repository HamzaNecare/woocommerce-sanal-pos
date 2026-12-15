<?php

declare(strict_types=1);

namespace PosRouter\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PosRouter\Core\Attempt;
use PosRouter\Core\AttemptState;
use PosRouter\Core\Bin;
use PosRouter\Core\InstallmentPlan;
use PosRouter\Core\InvalidCallback;
use PosRouter\Core\Money;
use PosRouter\Core\PaymentFlow;
use PosRouter\Core\Router;
use PosRouter\Provider\Outcome;
use PosRouter\Provider\ProviderUnavailable;
use PosRouter\Provider\Session;
use PosRouter\Provider\SessionRequest;
use PosRouter\Tests\Support\BankServer;
use PosRouter\Tests\Support\Customers;
use PosRouter\Tests\Support\InMemoryStore;

/** Eklenti ile sahte banka gerçek HTTP üzerinden konuşur. */
final class MockBankTest extends TestCase
{
    private const GOOD_CARD = '4500000100000006';
    private const POOR_CARD = '4500000100000014';
    private const OTHER_BANK_CARD = '4111111111111111';

    private static BankServer $bank;
    private InMemoryStore $store;
    private PaymentFlow $flow;

    public static function setUpBeforeClass(): void
    {
        self::$bank = BankServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$bank->stop();
    }

    protected function setUp(): void
    {
        self::$bank->mode('normal');
        $this->store = new InMemoryStore();
        $this->flow = new PaymentFlow(
            new Router([self::$bank->provider()]),
            $this->store,
            static function (): void {
            },
        );
    }

    public function testFullPaymentAndPartialRefund(): void
    {
        $fields = $this->payWithCard(self::GOOD_CARD, 3);

        self::assertSame(AttemptState::Captured, $this->bankReturns($fields)->state);
        self::assertSame(Outcome::Approved, $this->flow->refund('7', new Money(4000))->outcome);
        self::assertSame(Outcome::Approved, $this->flow->refund('7', new Money(6000))->outcome);
        self::assertSame('refund_exceeds_payment', $this->flow->refund('7', new Money(1))->reason);
    }

    public function testInsufficientFundsIsDeclinedAtCapture(): void
    {
        $attempt = $this->bankReturns($this->payWithCard(self::POOR_CARD));

        self::assertSame(AttemptState::Declined, $attempt->state);
        self::assertSame('insufficient_funds', $attempt->reason);
    }

    public function testLostCaptureResponseIsResolvedWithoutASecondCharge(): void
    {
        $fields = $this->payWithCard(self::GOOD_CARD);

        self::$bank->mode('capture_lost');
        self::assertSame(AttemptState::Unknown, $this->bankReturns($fields)->state);

        self::$bank->mode('normal');
        self::assertSame(AttemptState::Captured, $this->flow->reconcile('7')->state);
    }

    public function testBankThatIsDownDuringCaptureIsRetriedLater(): void
    {
        $fields = $this->payWithCard(self::GOOD_CARD);

        self::$bank->mode('down');
        self::assertSame(AttemptState::Unknown, $this->bankReturns($fields)->state);
        self::assertSame(AttemptState::Unknown, $this->flow->reconcile('7')->state);

        self::$bank->mode('normal');
        self::assertSame(AttemptState::Captured, $this->flow->reconcile('7')->state);
    }

    #[DataProvider('tamperedFields')]
    public function testTamperedCallbackIsRejected(string $name, string $value): void
    {
        $fields = $this->payWithCard(self::GOOD_CARD);

        $this->expectException(InvalidCallback::class);
        $this->expectExceptionMessage('imzası geçersiz');
        $this->bankReturns([...$fields, $name => $value]);
    }

    /** @return array<string, array{string, string}> */
    public static function tamperedFields(): array
    {
        return [
            'tutar' => ['amount', '1'],
            'sipariş' => ['order_id', '8'],
            'sonuç' => ['status', 'declined'],
            'imza' => ['signature', str_repeat('0', 64)],
        ];
    }

    public function testThreeWrongCodesFailAuthentication(): void
    {
        $session = $this->start(1);
        $this->submitCard($session, self::GOOD_CARD);
        $this->submitCode($session, '000000');
        $this->submitCode($session, '000000');
        $html = $this->submitCode($session, '000000');

        self::assertSame('3ds_failed', $this->bankReturns(BankServer::returnFields($html))->reason);
    }

    #[DataProvider('rejectedCards')]
    public function testBankRejectsTheCard(string $number, int $installments, string $reason): void
    {
        $html = $this->submitCard($this->start($installments), $number);

        self::assertSame($reason, $this->bankReturns(BankServer::returnFields($html))->reason);
    }

    /** @return array<string, array{string, int, string}> */
    public static function rejectedCards(): array
    {
        return [
            'test kartı değil' => ['4242424242424242', 1, 'not_a_test_card'],
            'başka bankanın kartına taksit' => [self::OTHER_BANK_CARD, 3, 'installment_not_allowed'],
        ];
    }

    public function testWrongSecretCannotOpenASession(): void
    {
        $this->expectException(ProviderUnavailable::class);
        $this->expectExceptionMessage('invalid_signature');
        self::$bank->provider('wrong-secret')->createSession(
            new SessionRequest('key', '7', new Money(10000), 1, 'http://shop.test/callback', Customers::sample()),
        );
    }

    public function testRepeatedRefundKeyRefundsOnlyOnce(): void
    {
        $this->bankReturns($this->payWithCard(self::GOOD_CARD));
        $paymentId = $this->store->current('7')->paymentId;
        $provider = self::$bank->provider();
        $key = bin2hex(random_bytes(8));

        self::assertSame(Outcome::Approved, $provider->refund($paymentId, new Money(100), $key)->outcome);
        self::assertSame(Outcome::Approved, $provider->refund($paymentId, new Money(100), $key)->outcome);
        self::assertSame(Outcome::Unknown, $provider->refund($paymentId, new Money(200), $key)->outcome);
        // İlk iki çağrı tek iade sayıldıysa geriye tam 99,00 TL kalır.
        self::assertSame(Outcome::Approved, $provider->refund($paymentId, new Money(9900), $key . '-2')->outcome);
    }

    private function start(int $installments): Session
    {
        return $this->flow->start(
            '7',
            new InstallmentPlan(new Money(10000), $installments, new Money(0)),
            new Bin('45000001'),
            Customers::sample(),
            static fn (): string => 'http://shop.test/callback',
        );
    }

    private function submitCard(Session $session, string $number): string
    {
        return self::$bank->submit($session->url, [
            'card_number' => $number,
            'exp_month' => '12',
            'exp_year' => (string) ((int) gmdate('Y') + 2),
            'cvv' => '000',
        ]);
    }

    private function submitCode(Session $session, string $code): string
    {
        return self::$bank->submit($session->url . '/3ds', ['code' => $code, 'action' => 'confirm']);
    }

    /** @return array<string, string> */
    private function payWithCard(string $number, int $installments = 1): array
    {
        $session = $this->start($installments);
        $this->submitCard($session, $number);

        return BankServer::returnFields($this->submitCode($session, '123456'));
    }

    /** @param array<string, string> $fields */
    private function bankReturns(array $fields): Attempt
    {
        return $this->flow->handleCallback('7', 'mock', $fields, static fn (): Money => new Money(10000));
    }
}
