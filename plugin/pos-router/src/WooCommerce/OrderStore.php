<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use Closure;
use PosRouter\Core\Attempt;
use PosRouter\Core\AttemptState;
use PosRouter\Core\AttemptStore;
use RuntimeException;
use WC_Order;

/** Ödeme denemesini sipariş kaydında saklar, kilit için MySQL GET_LOCK kullanır. */
final readonly class OrderStore implements AttemptStore
{
    private const META_KEY = '_pos_router_attempt';
    private const LOCK_TIMEOUT_SECONDS = 30;

    /** @param (Closure(string): void)|null $beforeCapture */
    public function __construct(private ?Closure $beforeCapture = null)
    {
    }

    /** @param Closure(string $orderId): void $beforeCapture */
    public function notifying(Closure $beforeCapture): self
    {
        return new self($beforeCapture);
    }

    public function current(string $orderId): ?Attempt
    {
        $order = $this->order($orderId);
        // Kilidi beklerken başka bir istek kaydı değiştirmiş olabilir, önbelleği atla.
        $order->read_meta_data(true);
        $data = json_decode((string) $order->get_meta(self::META_KEY), true);

        return is_array($data) ? Attempt::fromArray($data) : null;
    }

    public function save(Attempt $attempt): void
    {
        $order = $this->order($attempt->orderId);
        $order->read_meta_data(true);
        $order->update_meta_data(self::META_KEY, (string) wp_json_encode($attempt->toArray()));
        $order->save_meta_data();

        if ($attempt->state === AttemptState::Capturing && $this->beforeCapture !== null) {
            ($this->beforeCapture)($attempt->orderId);
        }
    }

    public function withLock(string $orderId, callable $work): mixed
    {
        global $wpdb;

        $name = 'pos_router_' . md5(DB_NAME . $wpdb->prefix . $orderId);
        if ($wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, self::LOCK_TIMEOUT_SECONDS)) !== '1') {
            throw new RuntimeException("Sipariş kilidi alınamadı: {$orderId}");
        }

        try {
            return $work();
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    private function order(string $orderId): WC_Order
    {
        $order = wc_get_order((int) $orderId);

        return $order instanceof WC_Order ? $order : throw new RuntimeException("Sipariş bulunamadı: {$orderId}");
    }
}
