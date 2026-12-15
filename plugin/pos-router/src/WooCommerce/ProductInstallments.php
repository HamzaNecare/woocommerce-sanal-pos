<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use PosRouter\Core\InstallmentPlan;
use PosRouter\Core\Money;
use WC_Product;

/**
 * Ürün sayfasındaki taksit tablosu. Müşterinin kartı henüz bilinmediği için her taksidin
 * yanında hangi bankaların kartlarında geçerli olduğu yazar.
 */
final readonly class ProductInstallments
{
    public function __construct(private Plugin $plugin)
    {
    }

    public function register(): void
    {
        add_action('woocommerce_after_add_to_cart_form', [$this, 'render']);
        add_filter('woocommerce_available_variation', [$this, 'addToVariation'], 10, 3);
    }

    public function render(): void
    {
        global $product;
        if (!$product instanceof WC_Product || !$product->is_type(['simple', 'variable']) || !Settings::load()->showsPlans()) {
            return;
        }

        wp_enqueue_style('pos-router-installments', $this->plugin->assetUrl('installments.css'), [], Plugin::VERSION);
        if ($product->is_type('simple')) {
            echo $this->table($product); // phpcs:ignore WordPress.Security.EscapeOutput -- şablonda kaçışlanır
            return;
        }

        // Seçenekli üründe fiyat seçime göre değişir, tabloyu installments.js yerleştirir.
        wp_enqueue_script(
            'pos-router-installments',
            $this->plugin->assetUrl('installments.js'),
            ['wc-add-to-cart-variation'],
            Plugin::VERSION,
            ['in_footer' => true],
        );
        echo '<div data-pos-router-plans></div>';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function addToVariation(array $data, WC_Product $parent, WC_Product $variation): array
    {
        return $data + ['pos_router_plans' => Settings::load()->showsPlans() ? $this->table($variation) : ''];
    }

    private function table(WC_Product $product): string
    {
        $price = wc_get_price_including_tax($product);
        $cards = $this->plugin->router()->cardsByInstallments();
        if ((float) $price <= 0 || array_diff(array_keys($cards), [1]) === []) {
            return '';
        }

        $total = OrderAmount::from($price, get_woocommerce_currency());
        $surcharges = Settings::load()->surcharges();
        $plans = array_map(static fn (int $count): InstallmentPlan => $surcharges->plan($total, $count), array_keys($cards));
        $lowest = new Money(min(array_map(static fn (InstallmentPlan $plan): int => $plan->monthly()->minor, $plans)));

        ob_start();
        require __DIR__ . '/../../templates/product-installments.php';

        return (string) ob_get_clean();
    }
}
