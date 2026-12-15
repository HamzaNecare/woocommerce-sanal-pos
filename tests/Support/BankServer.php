<?php

declare(strict_types=1);

namespace PosRouter\Tests\Support;

use PosRouter\Core\ProviderConfig;
use PosRouter\Core\RateTable;
use PosRouter\Http\CurlHttpClient;
use PosRouter\Http\TransportError;
use PosRouter\Provider\MockBankProvider;
use RuntimeException;

/** Sahte bankayı gerçek bir HTTP sunucusu olarak başlatır. */
final class BankServer
{
    private const SECRET = 'integration-test-secret';

    /** @var resource|null */
    private $process = null;

    private function __construct(public readonly string $url, private readonly string $database)
    {
    }

    public static function start(): self
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('Boş port bulunamadı.');
        }
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $server = new self("http://{$address}", (string) tempnam(sys_get_temp_dir(), 'bank'));
        $public = dirname(__DIR__, 2) . '/mock-bank/public';
        $process = proc_open(
            [PHP_BINARY, '-S', $address, '-t', $public, $public . '/index.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [
                'BANK_NAME' => 'Entegrasyon Bankası',
                'BANK_PUBLIC_URL' => $server->url,
                'BANK_MERCHANT_ID' => 'shop',
                'BANK_SECRET' => self::SECRET,
                'BANK_OWN_BINS' => '45000001',
                'BANK_DB' => $server->database,
                'BANK_TEST_CONTROL' => '1',
            ],
        );
        if ($process === false) {
            throw new RuntimeException('Sahte banka başlatılamadı.');
        }
        $server->process = $process;
        $server->waitUntilReady();

        return $server;
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
        if (is_file($this->database)) {
            unlink($this->database);
        }
    }

    public function provider(string $secret = self::SECRET): MockBankProvider
    {
        return new MockBankProvider(
            new ProviderConfig(
                'mock',
                'Mock',
                $this->url,
                'shop',
                $secret,
                ['45000001'],
                RateTable::parse('1=1.50,3=2.00'),
                RateTable::parse('1=2.50'),
            ),
            new CurlHttpClient(),
        );
    }

    public function mode(string $mode): void
    {
        $this->submit('/_test/mode', ['mode' => $mode]);
    }

    /**
     * Müşterinin tarayıcısı gibi form gönderir.
     *
     * @param array<string, string> $fields
     */
    public function submit(string $pathOrUrl, array $fields): string
    {
        $url = str_starts_with($pathOrUrl, 'http') ? $pathOrUrl : $this->url . $pathOrUrl;

        return (new CurlHttpClient())->send(
            'POST',
            $url,
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query($fields),
        )->body;
    }

    /**
     * Bankanın mağazaya göndereceği gizli form alanlarını okur.
     *
     * @return array<string, string>
     */
    public static function returnFields(string $html): array
    {
        preg_match_all('/<input type="hidden" name="([^"]*)" value="([^"]*)">/', $html, $m);

        return array_map(
            static fn (string $v): string => html_entity_decode($v, ENT_QUOTES),
            array_combine($m[1], $m[2]),
        );
    }

    private function waitUntilReady(): void
    {
        for ($i = 0; $i < 100; $i++) {
            try {
                (new CurlHttpClient())->send('GET', $this->url . '/health', []);

                return;
            } catch (TransportError) {
                usleep(50_000);
            }
        }
        $this->stop();
        throw new RuntimeException('Sahte banka yanıt vermedi.');
    }
}
