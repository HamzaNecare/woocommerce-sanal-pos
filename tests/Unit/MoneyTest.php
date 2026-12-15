<?php

declare(strict_types=1);

namespace PosRouter\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PosRouter\Core\Money;

final class MoneyTest extends TestCase
{
    #[DataProvider('decimals')]
    public function testReadsDecimalAmountsWithoutFloats(string $text, int $minor): void
    {
        self::assertSame($minor, Money::fromDecimal($text)->minor);
    }

    public static function decimals(): array
    {
        return [['19.99', 1999], ['100', 10000], ['0.5', 50], ['1234567.89', 123456789]];
    }

    #[DataProvider('invalidDecimals')]
    public function testRejectsAmountsItCannotReadExactly(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::fromDecimal($text);
    }

    public static function invalidDecimals(): array
    {
        return [['-1'], ['1,50'], ['1.999'], [''], ['1e3']];
    }

    public function testInstallmentsAlwaysAddUpToTheTotal(): void
    {
        $parts = array_map(static fn (Money $m): int => $m->minor, (new Money(10000))->split(3));

        self::assertSame([3334, 3333, 3333], $parts);
        self::assertSame(10000, array_sum($parts));
    }

    public function testFormatsInTurkishStyle(): void
    {
        self::assertSame('1.234,05 TL', (new Money(123405))->format());
    }
}
