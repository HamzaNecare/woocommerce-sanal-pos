<?php

declare(strict_types=1);

namespace PosRouter\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PosRouter\Core\Bin;
use PosRouter\Core\Router;
use PosRouter\Provider\PosProvider;
use PosRouter\Tests\Support\FakeProvider;

final class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router([
            new FakeProvider('a', ownRates: '1=1.50,3=2.00', otherRates: '1=2.50', ownBin: '45000001'),
            new FakeProvider('b', ownRates: '1=1.60,6=3.00', otherRates: '1=2.20', ownBin: '54000002'),
        ]);
    }

    public function testPrefersTheLowestCommission(): void
    {
        self::assertSame(['a', 'b'], $this->rank('45000001', 1));
        self::assertSame(['b', 'a'], $this->rank('41111111', 1));
    }

    public function testOffersInstallmentsOnlyOnTheCardsOwnBank(): void
    {
        self::assertSame(['a'], $this->rank('45000001', 3));
        self::assertSame([], $this->rank('41111111', 3));
    }

    public function testListsEveryAvailableInstallmentOnce(): void
    {
        self::assertSame([1, 3], $this->router->installmentsFor(new Bin('45000001')));
        self::assertSame([1, 6], $this->router->installmentsFor(new Bin('54000002')));
        self::assertSame([1], $this->router->installmentsFor(new Bin('41111111')));
    }

    public function testTellsWhichCardsEachInstallmentIsFor(): void
    {
        // Tek çekim her kartta geçerli, taksitler yalnızca bankanın kendi kartlarında.
        self::assertSame([1 => null, 3 => ['a'], 6 => ['b']], $this->router->cardsByInstallments());
    }

    public function testInstallmentThatExcludesABanksOwnCardsIsNotForEveryCard(): void
    {
        $router = new Router([new FakeProvider('a', ownRates: '1=1.50', otherRates: '1=2.50,2=3.00')]);

        self::assertSame([1 => null, 2 => []], $router->cardsByInstallments());
    }

    /** @return list<string> */
    private function rank(string $bin, int $installments): array
    {
        return array_map(
            static fn (PosProvider $p): string => $p->config()->id,
            $this->router->rank(new Bin($bin), $installments),
        );
    }
}
