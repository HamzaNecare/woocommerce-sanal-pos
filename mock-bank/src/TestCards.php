<?php

declare(strict_types=1);

namespace MockBank;

/**
 * Kabul edilen tek kartlar bunlardır. Gerçek bir kart girilirse banka reddeder ve kaydetmez.
 */
final class TestCards
{
    public const SMS_CODE = '123456';

    private const CARDS = [
        '4500000100000006' => 'approved',
        '4500000100000014' => 'insufficient_funds',
        '5400000200000003' => 'approved',
        '5400000200000011' => 'insufficient_funds',
        '4111111111111111' => 'approved',
    ];

    /** Kartın çekim sonucu, bilinmeyen kartta null. */
    public static function outcome(string $number): ?string
    {
        return self::CARDS[$number] ?? null;
    }
}
