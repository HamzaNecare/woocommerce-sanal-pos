<?php

declare(strict_types=1);

namespace PosRouter\Tests\Unit;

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
use PosRouter\Provider\PaymentStatus;
use PosRouter\Provider\ProviderUnavailable;
use PosRouter\Provider\Session;
use PosRouter\Provider\SessionRequest;
use PosRouter\Tests\Support\Customers;
use PosRouter\Tests\Support\FakeIyzico;
use PosRouter\Tests\Support\InMemoryStore;

final class IyzicoProviderTest extends TestCase
{
    private const START = '/payment/iyzipos/checkoutform/initialize/preauth/ecom';
    private const RESULT = '/payment/iyzipos/checkoutform/auth/ecom/detail';
    private const CAPTURE = '/payment/postauth';
    private const CANCEL = '/payment/cancel';
    private const REFUND = '/v2/payment/refund';
    private const REPORT = '/v2/reporting/payment/details';

    private FakeIyzico $iyzico;
    private InMemoryStore $store;
    private PaymentFlow $flow;

    /** Siparişin güncel tutarı, iptal edildiyse null */
    private ?Money $total;

    protected function setUp(): void
    {
        $this->iyzico = new FakeIyzico();
        $this->store = new InMemoryStore();
        $this->total = new Money(125050);
        $this->flow = new PaymentFlow(new Router([$this->iyzico->provider()]), $this->store, static function (): void {
        });
    }

    /** iyzico belgesindeki yayımlanmış imza örneği (docs.iyzico.com, Response Signature Validation). */
    public function testVerifiesTheDocumentedSignatureExample(): void
    {
        $provider = $this->iyzico->provider('sandbox-qaIiLIxhjMgx3LSKIVvp6j17NunHOFtD');
        $this->iyzico->cannedResponse = [
            'status' => 'success',
            'paymentId' => '22416032',
            'currency' => 'TRY',
            'basketId' => 'basketId',
            'conversationId' => 'conversationId',
            'paidPrice' => 10.50,
            'price' => 10.50,
            'phase' => 'PRE_AUTH',
            'signature' => '836c3a6c8db86c81043f2ca74edb13518b54a813f454f8dd762f0dd658610173',
        ];
        self::assertSame(PaymentStatus::Authenticated, $provider->status('22416032'));

        $this->iyzico->cannedResponse['paidPrice'] = 10.51;
        self::assertSame(PaymentStatus::Unknown, $provider->status('22416032'));
    }

    public function testSendsTheCustomerToTheHostedPage(): void
    {
        $session = $this->start();

        self::assertTrue($session->hosted);
        self::assertSame('https://iyzico.test/pay?token=token-1', $session->url);

        [$request] = $this->iyzico->payloadsOf(self::START);
        self::assertSame('1250.50', $request['price']);
        self::assertSame(['1250.50'], array_column($request['basketItems'], 'price'));
        self::assertSame([1], $request['enabledInstallments']);
        self::assertSame('203.0.113.7', $request['buyer']['ip']);
        self::assertSame('VIRTUAL', $request['basketItems'][0]['itemType']);
        self::assertArrayNotHasKey('shippingAddress', $request);
    }

    public function testShippedOrderSendsTheShippingAddress(): void
    {
        $this->iyzico->provider()->createSession(
            new SessionRequest('key', '7', new Money(10000), 1, 'http://shop.test', Customers::sample(shipped: true)),
        );

        [$request] = $this->iyzico->payloadsOf(self::START);
        self::assertSame('PHYSICAL', $request['basketItems'][0]['itemType']);
        self::assertSame('Antalya', $request['shippingAddress']['city']);
    }

    public function testWrongSecretCannotOpenASession(): void
    {
        $this->expectException(ProviderUnavailable::class);
        $this->iyzico->provider('wrong')->createSession(
            new SessionRequest('key', '7', new Money(10000), 1, 'http://shop.test', Customers::sample()),
        );
    }

    public function testCapturesThePreauthorizedPayment(): void
    {
        $this->pay();

        self::assertSame(AttemptState::Captured, $this->customerReturns()->state);
        self::assertSame('1001', $this->store->current('7')->paymentId);
        self::assertSame('POST_AUTH', $this->iyzico->payments['token-1']['phase']);
        self::assertSame([], $this->iyzico->payloadsOf(self::CANCEL));
    }

    public function testReleasesTheHoldWhenTheOrderWasCancelledMeanwhile(): void
    {
        $this->pay();
        $this->total = null;

        self::assertSame('order_changed', $this->customerReturns()->reason);
        self::assertSame([], $this->iyzico->payloadsOf(self::CAPTURE));
        self::assertSame('CANCELLED', $this->iyzico->payments['token-1']['phase']);
    }

    public function testReleasesTheHoldOfAnAbandonedSession(): void
    {
        $this->start();
        $this->start();
        $this->iyzico->customerPays('token-1');

        try {
            $this->customerReturns('token-1');
            self::fail('Eski oturum çekilmemeli.');
        } catch (InvalidCallback) {
            self::assertSame('CANCELLED', $this->iyzico->payments['token-1']['phase']);
            self::assertSame([], $this->iyzico->payloadsOf(self::CAPTURE));
        }
    }

    public function testPaymentUnderFraudReviewIsNotCaptured(): void
    {
        $this->pay(['fraudStatus' => 0]);

        self::assertSame(AttemptState::Declined, $this->customerReturns()->state);
        self::assertSame('CANCELLED', $this->iyzico->payments['token-1']['phase']);
    }

