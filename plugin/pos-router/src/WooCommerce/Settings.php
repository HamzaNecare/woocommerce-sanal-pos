<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use InvalidArgumentException;
use PosRouter\Core\ProviderConfig;
use PosRouter\Core\RateTable;
use PosRouter\Core\SurchargeTable;
use PosRouter\Http\CurlHttpClient;
use PosRouter\Provider\IyzicoProvider;
use PosRouter\Provider\MockBankProvider;
use PosRouter\Provider\PosProvider;
use WC_Geolocation;

/** Yönetim panelindeki ayarları okur ve sanal POS nesnelerine çevirir. */
final readonly class Settings
{
    public const BANKS = ['bank_a', 'bank_b'];
    public const IYZICO = 'iyzico';

    /** @param array<string, mixed> $values */
    private function __construct(private array $values)
    {
    }

    public static function load(): self
    {
        $values = get_option('woocommerce_' . Plugin::GATEWAY_ID . '_settings', []);

        return new self(is_array($values) ? $values : []);
    }

    public function surcharges(): SurchargeTable
    {
        return SurchargeTable::parse($this->value('surcharges'));
    }

    /** Ürün sayfasında taksit tablosu gösterilsin mi? */
    public function showsPlans(): bool
    {
        return $this->value('enabled') === 'yes'
            && $this->value('show_plans') !== 'no'
            && get_woocommerce_currency() === 'TRY';
    }

    /** @return list<PosProvider> */
    public function providers(): array
    {
        $providers = [];
        foreach ([...self::BANKS, self::IYZICO] as $id) {
            if ($this->value("{$id}_enabled") !== 'yes') {
                continue;
            }
            try {
                $providers[] = $id === self::IYZICO
                    ? new IyzicoProvider($this->iyzico(), new CurlHttpClient(), self::clientIp())
                    : new MockBankProvider($this->bank($id), new CurlHttpClient());
            } catch (InvalidArgumentException $e) {
                // Tek bankanın hatalı ayarı bütün ödemeyi durdurmasın.
                wc_get_logger()->error("Sanal POS ayarı hatalı: {$e->getMessage()}", ['source' => 'pos-router', 'provider' => $id]);
            }
        }

        return $providers;
    }

    private function bank(string $bank): ProviderConfig
    {
        return new ProviderConfig(
            $bank,
            $this->value("{$bank}_label"),
            $this->value("{$bank}_url"),
            $this->value("{$bank}_merchant"),
            $this->required("{$bank}_secret"),
            array_values(array_filter(array_map('trim', explode(',', $this->value("{$bank}_bins"))))),
            RateTable::parse($this->value("{$bank}_own_rates")),
            RateTable::parse($this->value("{$bank}_other_rates")),
        );
    }

    private function iyzico(): ProviderConfig
    {
        // Ön provizyonda taksit önerilmediği için yalnızca tek çekim var.
        $rates = RateTable::parse('1=' . $this->required('iyzico_rate'));

        return new ProviderConfig(
            self::IYZICO,
            'iyzico',
            $this->required('iyzico_url'),
            $this->required('iyzico_api_key'),
            $this->required('iyzico_secret'),
            [],
            $rates,
            $rates,
        );
    }

    /** Zamanlanmış görevde istek yapan bir kişi yoktur, sunucunun kendisi sayılır. */
    private static function clientIp(): string
    {
        return WC_Geolocation::get_ip_address() ?: '127.0.0.1';
    }

    private function required(string $key): string
    {
        return $this->value($key) ?: throw new InvalidArgumentException("Boş bırakılamaz: {$key}");
    }

    private function value(string $key): string
    {
        $value = $this->values[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
