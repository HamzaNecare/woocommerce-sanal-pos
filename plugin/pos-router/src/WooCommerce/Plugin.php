<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Closure;
use PosRouter\Core\PaymentFlow;
use PosRouter\Core\Router;

/** Eklentinin parçalarını birbirine ve WordPress'e bağlar. */
final class Plugin
{
    public const GATEWAY_ID = 'pos_router';
    public const VERSION = '0.2.1';

    private static ?self $instance = null;

    private readonly OrderStore $store;
    private readonly Reconciler $reconciler;

    public function __construct(private readonly string $file)
    {
        $this->store = new OrderStore();
        $this->reconciler = new Reconciler($this);
        self::$instance = $this;
    }

    /** WooCommerce ödeme yöntemini kendisi oluşturduğu için eklentiye buradan ulaşır. */
    public static function instance(): self
    {
        return self::$instance ?? throw new \LogicException('Eklenti henüz yüklenmedi.');
    }

    public function register(): void
    {
        add_filter('woocommerce_payment_gateways', static fn (array $gateways): array => [...$gateways, Gateway::class]);
        add_action('rest_api_init', [new RestApi($this), 'register']);
        add_action('woocommerce_api_' . CallbackController::ENDPOINT, [new CallbackController($this, $this->reconciler), 'handle']);
        add_action('woocommerce_blocks_payment_method_type_registration', static function (PaymentMethodRegistry $registry): void {
            $registry->register(new BlocksSupport());
        });
        (new ProductInstallments($this))->register();
        $this->reconciler->register();
    }

    public function router(): Router
    {
        return new Router(Settings::load()->providers());
    }

    /** @param (Closure(string $orderId): void)|null $beforeCapture Çekim isteği gönderilmeden hemen önce çalışır */
    public function flow(?Closure $beforeCapture = null): PaymentFlow
    {
        return new PaymentFlow(
            $this->router(),
            $beforeCapture === null ? $this->store : $this->store->notifying($beforeCapture),
            static function (string $message, array $context): void {
                wc_get_logger()->info($message, ['source' => 'pos-router', ...$context]);
            },
        );
    }

    public function store(): OrderStore
    {
        return $this->store;
    }

    public function assetUrl(string $name): string
    {
        return plugins_url("assets/{$name}", $this->file);
    }
}
