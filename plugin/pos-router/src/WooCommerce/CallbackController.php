<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use PosRouter\Core\Attempt;
use PosRouter\Core\AttemptState;
use PosRouter\Core\InvalidCallback;
use PosRouter\Core\Money;
use PosRouter\Provider\ProviderUnavailable;
use WC_Order;

/**
 * Bankanın 3D Secure sonucunu gönderdiği adres.
 *
 * İstek başka siteden POST ile geldiği için tarayıcı oturum çerezlerini göndermeyebilir (SameSite=Lax).
 * Bu yüzden çereze hiç güvenilmez, yalnızca bankanın imzasına bakılır.
 *
 * Adresin kendisi de imzalıdır. Bazı sağlayıcılarda sonucu öğrenmek için dışarıya istek yapılır,
 * rastgele gelen isteklerin bunu tetiklemesi ve sipariş kilidini tutması istenmez.
 */
final readonly class CallbackController
{
    public const ENDPOINT = 'pos_router_callback';

    public function __construct(private Plugin $plugin, private Reconciler $reconciler)
    {
    }

    public static function url(string $providerId, string $orderId): string
    {
        return add_query_arg(
            ['provider' => $providerId, 'order' => $orderId, 'sig' => self::signature($providerId, $orderId)],
            WC()->api_request_url(self::ENDPOINT),
        );
    }

    private static function signature(string $providerId, string $orderId): string
    {
        return wp_hash("pos-router-callback|{$providerId}|{$orderId}", 'auth', 'sha256');
    }

    public function handle(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification -- istek bankadan gelir, imzası doğrulanır
        $providerId = sanitize_key(wp_unslash($_GET['provider'] ?? ''));
        $orderId = (string) absint($_GET['order'] ?? 0);
        $signature = sanitize_key(wp_unslash($_GET['sig'] ?? ''));
        $fields = wp_unslash($_POST);
        // phpcs:enable

        try {
            if (!hash_equals(self::signature($providerId, $orderId), $signature)) {
                throw new InvalidCallback('Dönüş adresinin imzası geçersiz.');
            }
            $attempt = $this->process($orderId, $providerId, $fields);
        } catch (InvalidCallback $e) {
            $this->reject($e->getMessage(), $orderId);
        } catch (ProviderUnavailable $e) {
            $this->askToRetry($e->getMessage(), $orderId, $fields);
        }

        wp_safe_redirect($this->nextPage($orderId, $attempt), 303);
        exit;
    }

    /** @param array<string, mixed> $fields */
    private function process(string $orderId, string $providerId, array $fields): Attempt
    {
        $flow = $this->plugin->flow(beforeCapture: fn (string $id) => $this->reconciler->schedule($id));

        // Çekim ve sipariş güncellemesi aynı kilitte: ikinci bir dönüş yarım kalmış siparişi göremez.
        return $this->plugin->store()->withLock($orderId, function () use ($flow, $orderId, $providerId, $fields): Attempt {
            if (!wc_get_order((int) $orderId) instanceof WC_Order) {
                throw new InvalidCallback('Sipariş bulunamadı.');
            }

            $attempt = $flow->handleCallback($orderId, $providerId, $fields, static function () use ($orderId): ?Money {
                $order = wc_get_order((int) $orderId);

                return $order->needs_payment() ? OrderAmount::of($order) : null;
            });

            (new OrderUpdater($this->plugin->router()))->apply(wc_get_order((int) $orderId), $attempt);

            return $attempt;
        });
    }

    private function nextPage(string $orderId, Attempt $attempt): string
    {
        $order = wc_get_order((int) $orderId);

        return $attempt->state === AttemptState::Declined && $order->needs_payment()
            ? add_query_arg('pos_router_error', $attempt->reason ?? 'declined', $order->get_checkout_payment_url(true))
            : $order->get_checkout_order_received_url();
    }

    /**
     * Sonuç şu an öğrenilemiyor. Müşteri aynı dönüşü tekrar gönderebilir, ikinci çekim yapılmaz.
     *
     * @param array<string, mixed> $fields
     */
    private function askToRetry(string $reason, string $orderId, array $fields): never
    {
        wc_get_logger()->warning("Ödeme sonucu öğrenilemedi: {$reason}", ['source' => 'pos-router', 'order' => $orderId]);

        $inputs = '';
        foreach (array_filter($fields, is_string(...)) as $name => $value) {
            $inputs .= sprintf('<input type="hidden" name="%s" value="%s">', esc_attr((string) $name), esc_attr($value));
        }
        wp_die(
            '<h1>Ödeme sonucunuz henüz gelmedi</h1>'
            . '<p>Yeniden ödeme yapmayın. Birkaç saniye bekleyip sonucu tekrar kontrol edin.</p>'
            . "<form method=\"post\">{$inputs}<button class=\"button button-large\">Sonucu kontrol et</button></form>",
            'Ödeme sonucu bekleniyor',
            ['response' => 503],
        );
        exit;
    }

    /** Sipariş anahtarını sızdırmamak için geçersiz istek hiçbir sipariş sayfasına yönlendirilmez. */
    private function reject(string $reason, string $orderId): never
    {
        wc_get_logger()->warning("Banka dönüşü reddedildi: {$reason}", ['source' => 'pos-router', 'order' => $orderId]);
        wp_die(
            'Ödeme sonucu doğrulanamadı. Siparişinizin durumunu "Hesabım" sayfasından veya size gelen e-postadan kontrol edin.',
            'Ödeme doğrulanamadı',
            ['response' => 400],
        );
        exit;
    }
}
