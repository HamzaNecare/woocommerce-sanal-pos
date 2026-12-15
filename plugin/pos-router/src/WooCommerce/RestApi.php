<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use InvalidArgumentException;
use PosRouter\Core\Bin;
use PosRouter\Core\NoProviderAvailable;
use PosRouter\Core\PaymentBlocked;
use PosRouter\Provider\PosProvider;
use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Kart formunun kullandığı uç noktalar. Yetki, siparişin gizli anahtarıyla sağlanır,
 * böylece üye olmadan alışveriş yapan müşteri de ödeyebilir.
 */
final readonly class RestApi
{
    public const NAMESPACE = 'pos-router/v1';

    public function __construct(private Plugin $plugin)
    {
    }

    public function register(): void
    {
        $args = [
            'order' => ['type' => 'integer', 'required' => true],
            'key' => ['type' => 'string', 'required' => true],
            'bin' => ['type' => 'string', 'required' => true, 'pattern' => '^[0-9]{8}$'],
        ];

        register_rest_route(self::NAMESPACE, '/installments', [
            'methods' => 'POST',
            'callback' => [$this, 'installments'],
            'permission_callback' => [$this, 'ownsPayableOrder'],
            'args' => $args,
        ]);
        register_rest_route(self::NAMESPACE, '/session', [
            'methods' => 'POST',
            'callback' => [$this, 'session'],
            'permission_callback' => [$this, 'ownsPayableOrder'],
            'args' => $args + [
                'installments' => ['type' => 'integer', 'required' => true, 'minimum' => 1, 'maximum' => 12],
                // Müşterinin ekranda gördüğü toplam, kuruş
                'total' => ['type' => 'integer', 'required' => true, 'minimum' => 1],
            ],
        ]);
    }

    public function ownsPayableOrder(WP_REST_Request $request): bool|WP_Error
    {
        $order = wc_get_order($request['order']);
        if (
            !$order instanceof WC_Order
            || !hash_equals($order->get_order_key(), $request['key'])
            || $order->get_payment_method() !== Plugin::GATEWAY_ID
        ) {
            return new WP_Error('pos_router_order', 'Sipariş bulunamadı.', ['status' => 404]);
        }

        return $order->needs_payment()
            ? true
            : new WP_Error('pos_router_order', 'Bu sipariş için ödeme beklenmiyor.', ['status' => 409]);
    }

    public function installments(WP_REST_Request $request): WP_REST_Response
    {
        $total = OrderAmount::of(wc_get_order($request['order']));
        $surcharges = Settings::load()->surcharges();
        $router = $this->plugin->router();
        $bin = new Bin($request['bin']);

        return new WP_REST_Response(array_map(static function (int $count) use ($total, $surcharges, $router, $bin): array {
            $plan = $surcharges->plan($total, $count);

            return [
                'count' => $count,
                'label' => $count === 1 ? 'Tek çekim' : sprintf('%d x %s', $count, $plan->monthly()->format()),
                'note' => Messages::plan($plan),
                'total' => $plan->total()->minor,
                'total_label' => $plan->total()->format(),
                'hosted_by' => self::hostedBy($router->rank($bin, $count)[0]),
            ];
        }, $router->installmentsFor($bin)));
    }

    /** Kart bilgisi mağazadaki formda değil sağlayıcının sayfasında girilecekse sağlayıcının adı. */
    private static function hostedBy(PosProvider $provider): ?string
    {
        return $provider->hosted() ? $provider->config()->label : null;
    }

    public function session(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $order = wc_get_order($request['order']);
        $orderId = (string) $order->get_id();

        try {
            $plan = Settings::load()->surcharges()->plan(OrderAmount::of($order), $request['installments']);
            if ($plan->total()->minor !== $request['total']) {
                return new WP_Error('pos_router_total_changed', 'Ödenecek tutar değişti. Yeni tutarı kontrol edip yeniden onaylayın.', ['status' => 409]);
            }

            $session = $this->plugin->flow()->start(
                $orderId,
                $plan,
                new Bin($request['bin']),
                OrderCustomer::of($order),
                static fn (string $providerId): string => CallbackController::url($providerId, $orderId),
            );
        } catch (NoProviderAvailable) {
            return new WP_Error('pos_router_unavailable', 'Bankaya şu an ulaşılamıyor. Birkaç dakika sonra yeniden deneyin.', ['status' => 503]);
        } catch (PaymentBlocked) {
            return new WP_Error('pos_router_blocked', 'Önceki ödemenizin sonucu kontrol ediliyor. Lütfen yeniden ödeme yapmayın.', ['status' => 409]);
        } catch (InvalidArgumentException) {
            return new WP_Error('pos_router_amount', 'Sipariş tutarı okunamadı.', ['status' => 400]);
        }

        return new WP_REST_Response(['url' => $session->url, 'hosted' => $session->hosted]);
    }
}
