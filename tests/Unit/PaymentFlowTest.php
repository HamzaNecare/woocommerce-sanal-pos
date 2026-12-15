<?php

declare(strict_types=1);

namespace PosRouter\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PosRouter\Core\Attempt;
use PosRouter\Core\AttemptState;
use PosRouter\Core\Bin;
use PosRouter\Core\InstallmentPlan;
use PosRouter\Core\InvalidCallback;
use PosRouter\Core\Money;
use PosRouter\Core\NoProviderAvailable;
use PosRouter\Core\PaymentBlocked;
use PosRouter\Core\PaymentFlow;
use PosRouter\Core\Router;
use PosRouter\Provider\OperationResult;
use PosRouter\Provider\Outcome;
use PosRouter\Provider\PaymentStatus;
use PosRouter\Provider\Session;
use PosRouter\Tests\Support\Customers;
use PosRouter\Tests\Support\FakeProvider;
use PosRouter\Tests\Support\InMemoryStore;

final class PaymentFlowTest extends TestCase
{
    private FakeProvider $cheap;
    private FakeProvider $expensive;
    private InMemoryStore $store;
    private PaymentFlow $flow;
    private ?Money $total;
    private Money $surcharge;

    protected function setUp(): void
    {
        $this->cheap = new FakeProvider('cheap', ownRates: '1=1.00');
        $this->expensive = new FakeProvider('expensive', ownRates: '1=2.00');
        $this->store = new InMemoryStore();
        $this->flow = new PaymentFlow(
            new Router([$this->expensive, $this->cheap]),
            $this->store,
            static function (): void {
            },
        );
        $this->total = new Money(10000);
        $this->surcharge = new Money(0);
    }

    public function testStartsAtTheCheapestProvider(): void
    {
        $this->start();

        self::assertSame('cheap', $this->store->current('7')->providerId);
        self::assertSame(0, $this->expensive->sessions);
    }

    public function testFallsBackWhenTheSessionCannotBeOpened(): void
    {
        $this->cheap->down = true;
        $this->start();

        self::assertSame('expensive', $this->store->current('7')->providerId);
    }

    public function testFailsWhenEveryProviderIsDown(): void
    {
        $this->cheap->down = $this->expensive->down = true;

        $this->expectException(NoProviderAvailable::class);
        $this->start();
    }

    public function testCapturesAfterSuccessfulAuthentication(): void
    {
        $this->start();

        self::assertSame(AttemptState::Captured, $this->bankReturns()->state);
        self::assertSame(
            [AttemptState::Started, AttemptState::Capturing, AttemptState::Captured],
            $this->store->history,
        );
    }

    public function testRepeatedCallbackDoesNotCaptureTwice(): void
    {
        $this->start();
        $this->bankReturns();

        self::assertSame(AttemptState::Captured, $this->bankReturns()->state);
        self::assertCount(1, $this->cheap->captureKeys);
    }

    public function testFailedAuthenticationNeverCaptures(): void
    {
        $this->start();
        $this->cheap->authenticated = false;

        self::assertSame('3ds_failed', $this->bankReturns()->reason);
        self::assertSame([], $this->cheap->captureKeys);
    }

    public function testUnknownCaptureBlocksEveryNewPayment(): void
    {
        $this->start();
        $this->cheap->captureResult = OperationResult::unknown('timeout');
        self::assertSame(AttemptState::Unknown, $this->bankReturns()->state);

        try {
            $this->start();
            self::fail('Sonucu belirsiz çekimden sonra yeni ödeme başlamamalı.');
        } catch (PaymentBlocked) {
            self::assertSame(0, $this->expensive->sessions);
        }
    }

    public function testDeclinedCaptureAllowsRetry(): void
    {
        $this->start();
        $this->cheap->captureResult = OperationResult::declined('insufficient_funds');
        $this->bankReturns();
        $this->start();

        self::assertSame(AttemptState::Started, $this->store->current('7')->state);
    }

    public function testReconcileConfirmsACaptureWhoseResponseWasLost(): void
    {
        $this->start();
        $this->cheap->captureResult = OperationResult::unknown('timeout');
        $this->bankReturns();

        $this->cheap->status = PaymentStatus::Captured;

        self::assertSame(AttemptState::Captured, $this->flow->reconcile('7')->state);
        self::assertCount(1, $this->cheap->captureKeys);
    }

    public function testReconcileRetriesWithTheSameKeyWhenTheBankNeverGotTheRequest(): void
    {
        $this->start();
        $this->cheap->captureResult = OperationResult::unknown('timeout');
        $this->bankReturns();

        $this->cheap->status = PaymentStatus::Authenticated;
        $this->cheap->captureResult = OperationResult::approved();

        self::assertSame(AttemptState::Captured, $this->flow->reconcile('7')->state);
        self::assertCount(2, $this->cheap->captureKeys);
        self::assertCount(1, array_unique($this->cheap->captureKeys));
    }

    public function testReconcileKeepsWaitingWhileTheBankIsUnreachable(): void
    {
        $this->start();
        $this->cheap->captureResult = OperationResult::unknown('timeout');
        $this->bankReturns();

        self::assertSame(AttemptState::Unknown, $this->flow->reconcile('7')->state);
    }

