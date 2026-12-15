<?php
/**
 * Plugin Name:          POS Router for WooCommerce
 * Description:          Birden fazla sanal POS'u tek ödeme yönteminde toplar, karta göre en düşük komisyonlu olanı seçer.
 * Version:              0.2.1
 * Requires at least:    6.5
 * Requires PHP:         8.2
 * Requires Plugins:     woocommerce
 * Author:               Hamza Necare
 * License:              GPL-2.0-or-later
 * Text Domain:          pos-router
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

spl_autoload_register(static function (string $class): void {
    $prefix = 'PosRouter\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

add_action('before_woocommerce_init', static function (): void {
    foreach (['custom_order_tables', 'cart_checkout_blocks'] as $feature) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility($feature, __FILE__, true);
    }
});

add_action('plugins_loaded', static function (): void {
    if (class_exists('WooCommerce')) {
        (new \PosRouter\WooCommerce\Plugin(__FILE__))->register();
    }
});
