<?php
/**
 * Çalışan mağaza ve bankalar üzerinde uçtan uca test.
 *
 *   docker compose exec worker wp eval-file /docker/e2e.php
 *
 * Müşterinin tarayıcısını taklit eder: oturum aç, kartı bankaya gönder, SMS kodunu gir,
 * bankanın ürettiği formu mağazaya geri gönder.
 */

const CARD_A = '4500000100000006';
const CARD_A_NO_LIMIT = '4500000100000014';

/** Konteynerin içinden "localhost" adresleri farklıdır, istekleri doğru servise yönlendirir. */
function e2e_url(string $url): string
{
    return strtr($url, [
        rtrim(home_url(), '/') => 'http://shop',
        'http://localhost:' . (getenv('BANK_A_PORT') ?: '8091') => 'http://bank-a:8080',
        'http://localhost:' . (getenv('BANK_B_PORT') ?: '8092') => 'http://bank-b:8080',
    ]);
}

function e2e_request(string $url, array $fields, bool $json = false): CurlHandle
{
    $curl = curl_init(e2e_url($url));
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json ? json_encode($fields) : http_build_query($fields),
        CURLOPT_HTTPHEADER => array_filter([
            $json ? 'Content-Type: application/json' : null,
            str_starts_with(e2e_url($url), 'http://shop') ? 'Host: ' . wp_parse_url(home_url(), PHP_URL_HOST) . ':' . wp_parse_url(home_url(), PHP_URL_PORT) : null,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
    ]);

    return $curl;
}

/** @return array{status: int, location: string, body: string} */
function e2e_result(CurlHandle $curl, string $body): array
{
    return [
        'status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'location' => (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL),
        'body' => $body,
    ];
}

function e2e_post(string $url, array $fields, bool $json = false): array
{
    $curl = e2e_request($url, $fields, $json);

    return e2e_result($curl, (string) curl_exec($curl));
}

/** Aynı isteği iki kez, aynı anda gönderir. */
function e2e_post_twice(string $url, array $fields): array
{
    $multi = curl_multi_init();
    $handles = [e2e_request($url, $fields), e2e_request($url, $fields)];
    array_walk($handles, static fn (CurlHandle $h) => curl_multi_add_handle($multi, $h));
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.1);
    } while ($running > 0);

    return array_map(static fn (CurlHandle $h) => e2e_result($h, (string) curl_multi_getcontent($h)), $handles);
}

function e2e_bank_mode(string $bank, string $mode): void
{
    e2e_post("http://{$bank}:8080/_test/mode", ['mode' => $mode]);
}

/** Süreç içi önbelleği boşaltır: sipariş başka bir PHP sürecinde değişti. */
function e2e_order(int $id): WC_Order
{
    wp_cache_flush();

    return wc_get_order($id);
}

function e2e_new_order(): WC_Order
{
    $product = wc_get_products(['limit' => 1, 'name' => 'Filtre Kahve 1 kg'])[0];
    $order = wc_create_order();
    $order->add_product($product);
    $order->set_payment_method('pos_router');
    $order->set_billing_email('musteri@example.com');
    $order->calculate_totals();
    $order->save();

    return $order;
}

/** Kart formundaki gibi önce taksit seçeneklerini alır, ekranda görünen toplamı geri gönderir. */
function e2e_session(WC_Order $order, string $card, int $installments = 1, ?string $key = null, ?int $total = null): array
{
    $fields = ['order' => $order->get_id(), 'key' => $key ?? $order->get_order_key(), 'bin' => substr($card, 0, 8)];
    if ($total === null) {
        $options = e2e_post(rest_url('pos-router/v1/installments'), $fields, json: true);
        if ($options['status'] !== 200) {
            return $options;
        }
        $total = array_column(json_decode($options['body'], true), 'total', 'count')[$installments];
    }

    return e2e_post(rest_url('pos-router/v1/session'), [...$fields, 'installments' => $installments, 'total' => $total], json: true);
}

/**
 * Bankadaki bütün adımları geçer, mağazaya gönderilecek formu döndürür.
 *
 * @return array{url: string, fields: array<string, string>, bank: string}
 */
function e2e_pay_at_bank(WC_Order $order, string $card, int $installments = 1): array
{
    $response = e2e_session($order, $card, $installments);
    $formUrl = json_decode($response['body'], true)['url'] ?? throw new RuntimeException("Oturum açılamadı: {$response['body']}");

    e2e_post($formUrl, ['card_number' => $card, 'exp_month' => '12', 'exp_year' => (string) (gmdate('Y') + 2), 'cvv' => '000']);
    $html = e2e_post("{$formUrl}/3ds", ['code' => '123456', 'action' => 'confirm'])['body'];

    preg_match('/<form id="return" method="post" action="([^"]+)"/', $html, $action);
    preg_match_all('/<input type="hidden" name="([^"]*)" value="([^"]*)">/', $html, $inputs);
    $decode = static fn (string $v): string => html_entity_decode($v, ENT_QUOTES);

    return [
        'url' => $decode($action[1]),
        'fields' => array_map($decode, array_combine($inputs[1], $inputs[2])),
        'bank' => e2e_url($formUrl),
    ];
}

