<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use Exception;
use InvalidArgumentException;
use PosRouter\Core\RateTable;
use PosRouter\Core\SurchargeTable;
use PosRouter\Provider\IyzicoProvider;
use PosRouter\Provider\Outcome;
use WC_Order;
use WC_Payment_Gateway;
use WP_Error;

/** WooCommerce ödeme yöntemi: ayar ekranı, kart formu sayfası ve iade. */
final class Gateway extends WC_Payment_Gateway
{
    public function __construct()
    {
        $this->id = Plugin::GATEWAY_ID;
        $this->method_title = 'POS Router';
        $this->method_description = 'Karta ve taksit sayısına göre en düşük komisyonlu sanal POS\'u seçer.';
        $this->has_fields = false;
        $this->supports = ['products', 'refunds'];

        $this->init_form_fields();
        $this->init_settings();
        $this->title = (string) $this->get_option('title');
        $this->description = (string) $this->get_option('description');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('woocommerce_receipt_' . $this->id, [$this, 'renderCardForm']);
        add_action('wp_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    public function init_form_fields(): void
    {
        $fields = [
            'enabled' => ['title' => 'Durum', 'type' => 'checkbox', 'label' => 'Kartla ödemeyi aç', 'default' => 'no'],
            'title' => ['title' => 'Başlık', 'type' => 'text', 'default' => 'Banka veya kredi kartı'],
            'description' => [
                'title' => 'Açıklama',
                'type' => 'textarea',
                'default' => 'Kart bilgilerinizi bir sonraki adımda gireceksiniz.',
            ],
            'surcharges' => [
                'title' => 'Vade farkı (%)',
                'type' => 'surcharge_table',
                'default' => '',
                'description' => 'Taksitte müşteriden alınan ek oran. Örnek: 6=5.00, 9=7.50. Yazılmayan taksitler vade farksız olur.',
            ],
            'show_plans' => [
                'title' => 'Taksit tablosu',
                'type' => 'checkbox',
                'label' => 'Ürün sayfasında göster',
                'default' => 'yes',
            ],
        ];

        foreach (Settings::BANKS as $i => $bank) {
            $fields += [
                "{$bank}_heading" => ['title' => ($i + 1) . '. sanal POS', 'type' => 'title'],
                "{$bank}_enabled" => ['title' => 'Durum', 'type' => 'checkbox', 'label' => 'Bu sanal POS\'u kullan', 'default' => 'no'],
                "{$bank}_label" => ['title' => 'Banka adı', 'type' => 'text', 'default' => ''],
                "{$bank}_url" => ['title' => 'API adresi', 'type' => 'url', 'default' => ''],
                "{$bank}_merchant" => ['title' => 'Üye iş yeri no', 'type' => 'text', 'default' => ''],
                "{$bank}_secret" => ['title' => 'Gizli anahtar', 'type' => 'password', 'default' => ''],
                "{$bank}_bins" => [
                    'title' => 'Bankanın kart BIN\'leri',
                    'type' => 'text',
                    'default' => '',
                    'description' => 'Virgülle ayırın. Örnek: 45000001, 45000002',
                ],
                "{$bank}_own_rates" => [
                    'title' => 'Kendi kartlarında komisyon (%)',
                    'type' => 'rate_table',
                    'default' => '',
                    'description' => 'Taksit=oran. Örnek: 1=1.79, 3=2.50, 6=4.10',
                ],
                "{$bank}_other_rates" => [
                    'title' => 'Diğer kartlarda komisyon (%)',
                    'type' => 'rate_table',
                    'default' => '',
                    'description' => 'Genelde yalnızca tek çekim. Örnek: 1=2.29',
                ],
            ];
        }

        $this->form_fields = $fields + [
            'iyzico_heading' => [
                'title' => 'iyzico',
                'type' => 'title',
                'description' => 'Müşteri kartını iyzico\'nun ödeme sayfasında girer. Ön provizyon kullanıldığı için yalnızca tek çekim yapılır.',
            ],
            'iyzico_enabled' => ['title' => 'Durum', 'type' => 'checkbox', 'label' => 'iyzico\'yu kullan', 'default' => 'no'],
            'iyzico_url' => [
                'title' => 'API adresi',
                'type' => 'url',
                'default' => IyzicoProvider::SANDBOX_URL,
                'description' => 'iyzico\'nun deneme ortamı.',
            ],
            'iyzico_api_key' => ['title' => 'API anahtarı', 'type' => 'text', 'default' => ''],
            'iyzico_secret' => ['title' => 'Gizli anahtar', 'type' => 'password', 'default' => ''],
            'iyzico_rate' => [
                'title' => 'Komisyon (%)',
                'type' => 'single_rate',
                'default' => '',
                'description' => 'Tek çekim oranı. Örnek: 2.99',
            ],
        ];
    }

    /**
     * WooCommerce bu metodu "rate_table" türündeki alanlar için çağırır, alttakiler de aynı şekilde.
     *
     * @throws Exception Hatalı değer kaydedilmez, panelde bu mesaj görünür.
     */
    public function validate_rate_table_field(string $key, ?string $value): string
    {
        return $this->validated($key, $value, RateTable::parse(...));
    }

    /** @throws Exception */
    public function validate_single_rate_field(string $key, ?string $value): string
    {
        return $this->validated($key, $value, static fn (string $rate) => $rate === '' ?: RateTable::parse("1={$rate}"));
    }

    /** @throws Exception */
    public function validate_surcharge_table_field(string $key, ?string $value): string
    {
        return $this->validated($key, $value, SurchargeTable::parse(...));
    }

    /** @throws Exception */
    private function validated(string $key, ?string $value, callable $parse): string
    {
        $value = sanitize_text_field(wp_unslash((string) $value));
        try {
            $parse($value);
        } catch (InvalidArgumentException $e) {
            throw new Exception(esc_html($this->form_fields[$key]['title'] . ': ' . $e->getMessage()));
        }

        return $value;
    }

    public function is_available(): bool
    {
        return parent::is_available()
            && get_woocommerce_currency() === 'TRY'
            && Settings::load()->providers() !== [];
    }

    /** @return array{result: string, redirect: string} */
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);

        return ['result' => 'success', 'redirect' => $order->get_checkout_payment_url(true)];
    }

