<?php
/**
 * Kart formu. Kart alanlarının bilerek "name" özniteliği yok: kart numarası mağazaya asla
 * gönderilmez, card-form.js onu doğrudan bankanın adresine yollar.
 *
 * @var WC_Order    $order
 * @var string      $api
 * @var string      $total
 * @var string|null $error
 */

declare(strict_types=1);

use PosRouter\WooCommerce\Messages;

defined('ABSPATH') || exit;
?>
<form id="pos-router-form" class="pos-router" novalidate
      data-api="<?php echo esc_url($api); ?>"
      data-order="<?php echo esc_attr((string) $order->get_id()); ?>"
      data-key="<?php echo esc_attr($order->get_order_key()); ?>">

    <p class="pos-router__error" role="alert" data-error <?php echo $error === null ? 'hidden' : ''; ?>><?php
        echo $error === null ? '' : esc_html(Messages::decline($error));
    ?></p>

    <p class="pos-router__field">
        <label for="pos-router-number">Kart numarası</label>
        <input id="pos-router-number" type="text" inputmode="numeric" autocomplete="cc-number" maxlength="23" required>
    </p>

    <div data-card-details>
        <p class="pos-router__field">
            <label for="pos-router-holder">Kart üzerindeki isim</label>
            <input id="pos-router-holder" type="text" autocomplete="cc-name" required>
        </p>

        <div class="pos-router__row">
            <p class="pos-router__field">
                <label for="pos-router-expiry">Son kullanma (AA/YY)</label>
                <input id="pos-router-expiry" type="text" inputmode="numeric" autocomplete="cc-exp" maxlength="5" required>
            </p>
            <p class="pos-router__field">
                <label for="pos-router-cvv">Güvenlik kodu (CVC)</label>
                <input id="pos-router-cvv" type="text" inputmode="numeric" autocomplete="cc-csc" maxlength="4" required>
            </p>
        </div>
    </div>

    <fieldset class="pos-router__installments" data-installments hidden>
        <legend>Taksit seçenekleri</legend>
        <div data-options></div>
    </fieldset>

    <p class="pos-router__hosted" role="status" data-hosted-note></p>

    <button type="submit" class="button alt wp-element-button"><?php echo esc_html($total); ?> öde</button>
    <p class="pos-router__note">Kart bilgileriniz doğrudan bankaya gider, mağazada saklanmaz.</p>
</form>
<noscript><p>Kartla ödeme için tarayıcınızda JavaScript açık olmalı.</p></noscript>