function e2e_return_to_shop(array $return, array $changes = []): array
{
    return e2e_post($return['url'], [...$return['fields'], ...$changes]);
}

function e2e_charge_notes(int $orderId): int
{
    $notes = wc_get_order_notes(['order_id' => $orderId]);

    return count(array_filter($notes, static fn ($note): bool => str_contains($note->content, 'çekildi (')));
}

function e2e_run_reconcile(int $orderId): void
{
    do_action('pos_router_reconcile', (string) $orderId, 0);
}

$scenarios = [
    'Üç taksitli ödeme tamamlanır' => static function (): void {
        $order = e2e_new_order();
        $result = e2e_return_to_shop(e2e_pay_at_bank($order, CARD_A, 3));

        e2e_same(303, $result['status']);
        e2e_contains('order-received', $result['location']);
        e2e_same(true, e2e_order($order->get_id())->is_paid());
        e2e_same(1, e2e_charge_notes($order->get_id()));
    },
    'Banka dönüşü aynı anda iki kez gelirse tek çekim yapılır' => static function (): void {
        $order = e2e_new_order();
        $return = e2e_pay_at_bank($order, CARD_A);
        $results = e2e_post_twice($return['url'], $return['fields']);

        e2e_same([303, 303], array_column($results, 'status'));
        e2e_same(true, e2e_order($order->get_id())->is_paid());
        e2e_same(1, e2e_charge_notes($order->get_id()));
    },
    'Vade farkı siparişe bir kez eklenir ve tamamı iade edilebilir' => static function (): void {
        $order = e2e_new_order();
        $return = e2e_pay_at_bank($order, CARD_A, 6);
        e2e_same('1250.00', e2e_order($order->get_id())->get_total());

        e2e_post_twice($return['url'], $return['fields']);
        $paid = e2e_order($order->get_id());
        e2e_same('1312.50', $paid->get_total());
        e2e_same(['62.50'], array_values(array_map(static fn ($fee) => wc_format_decimal($fee->get_total(), 2), $paid->get_fees())));

        // Panelden "yeniden hesapla" denirse tutar değişmemeli.
        $paid->calculate_totals();
        e2e_same('1312.50', $paid->get_total());

        $refund = wc_create_refund(['order_id' => $order->get_id(), 'amount' => '1312.50', 'refund_payment' => true]);
        e2e_same(true, $refund instanceof WC_Order_Refund);
    },
    'Taksitten vazgeçip tek çekim ödeyen vade farkı ödemez' => static function (): void {
        $order = e2e_new_order();
        e2e_pay_at_bank($order, CARD_A, 6);
        e2e_return_to_shop(e2e_pay_at_bank($order, CARD_A));

        $paid = e2e_order($order->get_id());
        e2e_same(true, $paid->is_paid());
        e2e_same('1250.00', $paid->get_total());
        e2e_same([], $paid->get_fees());
    },
    'Ekranda görünenden farklı tutarla ödeme başlamaz' => static function (): void {
        $result = e2e_session(e2e_new_order(), CARD_A, 6, total: 125000);

        e2e_same(409, $result['status']);
        e2e_contains('pos_router_total_changed', $result['body']);
    },
    'Ürün sayfasında taksit tablosu görünür' => static function (): void {
        $product = wc_get_products(['limit' => 1, 'name' => 'Filtre Kahve 1 kg'])[0];
        $page = e2e_post($product->get_permalink(), [])['body'];

        e2e_contains('218,75 TL', $page);
        e2e_contains('1.312,50 TL', $page);
    },
    'Limiti yetmeyen kart reddedilir ve yeniden ödenebilir' => static function (): void {
        $order = e2e_new_order();
        $result = e2e_return_to_shop(e2e_pay_at_bank($order, CARD_A_NO_LIMIT));

        e2e_contains('pos_router_error=insufficient_funds', $result['location']);
        e2e_same('failed', e2e_order($order->get_id())->get_status());

        e2e_return_to_shop(e2e_pay_at_bank($order, CARD_A));
        e2e_same(true, e2e_order($order->get_id())->is_paid());
    },
    'Mavi Banka kapalıyken ödeme Yeşil Banka\'dan geçer' => static function (): void {
        $order = e2e_new_order();
        e2e_bank_mode('bank-a', 'down');
        $return = e2e_pay_at_bank($order, CARD_A);
        e2e_return_to_shop($return);

        e2e_contains('bank-b', $return['bank']);
        e2e_same(true, e2e_order($order->get_id())->is_paid());
    },
    'Çekim yanıtı kaybolursa sipariş bekler, sonra tek çekimle tamamlanır' => static function (): void {
        $order = e2e_new_order();
        $return = e2e_pay_at_bank($order, CARD_A);
        e2e_bank_mode('bank-a', 'capture_lost');
        e2e_return_to_shop($return);
        e2e_same('on-hold', e2e_order($order->get_id())->get_status());
        e2e_same(409, e2e_session($order, CARD_A)['status']);
        e2e_same(true, as_has_scheduled_action('pos_router_reconcile', [(string) $order->get_id(), 0], 'pos-router'));

        e2e_bank_mode('bank-a', 'normal');
        e2e_run_reconcile($order->get_id());
        e2e_same(true, e2e_order($order->get_id())->is_paid());
        e2e_same(1, e2e_charge_notes($order->get_id()));
    },
    'Tutarı değiştirilmiş dönüş reddedilir ve sipariş anahtarı sızmaz' => static function (): void {
        $order = e2e_new_order();
        $result = e2e_return_to_shop(e2e_pay_at_bank($order, CARD_A), ['amount' => '1']);

        e2e_same(400, $result['status']);
        e2e_same('', $result['location']);
        e2e_same(false, str_contains($result['body'], $order->get_order_key()));
        e2e_same('pending', e2e_order($order->get_id())->get_status());
    },
    'Ödeme sırasında iptal edilen siparişten para çekilmez' => static function (): void {
        $order = e2e_new_order();
        $return = e2e_pay_at_bank($order, CARD_A);
        $order->update_status('cancelled');
        e2e_return_to_shop($return);

        e2e_same('cancelled', e2e_order($order->get_id())->get_status());
        e2e_same(0, e2e_charge_notes($order->get_id()));
    },
    'İmzasız dönüş adresi bankaya sorulmadan reddedilir' => static function (): void {
        $order = e2e_new_order();
        $return = e2e_pay_at_bank($order, CARD_A);
        $result = e2e_return_to_shop([...$return, 'url' => remove_query_arg('sig', $return['url'])]);

        e2e_same(400, $result['status']);
        e2e_same('pending', e2e_order($order->get_id())->get_status());
    },
    'Yanlış sipariş anahtarıyla oturum açılamaz' => static function (): void {
        e2e_same(404, e2e_session(e2e_new_order(), CARD_A, key: 'wc_order_yanlis')['status']);
    },
    'Kısmi iade bankaya iletilir, kalanından fazlası reddedilir' => static function (): void {
        $order = e2e_new_order();
        e2e_return_to_shop(e2e_pay_at_bank($order, CARD_A));
        wp_cache_flush();

        $refund = wc_create_refund(['order_id' => $order->get_id(), 'amount' => '250.00', 'refund_payment' => true]);
        e2e_same(true, $refund instanceof WC_Order_Refund);

        $tooMuch = \PosRouter\WooCommerce\Plugin::instance()->flow()
            ->refund((string) $order->get_id(), \PosRouter\Core\Money::fromDecimal('1000.01'));
        e2e_same('refund_exceeds_payment', $tooMuch->reason);
    },
];

