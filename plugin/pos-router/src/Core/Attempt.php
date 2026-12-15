<?php

declare(strict_types=1);

namespace PosRouter\Core;

/** Bir siparişin tek bir bankadaki ödeme denemesi. */
final readonly class Attempt
{
    public function __construct(
        public string $id,
        public string $orderId,
        public string $providerId,
        /** Oturum kimliği. Banka dönüşü bununla eşleştirilir. */
        public string $reference,
        /** Karttan çekilecek toplam, vade farkı dahil */
        public Money $amount,
        public int $installments,
        /** Toplamın içindeki vade farkı. Sipariş tutarına ancak çekimden sonra eklenir. */
        public Money $surcharge,
        public AttemptState $state = AttemptState::Started,
        public ?string $reason = null,
        /** Çekim ve iadede kullanılan kimlik. Bazı bankalar bunu ancak müşteri onayından sonra verir. */
        public ?string $paymentId = null,
        public ?PendingRefund $pendingRefund = null,
    ) {
    }

    public function withState(AttemptState $state, ?string $reason = null): self
    {
        return $this->copy($state, $reason, $this->paymentId, $this->pendingRefund);
    }

    public function withPaymentId(string $paymentId): self
    {
        return $this->copy($this->state, $this->reason, $paymentId, $this->pendingRefund);
    }

    public function withPendingRefund(?PendingRefund $refund): self
    {
        return $this->copy($this->state, $this->reason, $this->paymentId, $refund);
    }

    private function copy(AttemptState $state, ?string $reason, ?string $paymentId, ?PendingRefund $refund): self
    {
        return new self(
            $this->id,
            $this->orderId,
            $this->providerId,
            $this->reference,
            $this->amount,
            $this->installments,
            $this->surcharge,
            $state,
            $reason,
            $paymentId,
            $refund,
        );
    }

    /** @return array<string, scalar|null> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->orderId,
            'provider_id' => $this->providerId,
            'reference' => $this->reference,
            'payment_id' => $this->paymentId,
            'amount' => $this->amount->minor,
            'currency' => $this->amount->currency,
            'installments' => $this->installments,
            'surcharge' => $this->surcharge->minor,
            'state' => $this->state->value,
            'reason' => $this->reason,
            'refund_key' => $this->pendingRefund?->key,
            'refund_amount' => $this->pendingRefund?->minor,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['id'],
            (string) $data['order_id'],
            (string) $data['provider_id'],
            (string) $data['reference'],
            new Money((int) $data['amount'], (string) $data['currency']),
            (int) $data['installments'],
            new Money((int) $data['surcharge'], (string) $data['currency']),
            AttemptState::from((string) $data['state']),
            isset($data['reason']) ? (string) $data['reason'] : null,
            isset($data['payment_id']) ? (string) $data['payment_id'] : null,
            isset($data['refund_key'], $data['refund_amount'])
                ? new PendingRefund((string) $data['refund_key'], (int) $data['refund_amount'])
                : null,
        );
    }
}
