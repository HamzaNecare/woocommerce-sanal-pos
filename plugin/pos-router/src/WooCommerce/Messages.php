<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use PosRouter\Core\InstallmentPlan;

/** Müşteriye ve mağaza yöneticisine gösterilen metinler. */
final class Messages
{
    public static function decline(?string $reason): string
    {
        return match ($reason) {
            'insufficient_funds' => 'Kart limiti yetersiz. Başka bir kart deneyin.',
            '3ds_failed' => 'SMS kodu üç kez yanlış girildi. Ödemeyi yeniden başlatın.',
            '3ds_cancelled' => 'Ödemeyi banka sayfasında iptal ettiniz. Kartınızdan para çekilmedi.',
            'card_expired' => 'Kartın son kullanma tarihi geçmiş.',
            'invalid_cvv' => 'Güvenlik kodu (CVC) hatalı.',
            'installment_not_allowed' => 'Bu kartla seçtiğiniz taksit yapılamıyor. Tek çekimi deneyin.',
            'not_a_test_card' => 'Burası test ortamı, yalnızca test kartları çalışır.',
            'installment_changed' => 'Taksit seçimi ödeme sırasında değişti. Kartınızdan para çekilmedi, yeniden deneyin.',
            'order_changed' => 'Sipariş ödeme sırasında değişti. Kartınızdan para çekilmedi, yeniden deneyin.',
            default => 'Banka ödemeyi onaylamadı. Başka bir kart deneyin.',
        };
    }

    /** Taksit seçeneğinin altındaki açıklama */
    public static function plan(InstallmentPlan $plan): string
    {
        return match (true) {
            $plan->installments === 1 => '',
            $plan->surcharge->minor === 0 => 'Vade farksız',
            default => sprintf('Toplam %s, %s vade farkı dahil', $plan->total()->format(), $plan->surcharge->format()),
        };
    }

    public static function refund(?string $reason): string
    {
        return match ($reason) {
            'not_captured' => 'Bu siparişte iade edilecek bir çekim yok.',
            'refund_exceeds_payment' => 'İade tutarı kalan ödemeden büyük.',
            'requires_day_end' => 'Banka aynı gün içindeki iadeyi kabul etmedi. Yarın yeniden deneyin.',
            'merchant_balance_insufficient' => 'iyzico, hesabınızdaki bakiyenin bu iade için yetersiz olduğunu bildirdi. Para iade edilmedi.',
            'previous_refund_unknown' => 'Önceki iadenin sonucu belli değil. Önce aynı tutarla yeniden deneyin.',
            default => 'Banka iadeyi onaylamadı.',
        };
    }
}
