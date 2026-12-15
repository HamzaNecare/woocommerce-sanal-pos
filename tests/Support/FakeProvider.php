<?php

declare(strict_types=1);

namespace PosRouter\Tests\Support;

use PosRouter\Core\Money;
use PosRouter\Core\ProviderConfig;
use PosRouter\Core\RateTable;
use PosRouter\Provider\OperationResult;
use PosRouter\Provider\PaymentStatus;
use PosRouter\Provider\PosProvider;
use PosRouter\Provider\ProviderUnavailable;
use PosRouter\Provider\Session;
use PosRouter\Provider\SessionRequest;
use PosRouter\Provider\ThreeDSecureResult;

/** Davranışı testten ayarlanan sanal POS. */
final class FakeProvider implements PosProvider
{
    public bool $down = false;
    public bool $authenticated = true;
    public int $installments = 1;
    public OperationResult $captureResult;
    public OperationResult $refundResult;
    public PaymentStatus $status = PaymentStatus::Unknown;

    public int $sessions = 0;

    /** @var list<string> */
    public array $captureKeys = [];

    /** @var list<Money> */
    public array $capturedAmounts = [];

    /** @var list<string> */
    public array $refundKeys = [];

    /** @var list<string> Blokesi kaldırılan ödemeler */
    public array $released = [];

    private ?SessionRequest $lastRequest = null;

    public function __construct(
        private readonly string $id,
        private readonly string $ownRates = '1=1.50,3=2.00',
        private readonly string $otherRates = '1=2.50',
        private readonly string $ownBin = '45000001',
    ) {
        $this->captureResult = OperationResult::approved();
        $this->refundResult = OperationResult::approved();
    }

    public function config(): ProviderConfig
    {
        return new ProviderConfig(
            $this->id,
            $this->id,
            'http://bank.test',
            'merchant',
            'secret',
            [$this->ownBin],
            RateTable::parse($this->ownRates),
            RateTable::parse($this->otherRates),
        );
    }

    public function hosted(): bool
    {
        return false;
    }

    public function createSession(SessionRequest $request): Session
    {
        if ($this->down) {
            throw new ProviderUnavailable('down');
        }
        $this->sessions++;
        $this->lastRequest = $request;

        return new Session("{$this->id}-{$this->sessions}", "http://bank.test/pay/{$this->sessions}", hosted: false);
    }

    /** Alanlar verilmezse son açılan oturumun başarılı dönüşünü üretir. */
    public function verifyCallback(array $fields): ThreeDSecureResult
    {
        $reference = $fields['reference'] ?? "{$this->id}-{$this->sessions}";

        return new ThreeDSecureResult(
            reference: $reference,
            authenticated: $this->authenticated,
            reason: $this->authenticated ? null : '3ds_failed',
            paymentId: "payment-{$reference}",
            orderId: $fields['order_id'] ?? $this->lastRequest->orderId,
            amount: new Money($fields['amount'] ?? $this->lastRequest->amount->minor),
            installments: $this->installments,
            fundsHeld: $this->authenticated,
        );
    }

    public function release(string $paymentId): bool
    {
        $this->released[] = $paymentId;

        return true;
    }

    public function capture(string $paymentId, Money $amount, string $idempotencyKey): OperationResult
    {
        $this->captureKeys[] = $idempotencyKey;
        $this->capturedAmounts[] = $amount;

        return $this->captureResult;
    }

    public function status(string $paymentId): PaymentStatus
    {
        return $this->status;
    }

    public function refund(string $paymentId, Money $amount, string $idempotencyKey): OperationResult
    {
        $this->refundKeys[] = $idempotencyKey;

        return $this->refundResult;
    }
}
