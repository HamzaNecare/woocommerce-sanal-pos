<?php

declare(strict_types=1);

namespace PosRouter\Provider;

use PosRouter\Core\InvalidCallback;
use PosRouter\Core\Money;
use PosRouter\Core\ProviderConfig;

/**
 * Her sanal POS'un uyması gereken arayüz. Yeni banka eklemek, bu arayüzü uygulamak demektir.
 */
interface PosProvider
{
    public function config(): ProviderConfig;

    /** Müşteri kartını mağazadaki formda değil, sağlayıcının kendi sayfasında mı girer? */
    public function hosted(): bool;

    /**
     * Ödeme oturumu açar. Bu adımda para çekilmez.
     *
     * @throws ProviderUnavailable Oturum açılamadı. Başka bankaya geçmek güvenlidir.
     */
    public function createSession(SessionRequest $request): Session;

    /**
     * Tarayıcı üzerinden gelen dönüşün gerçekten bankadan olduğunu doğrular.
     *
     * @param array<string, mixed> $fields
     * @throws InvalidCallback Dönüş sahte veya eksik.
     * @throws ProviderUnavailable Sonuç şu an öğrenilemiyor. Aynı dönüş tekrar denenebilir.
     */
    public function verifyCallback(array $fields): ThreeDSecureResult;

    /** Doğrulanmış ödemeyi çeker. Aynı anahtarla tekrar çağrılırsa ikinci kez para çekilmez. */
    public function capture(string $paymentId, Money $amount, string $idempotencyKey): OperationResult;

    /** Çekilmeyecek ödemenin kart limitindeki blokesini kaldırır. Başarısız olursa false döner. */
    public function release(string $paymentId): bool;

    /** Bankadaki güncel durumu sorar. */
    public function status(string $paymentId): PaymentStatus;

    /** Aynı anahtarla tekrar çağrılırsa ikinci kez iade yapılmaz. */
    public function refund(string $paymentId, Money $amount, string $idempotencyKey): OperationResult;
}
