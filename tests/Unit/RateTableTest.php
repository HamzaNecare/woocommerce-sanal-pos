<?php

declare(strict_types=1);

namespace PosRouter\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PosRouter\Core\RateTable;

final class RateTableTest extends TestCase
{
    public function testParsesTheAdminFormat(): void
    {
        $table = RateTable::parse('6=4.1, 1=1.79 ,3=2');

        self::assertSame([1, 3, 6], $table->installments());
        self::assertSame(179, $table->rateFor(1));
        self::assertSame(410, $table->rateFor(6));
        self::assertNull($table->rateFor(12));
    }

    public function testEmptyTextMeansNoInstallments(): void
    {
        self::assertSame([], RateTable::parse('')->installments());
    }

    #[DataProvider('invalidTables')]
    public function testRejectsInvalidTables(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);
        RateTable::parse($text);
    }

    public static function invalidTables(): array
    {
        return [['1:1.79'], ['13=2'], ['0=2'], ['1=1.79,1=2'], ['1=-2'], ['abc']];
    }
}