    public function testOldSessionCannotBeCapturedAfterANewOneStarts(): void
    {
        $this->start();
        $this->start();

        try {
            $this->bankReturns(['reference' => 'cheap-1']);
            self::fail('Eski oturum çekilmemeli.');
        } catch (InvalidCallback) {
            self::assertSame([], $this->cheap->captureKeys);
            self::assertSame(['payment-cheap-1'], $this->cheap->released);
        }
    }

    public function testRejectsCallbackOfAnotherOrder(): void
    {
        $this->start();

        $this->expectException(InvalidCallback::class);
        $this->bankReturns(['order_id' => '8']);
    }

    public function testRejectsCallbackWithADifferentAmount(): void
    {
        $this->start();

        $this->expectException(InvalidCallback::class);
        $this->bankReturns(['amount' => 1]);
    }

    public function testDoesNotCaptureWhenTheOrderTotalChangedMeanwhile(): void
    {
        $this->start();
        $this->total = new Money(20000);

        self::assertSame('order_changed', $this->bankReturns()->reason);
        self::assertSame([], $this->cheap->captureKeys);
        self::assertSame(['payment-cheap-1'], $this->cheap->released);
    }

    public function testChargesTheOrderTotalPlusTheSurcharge(): void
    {
        $this->surcharge = new Money(500);
        $this->start();

        $attempt = $this->bankReturns();
        self::assertSame(AttemptState::Captured, $attempt->state);
        self::assertEquals([new Money(10500)], $this->cheap->capturedAmounts);
        self::assertEquals($attempt, Attempt::fromArray($attempt->toArray()));
    }

    public function testSurchargeDoesNotHideAChangedOrderTotal(): void
    {
        $this->surcharge = new Money(500);
        $this->start();
        // Sipariş tutarı tam vade farkı kadar değişse bile eski onayla çekim yapılmaz.
        $this->total = new Money(10500);

        self::assertSame('order_changed', $this->bankReturns()->reason);
        self::assertSame([], $this->cheap->captureKeys);
    }

    public function testDoesNotCaptureWhenTheInstallmentsChanged(): void
    {
        $this->start();
        $this->cheap->installments = 3;

        self::assertSame('installment_changed', $this->bankReturns()->reason);
        self::assertSame([], $this->cheap->captureKeys);
        self::assertSame(['payment-cheap-1'], $this->cheap->released);
    }

    public function testDeclinedCaptureReleasesTheHold(): void
    {
        $this->start();
        $this->cheap->captureResult = OperationResult::declined('insufficient_funds');
        $this->bankReturns();

        self::assertSame(['payment-cheap-1'], $this->cheap->released);
    }

    public function testApprovalArrivingAfterADeclineIsReleasedInsteadOfCaptured(): void
    {
        $this->start();
        $this->cheap->authenticated = false;
        $this->bankReturns();
        $this->cheap->authenticated = true;

        self::assertSame(AttemptState::Declined, $this->bankReturns()->state);
        self::assertSame([], $this->cheap->captureKeys);
        self::assertSame(['payment-cheap-1'], $this->cheap->released);
    }

    /** Bloke kaldırmak, çekilmiş ödemeyi iptal etmek demek olabilir. */
    public function testCapturedOrUnknownPaymentIsNeverReleased(): void
    {
        $this->start();
        $this->cheap->captureResult = OperationResult::unknown('timeout');
        $this->bankReturns();
        $this->bankReturns();

        $this->cheap->status = PaymentStatus::Captured;
        $this->flow->reconcile('7');
        $this->bankReturns();

        self::assertSame([], $this->cheap->released);
    }

    public function testDoesNotCaptureWhenTheOrderWasCancelledMeanwhile(): void
    {
        $this->start();
        $this->total = null;

        self::assertSame(AttemptState::Declined, $this->bankReturns()->state);
        self::assertSame([], $this->cheap->captureKeys);
    }

    public function testRefundNeedsACapturedPayment(): void
    {
        $this->start();

        self::assertSame('not_captured', $this->flow->refund('7', new Money(100))->reason);
    }

    public function testUnknownRefundIsRetriedWithTheSameKey(): void
    {
        $this->start();
        $this->bankReturns();

        $this->cheap->refundResult = OperationResult::unknown('timeout');
        $this->flow->refund('7', new Money(100));
        self::assertSame('previous_refund_unknown', $this->flow->refund('7', new Money(200))->reason);

        $this->cheap->refundResult = OperationResult::approved();
        self::assertSame(Outcome::Approved, $this->flow->refund('7', new Money(100))->outcome);
        $this->flow->refund('7', new Money(100));

        [$first, $retry, $separate] = $this->cheap->refundKeys;
        self::assertSame($first, $retry);
        self::assertNotSame($first, $separate);
    }

    private function start(): Session
    {
        return $this->flow->start(
            '7',
            new InstallmentPlan($this->total, 1, $this->surcharge),
            new Bin('45000001'),
            Customers::sample(),
            static fn (string $id): string => "http://shop.test/{$id}",
        );
    }

    /** @param array<string, mixed> $fields */
    private function bankReturns(array $fields = []): Attempt
    {
        return $this->flow->handleCallback('7', 'cheap', $fields, fn (): ?Money => $this->total);
    }
}
