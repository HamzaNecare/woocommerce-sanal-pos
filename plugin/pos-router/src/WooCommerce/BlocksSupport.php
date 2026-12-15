<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/** Ödeme yöntemini blok tabanlı ödeme sayfasında gösterir. */
final class BlocksSupport extends AbstractPaymentMethodType
{
    protected $name = Plugin::GATEWAY_ID;

    public function initialize(): void
    {
        $this->settings = get_option('woocommerce_' . $this->name . '_settings', []);
    }

    public function is_active(): bool
    {
        $gateway = WC()->payment_gateways()->payment_gateways()[$this->name] ?? null;

        return $gateway !== null && $gateway->is_available();
    }

    /** @return list<string> */
    public function get_payment_method_script_handles(): array
    {
        wp_register_script(
            'pos-router-blocks',
            Plugin::instance()->assetUrl('blocks.js'),
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'],
            Plugin::VERSION,
            ['in_footer' => true],
        );

        return ['pos-router-blocks'];
    }

    /** @return array<string, mixed> */
    public function get_payment_method_data(): array
    {
        return [
            'title' => $this->get_setting('title'),
            'description' => $this->get_setting('description'),
            'supports' => ['products'],
        ];
    }
}
