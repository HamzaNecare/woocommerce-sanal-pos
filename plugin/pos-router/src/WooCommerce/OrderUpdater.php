<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use PosRouter\Core\Attempt;
use PosRouter\Core\AttemptState;
use PosRouter\Core\Router;
use WC_Order;
use WC_Order_Item_Fee;

/** Ödeme denemesinin sonucunu sipariş durumuna yansıtır. Tekrar çalıştırmak güvenlidir. */
final readonly class OrderUpdater
{
    private const SURCHARGE_META = '_pos_router_attempt';

    public function __construct(private Router $router)
    {
    }

    public function apply(WC_Order $order, Attempt $attempt): void
    {
        match ($attempt->state) {
            AttemptState::Captured => $this->complete($order, $attempt),
            AttemptState::Capturing, AttemptState::Unknown => $this->hold($order, $attempt),
            AttemptState::Declined => $this->fail($order, $attempt),
            AttemptState::Started => null,
        };
    }

    private function complete(WC_Order $order, Attempt $attempt): void
    {
        if ($order->is_paid()) {
            return;
        }

        $this->addSurcharge($order, $attempt);
        $order->add_order_note(sprintf(
            '%s üzerinden %s çekildi (%s).',
            $this->label($attempt),
            $attempt->amount->format(),
            $attempt->installments === 1 ? 'tek çekim' : $attempt->installments . ' taksit',
        ));
        $order->payment_complete($attempt->paymentId);
    }

    /**
     * Vade farkını siparişe ücret satırı olarak ekler, böylece sipariş tutarı çekilen tutara eşit olur.
     * Ödeme tamamlanmadan eklenmez: müşteri vazgeçip tek çekimi seçebilir.
     */
    private function addSurcharge(WC_Order $order, Attempt $attempt): void
    {
        if ($attempt->surcharge->minor === 0) {
            return;
        }
        foreach ($order->get_fees() as $fee) {
            if ($fee->get_meta(self::SURCHARGE_META) === $attempt->id) {
                return;
            }
        }

        $fee = new WC_Order_Item_Fee();
        $fee->set_name(sprintf('Vade farkı (%d taksit)', $attempt->installments));
        $fee->set_tax_status('none');
        $fee->set_amount($attempt->surcharge->toDecimal());
        $fee->set_total($attempt->surcharge->toDecimal());
        $fee->add_meta_data(self::SURCHARGE_META, $attempt->id, true);

        $order->set_total(OrderAmount::of($order)->plus($attempt->surcharge)->toDecimal());
        $order->add_item($fee);
        $order->save();
    }

    private function hold(WC_Order $order, Attempt $attempt): void
    {
        if ($order->needs_payment()) {
            $order->update_status('on-hold', sprintf(
                '%s çekimi onaylamadı ama reddetmedi de. Sonuç otomatik olarak sorulacak, siparişi yeniden ödetmeyin.',
                $this->label($attempt),
            ));
        }
    }

    private function fail(WC_Order $order, Attempt $attempt): void
    {
        if ($order->has_status(['pending', 'on-hold'])) {
            $order->update_status('failed', sprintf('%s: %s', $this->label($attempt), Messages::decline($attempt->reason)));
        }
    }

    private function label(Attempt $attempt): string
    {
        return $this->router->provider($attempt->providerId)?->config()->label ?? $attempt->providerId;
    }
}
