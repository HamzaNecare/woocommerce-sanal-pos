<?php

declare(strict_types=1);

namespace MockBank;

use RuntimeException;

final readonly class Config
{
    /** @param list<string> $ownBins */
    public function __construct(
        public string $name,
        public string $publicUrl,
        public string $merchantId,
        public string $secret,
        public array $ownBins,
        public string $color,
        public string $database,
        public bool $testControl,
    ) {
    }

    public static function fromEnvironment(): self
    {
        $env = static function (string $name, ?string $default = null): string {
            $value = getenv($name);
            if ($value !== false && $value !== '') {
                return $value;
            }

            return $default ?? throw new RuntimeException("Eksik ortam değişkeni: {$name}");
        };

        return new self(
            $env('BANK_NAME', 'Test Bankası'),
            rtrim($env('BANK_PUBLIC_URL'), '/'),
            $env('BANK_MERCHANT_ID'),
            $env('BANK_SECRET'),
            array_values(array_filter(array_map('trim', explode(',', $env('BANK_OWN_BINS', ''))))),
            $env('BANK_COLOR', '#1f4e79'),
            $env('BANK_DB', sys_get_temp_dir() . '/mock-bank.sqlite'),
            $env('BANK_TEST_CONTROL', '0') === '1',
        );
    }
}
