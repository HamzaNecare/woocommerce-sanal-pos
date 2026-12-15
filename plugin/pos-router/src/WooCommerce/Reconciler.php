<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use PosRouter\Core\AttemptState;
use WC_Order;

/** Sonucu belirsiz kalan çekimleri Action Scheduler ile bankaya yeniden sorar. */
final readonly class Reconciler
{
    private const HOOK = 'pos_router_reconcile';
    private const GROUP = 'pos-router';

    /** Denemeler arası bekleme, dakika. Hepsi bitince sipariş elle kontrole kalır. */
    private const DELAYS = [1, 2, 5, 15, 60, 180, 720];

    public function __construct(private Plugin $plugin)
    {
    }

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'run'], 10, 2);
    }

    /** Çekimden hemen önce çağrılır: PHP çekim sırasında çökse bile kontrol planlanmış olur. */
    public function schedule(string $orderId, int $try = 0): void
    {
        as_schedule_single_action(time() + self::DELAYS[$try] * MINUTE_IN_SECONDS, self::HOOK, [$orderId, $try], self::GROUP);
    }

    public function run(string $orderId, int $try): void
    {
        $this->plugin->store()->withLock($orderId, function () use ($orderId, $try): void {
            if (!wc_get_order((int) $orderId) instanceof WC_Order) {
                return;
            }

            $attempt = $this->plugin->flow()->reconcile($orderId);
            if ($attempt === null) {
                return;
            }

            $order = wc_get_order((int) $orderId);
            (new OrderUpdater($this->plugin->router()))->apply($order, $attempt);

            if (!in_array($attempt->state, [AttemptState::Capturing, AttemptState::Unknown], true)) {
                return;
            }
            if (isset(self::DELAYS[$try + 1])) {
                $this->schedule($orderId, $try + 1);
            } else {
                $order->add_order_note('Çekimin sonucu bankadan öğrenilemedi. Bankanın panelinden elle kontrol edin.');
            }
        });
    }
}
