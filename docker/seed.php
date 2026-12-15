<?php
/** Örnek mağaza: TL, iki ürün ve iki sahte banka. */

foreach (
    [
        'woocommerce_currency' => 'TRY',
        'woocommerce_currency_pos' => 'right_space',
        'woocommerce_price_thousand_sep' => '.',
        'woocommerce_price_decimal_sep' => ',',
        'woocommerce_default_country' => 'TR:TR07',
        'woocommerce_enable_guest_checkout' => 'yes',
        'woocommerce_coming_soon' => 'no',
        'woocommerce_onboarding_profile' => ['skipped' => true],
        'blogname' => 'Deneme Mağazası',
    ] as $name => $value
) {
    update_option($name, $value);
}

WC_Install::create_pages();

foreach ([['Seramik Kupa', '249.90'], ['Filtre Kahve 1 kg', '1250.00']] as [$name, $price]) {
    $product = new WC_Product_Simple();
    $product->set_name($name);
    $product->set_regular_price($price);
    $product->set_virtual(true);
    $product->set_status('publish');
    $product->save();
}

update_option('woocommerce_pos_router_settings', [
    'enabled' => 'yes',
    'title' => 'Banka veya kredi kartı',
    'description' => 'Kart bilgilerinizi bir sonraki adımda gireceksiniz.',
    'surcharges' => '6=5.00, 9=7.50',
    'show_plans' => 'yes',
    'bank_a_enabled' => 'yes',
    'bank_a_label' => 'Mavi Banka',
    'bank_a_url' => 'http://bank-a:8080',
    'bank_a_merchant' => 'demo-shop',
    'bank_a_secret' => getenv('BANK_A_SECRET'),
    'bank_a_bins' => '45000001',
    'bank_a_own_rates' => '1=1.49, 3=2.40, 6=4.10',
    'bank_a_other_rates' => '1=2.49',
    'bank_b_enabled' => 'yes',
    'bank_b_label' => 'Yeşil Banka',
    'bank_b_url' => 'http://bank-b:8080',
    'bank_b_merchant' => 'demo-shop',
    'bank_b_secret' => getenv('BANK_B_SECRET'),
    'bank_b_bins' => '54000002',
    'bank_b_own_rates' => '1=1.59, 3=2.60, 9=5.90',
    'bank_b_other_rates' => '1=2.29',
]);
