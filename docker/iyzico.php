<?php
/** .env dosyasındaki iyzico sandbox anahtarlarını mağaza ayarlarına yazar. Anahtar yoksa hiçbir şeye dokunmaz. */

$key = (string) getenv('IYZICO_API_KEY');
$secret = (string) getenv('IYZICO_SECRET_KEY');
if ($key === '' || $secret === '') {
    return;
}
if (!str_starts_with($key, 'sandbox-') || !str_starts_with($secret, 'sandbox-')) {
    WP_CLI::warning('iyzico açılmadı: bu deneme mağazasında yalnızca "sandbox-" ile başlayan anahtarlar kullanılabilir.');

    return;
}

update_option('woocommerce_pos_router_settings', [
    ...get_option('woocommerce_pos_router_settings', []),
    'iyzico_enabled' => 'yes',
    'iyzico_url' => 'https://sandbox-api.iyzipay.com',
    'iyzico_api_key' => $key,
    'iyzico_secret' => $secret,
    'iyzico_rate' => '1.99',
]);
WP_CLI::log('iyzico sandbox açık.');