    public function process_refund($order_id, $amount = null, $reason = ''): bool|WP_Error
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order || $amount === null) {
            return new WP_Error('pos_router_refund', 'İade tutarı eksik.');
        }

        $money = OrderAmount::from($amount, $order->get_currency());
        $result = Plugin::instance()->flow()->refund((string) $order_id, $money);

        return match ($result->outcome) {
            Outcome::Approved => true,
            Outcome::Declined => new WP_Error('pos_router_refund', Messages::refund($result->reason)),
            Outcome::Unknown => new WP_Error(
                'pos_router_refund',
                'Bankadan yanıt gelmedi. Aynı tutarla yeniden deneyin, müşteriye iki kez iade yapılmaz.',
            ),
        };
    }

    public function enqueueAssets(): void
    {
        if (!is_checkout_pay_page()) {
            return;
        }

        $plugin = Plugin::instance();
        wp_enqueue_style('pos-router-card-form', $plugin->assetUrl('card-form.css'), [], Plugin::VERSION);
        wp_enqueue_script('pos-router-card-form', $plugin->assetUrl('card-form.js'), [], Plugin::VERSION, ['in_footer' => true]);
    }

    /** @param int|string $orderId */
    public function renderCardForm($orderId): void
    {
        $order = wc_get_order($orderId);
        if (!$order instanceof WC_Order) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- yalnızca sabit bir mesaj seçer
        $error = isset($_GET['pos_router_error']) ? sanitize_key(wp_unslash($_GET['pos_router_error'])) : null;
        $api = rest_url(RestApi::NAMESPACE);
        $total = OrderAmount::of($order)->format();

        require __DIR__ . '/../../templates/card-form.php';
    }
}