function e2e_same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf('beklenen %s, gelen %s', var_export($expected, true), var_export($actual, true)));
    }
}

function e2e_contains(string $needle, string $haystack): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException("\"{$haystack}\" içinde \"{$needle}\" yok");
    }
}

// Senaryolar yalnızca sahte bankaları dener. Ayarlar test boyunca sabitlenir, sonra geri alınır.
$settings = get_option('woocommerce_pos_router_settings');
update_option('woocommerce_pos_router_settings', [
    ...$settings,
    'iyzico_enabled' => 'no',
    'show_plans' => 'yes',
    'surcharges' => '6=5.00, 9=7.50',
]);

$failures = 0;
foreach ($scenarios as $name => $scenario) {
    e2e_bank_mode('bank-a', 'normal');
    e2e_bank_mode('bank-b', 'normal');
    try {
        $scenario();
        WP_CLI::log("  ✔ {$name}");
    } catch (Throwable $e) {
        $failures++;
        WP_CLI::log("  ✘ {$name}\n      {$e->getMessage()} ({$e->getLine()}. satır)");
    }
}
e2e_bank_mode('bank-a', 'normal');
update_option('woocommerce_pos_router_settings', $settings);

if ($failures > 0) {
    WP_CLI::error("{$failures} senaryo başarısız.");
}
WP_CLI::success(count($scenarios) . ' senaryo geçti.');
