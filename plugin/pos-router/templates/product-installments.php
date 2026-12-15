<?php
/**
 * Ürün sayfasındaki taksit tablosu.
 *
 * @var list<\PosRouter\Core\InstallmentPlan> $plans
 * @var array<int, list<string>|null>         $cards  Taksit sayısı => banka adları, bütün kartlarsa null
 * @var \PosRouter\Core\Money                 $lowest En düşük aylık tutar
 */

declare(strict_types=1);

defined('ABSPATH') || exit;
?>
<details class="pos-router-plans">
    <summary>Ayda <?php echo esc_html($lowest->format()); ?>'den başlayan taksitler</summary>
    <table>
        <thead>
            <tr><th scope="col">Taksit</th><th scope="col">Aylık</th><th scope="col">Toplam</th><th scope="col">Kartlar</th></tr>
        </thead>
        <tbody>
        <?php foreach ($plans as $plan) : ?>
            <tr>
                <th scope="row"><?php echo esc_html($plan->installments === 1 ? 'Tek çekim' : (string) $plan->installments); ?></th>
                <td><?php echo $plan->installments === 1 ? '' : esc_html($plan->monthly()->format()); ?></td>
                <td><?php echo esc_html($plan->total()->format()); ?></td>
                <td><?php echo esc_html(match ($cards[$plan->installments]) {
                    null => 'Tümü',
                    [] => 'Bazıları',
                    default => implode(', ', $cards[$plan->installments]),
                }); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p>Tutarlar 1 adet içindir, kargo dahil değildir.</p>
</details>
