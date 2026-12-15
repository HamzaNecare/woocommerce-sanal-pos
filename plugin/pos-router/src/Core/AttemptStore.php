<?php

declare(strict_types=1);

namespace PosRouter\Core;

interface AttemptStore
{
    /** Siparişin son denemesi. Önbellekten değil, güncel kayıttan okunmalıdır. */
    public function current(string $orderId): ?Attempt;

    public function save(Attempt $attempt): void;

    /**
     * Aynı sipariş için işlemleri sıraya sokar. Banka geri dönüşü iki kez gelirse
     * ikincisi birincinin bitmesini bekler.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withLock(string $orderId, callable $work): mixed;
}
