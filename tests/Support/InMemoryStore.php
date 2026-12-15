<?php

declare(strict_types=1);

namespace PosRouter\Tests\Support;

use PosRouter\Core\Attempt;
use PosRouter\Core\AttemptState;
use PosRouter\Core\AttemptStore;

final class InMemoryStore implements AttemptStore
{
    /** @var array<string, Attempt> */
    private array $attempts = [];

    /** @var list<AttemptState> */
    public array $history = [];

    public function current(string $orderId): ?Attempt
    {
        return $this->attempts[$orderId] ?? null;
    }

    public function save(Attempt $attempt): void
    {
        $this->attempts[$attempt->orderId] = $attempt;
        $this->history[] = $attempt->state;
    }

    public function withLock(string $orderId, callable $work): mixed
    {
        return $work();
    }
}