    #[DataProvider('declines')]
    public function testExplainsWhyTheBankDeclined(string $code, string $reason): void
    {
        $this->pay(['paymentStatus' => 'FAILURE', 'errorCode' => $code]);

        self::assertSame($reason, $this->customerReturns()->reason);
        self::assertSame([], $this->iyzico->payloadsOf(self::CAPTURE));
    }

    /** @return array<string, array{string, string}> */
    public static function declines(): array
    {
        return [
            'limit yetersiz' => ['10051', 'insufficient_funds'],
            'süresi geçmiş' => ['10054', 'card_expired'],
            'CVC hatalı' => ['10084', 'invalid_cvv'],
            'çalıntı kartın nedeni söylenmez' => ['10043', 'declined'],
        ];
    }

    public function testUnfinishedOrUnreachableResultChangesNothingAndCanBeRetried(): void
    {
        $this->start();
        foreach ([null, self::RESULT] as $this->iyzico->unreachable) {
            try {
                $this->customerReturns();
                self::fail('Sonuç bilinmeden işlem yapılmamalı.');
            } catch (ProviderUnavailable) {
                self::assertSame(AttemptState::Started, $this->store->current('7')->state);
            }
        }

        $this->iyzico->unreachable = null;
        $this->iyzico->customerPays('token-1');
        self::assertSame(AttemptState::Captured, $this->customerReturns()->state);
    }

    public function testRejectsAResultWithAnInvalidSignature(): void
    {
        $this->iyzico->cannedResponse = [
            'status' => 'success', 'paymentStatus' => 'SUCCESS', 'token' => 'token-1', 'paymentId' => '1', 'basketId' => '7',
            'paidPrice' => 1250.5, 'price' => 1250.5, 'currency' => 'TRY', 'fraudStatus' => 1, 'signature' => str_repeat('0', 64),
        ];

        $this->expectException(InvalidCallback::class);
        $this->iyzico->provider()->verifyCallback(['token' => 'token-1']);
    }

    public function testRejectsACallbackWithoutAToken(): void
    {
        $this->expectException(InvalidCallback::class);
        $this->iyzico->provider()->verifyCallback([]);
    }

    public function testLostCaptureResponseIsResolvedWithoutASecondCapture(): void
    {
        $this->pay();
        $this->iyzico->loseResponseOf = self::CAPTURE;
        self::assertSame(AttemptState::Unknown, $this->customerReturns()->state);

        $this->iyzico->loseResponseOf = null;
        self::assertSame(AttemptState::Captured, $this->flow->reconcile('7')->state);
        self::assertCount(1, $this->iyzico->payloadsOf(self::CAPTURE));
    }

    public function testRepeatedCaptureTrustsThePaymentStatusInsteadOfTheError(): void
    {
        $this->pay();
        $this->customerReturns();

        self::assertSame(Outcome::Approved, $this->iyzico->provider()->capture('1001', $this->total, 'again')->outcome);
    }

    #[DataProvider('captureErrors')]
    public function testSeparatesDeclinesFromUncertainErrors(string $code, AttemptState $state, int $releases): void
    {
        $this->pay(['captureError' => $code]);

        self::assertSame($state, $this->customerReturns()->state);
        self::assertCount($releases, $this->iyzico->payloadsOf(self::CANCEL));
    }

    /** @return array<string, array{string, AttemptState, int}> */
    public static function captureErrors(): array
    {
        return [
            'banka reddetti' => ['10005', AttemptState::Declined, 1],
            'bankada zaman aşımı' => ['10219', AttemptState::Unknown, 0],
        ];
    }

    public function testLostRefundResponseIsNotRefundedTwice(): void
    {
        $this->pay();
        $this->customerReturns();

        $this->iyzico->loseResponseOf = self::REFUND;
        self::assertSame(Outcome::Unknown, $this->flow->refund('7', new Money(5000))->outcome);

        $this->iyzico->loseResponseOf = null;
        self::assertSame(Outcome::Approved, $this->flow->refund('7', new Money(5000))->outcome);
        self::assertCount(1, $this->iyzico->refunds);

        self::assertSame(Outcome::Approved, $this->flow->refund('7', new Money(5000))->outcome);
        self::assertCount(2, $this->iyzico->refunds);
    }

    public function testRefundIsDeclinedWhenMerchantBalanceIsTooLow(): void
    {
        $this->pay();
        $this->customerReturns();
        $this->iyzico->refundError = '5117';

        $result = $this->flow->refund('7', new Money(5000));

        self::assertSame(Outcome::Declined, $result->outcome);
        self::assertSame('merchant_balance_insufficient', $result->reason);
    }

    public function testDoesNotRefundWhenEarlierRefundsCannotBeChecked(): void
    {
        $this->pay();
        $this->customerReturns();
        $this->iyzico->unreachable = self::REPORT;

        self::assertSame(Outcome::Unknown, $this->flow->refund('7', new Money(5000))->outcome);
        self::assertSame([], $this->iyzico->payloadsOf(self::REFUND));
    }

    private function start(): Session
    {
        return $this->flow->start(
            '7',
            new InstallmentPlan(new Money(125050), 1, new Money(0)),
            new Bin('55287900'),
            Customers::sample(),
            static fn (): string => 'http://shop.test',
        );
    }

    /** @param array<string, mixed> $changes */
    private function pay(array $changes = []): void
    {
        $this->start();
        $this->iyzico->customerPays('token-1', $changes);
    }

    private function customerReturns(string $token = 'token-1'): Attempt
    {
        return $this->flow->handleCallback('7', 'iyzico', ['token' => $token], fn (): ?Money => $this->total);
    }
}
