<?php

declare(strict_types=1);

namespace PosRouter\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PosRouter\Core\Money;
use PosRouter\Core\SurchargeTable;

final class SurchargeTableTest extends TestCase
{
    #[DataProvider('plans')]
    public function testCalculatesWhatTheCustomerPays(int $orderTotal, int $installments, int $surcharge, int $monthly): void
    {
        $plan = SurchargeTable::parse('6=5.00, 9=7.55')->plan(new Money($orderTotal), $installments);

        self::assertEquals(new Money($surcharge), $plan->surcharge);
        self::assertEquals(new Money($orderTotal + $surcharge), $plan->total());
        self::assertEquals(new Money($monthly), $plan->monthly());
    }

    /** @return array<string, array{int, int, int, int}> */
    public static function plans(): array
    {
        return [
            'tek çekim' => [125000, 1, 0, 125000],
            'tabloda yazmayan taksit vade farksızdır' => [125000, 3, 0, 41667],
            '6 taksit' => [125000, 6, 6250, 21875],
            'yarım kuruş yukarı yuvarlanır' => [1000, 9, 76, 120],
            'bir kuruş' => [1, 6, 0, 1],
        ];
    }

    public function testSinglePaymentCannotHaveASurcharge(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SurchargeTable::parse('1=2.00, 6=5.00');
    }
}
