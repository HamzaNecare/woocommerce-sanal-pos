<?php

declare(strict_types=1);

namespace PosRouter\Core;

use Closure;
use PosRouter\Provider\OperationResult;
use PosRouter\Provider\Outcome;
use PosRouter\Provider\PaymentStatus;
use PosRouter\Provider\PosProvider;
use PosRouter\Provider\ProviderUnavailable;
use PosRouter\Provider\Session;
use PosRouter\Provider\SessionRequest;
use PosRouter\Provider\ThreeDSecureResult;

/**
 * Ödemenin tamamını yönetir: oturum aç, 3D Secure dönüşünü doğrula, çek, iade et.
 *
 * Üç kural hiç bozulmaz:
 *  1. Para yalnızca mağaza capture() çağırınca çekilir. Bu yüzden oturum açılamazsa
 *     başka bankaya geçmek güvenlidir.
 *  2. Çekimin sonucu bilinmiyorsa başka banka denenmez. Önce aynı bankaya durum sorulur.
 *  3. Müşteri onayladığı halde çekim yapılmayacaksa kart limitindeki bloke kaldırılır.
 */
final readonly class PaymentFlow
{
    /** @param Closure(string, array<string, scalar|null>): void $log */
    public function __construct(
        private Router $router,
        private AttemptStore $store,
        private Closure $log,
    ) {
    }

    /**
     * En uygun sanal POS'ta oturum açar, ulaşılamayanı atlayıp sıradakine geçer.
     *
     * @param callable(string $providerId): string $callbackUrl
     * @throws PaymentBlocked
     * @throws NoProviderAvailable
     */
    public function start(
        string $orderId,
        InstallmentPlan $plan,
        Bin $bin,
        Customer $customer,
        callable $callbackUrl,
    ): Session {
        return $this->store->withLock($orderId, function () use ($orderId, $plan, $bin, $customer, $callbackUrl) {
            $current = $this->store->current($orderId);
            if ($current !== null && $current->state->blocksNewAttempt()) {
                throw new PaymentBlocked("Sipariş durumu yeni ödemeye uygun değil: {$current->state->value}");
            }

            foreach ($this->router->rank($bin, $plan->installments) as $provider) {
                $providerId = $provider->config()->id;
                $attemptId = Uuid::v4();

                try {
                    $session = $provider->createSession(
                        new SessionRequest($attemptId, $orderId, $plan->total(), $plan->installments, $callbackUrl($providerId), $customer),
                    );
                } catch (ProviderUnavailable $e) {
                    $this->log('Sanal POS atlandı', $orderId, $providerId, $e->getMessage());
                    continue;
                }

                $this->store->save(
                    new Attempt(
                        $attemptId,
                        $orderId,
                        $providerId,
                        $session->reference,
                        $plan->total(),
                        $plan->installments,
                        $plan->surcharge,
                    ),
                );
                $this->log('Banka oturumu açıldı', $orderId, $providerId);

                return $session;
            }

            throw new NoProviderAvailable('Bu kart ve taksit için kullanılabilir sanal POS yok.');
        });
    }

    /**
     * Bankadan dönen 3D Secure sonucunu işler ve başarılıysa ödemeyi çeker.
     * Aynı dönüş iki kez gelirse ikinci çekim yapılmaz.
     *
     * @param array<string, mixed> $fields
     * @param callable(): ?Money $payableTotal Siparişin şu anki tutarı, vade farkı hariç. Sipariş iptal edilmişse
     *                                        veya artık ödenemiyorsa null. Kilit içinde okunur.
     * @throws InvalidCallback
     * @throws ProviderUnavailable Sonuç öğrenilemedi, hiçbir şey değişmedi. Aynı dönüş tekrar denenebilir.
     */
    public function handleCallback(string $orderId, string $providerId, array $fields, callable $payableTotal): Attempt
    {
        $provider = $this->router->provider($providerId)
            ?? throw new InvalidCallback("Bilinmeyen sanal POS: {$providerId}");

        $result = $provider->verifyCallback($fields);
        if ($result->orderId !== null && $result->orderId !== $orderId) {
            throw new InvalidCallback('Banka dönüşü başka bir siparişe ait.');
        }

        return $this->store->withLock($orderId, function () use ($orderId, $providerId, $provider, $result, $payableTotal) {
            $attempt = $this->store->current($orderId);
            if ($attempt === null || $attempt->providerId !== $providerId || $attempt->reference !== $result->reference) {
                // Müşteri eski sekmedeki oturumu tamamlamış olabilir. Güncel olmayan bir deneme hiç
                // çekilmiş olamaz, bu yüzden yalnızca blokesi kaldırılır.
                if ($result->orderId === $orderId) {
                    $this->releaseHold($provider, $orderId, $result);
                }
                throw new InvalidCallback('Banka dönüşü siparişin güncel denemesine ait değil.');
            }
            if ($attempt->state === AttemptState::Declined) {
                // Reddedilen denemenin dönüşü sonradan onaylı gelirse çekim yapılmaz, bloke kaldırılır.
                $this->releaseHold($provider, $orderId, $result);
            }
            if ($attempt->state !== AttemptState::Started) {
                return $attempt;
            }
            if (!$result->authenticated) {
                return $this->abandon($provider, $attempt, $result, $result->reason ?? '3ds_failed');
            }
            if ($result->paymentId === null || $result->amount === null || !$result->amount->equals($attempt->amount)) {
                $this->releaseHold($provider, $orderId, $result);
                throw new InvalidCallback('Bankanın bildirdiği tutar siparişle uyuşmuyor.');
            }
            if ($result->installments !== $attempt->installments) {
                return $this->abandon($provider, $attempt, $result, 'installment_changed');
            }

            $total = $payableTotal();
            if ($total === null || !$attempt->amount->equals($total->plus($attempt->surcharge))) {
                return $this->abandon($provider, $attempt, $result, 'order_changed');
            }

            return $this->capture($provider, $attempt->withPaymentId($result->paymentId));
        });
    }

    /** Sonucu belirsiz kalan çekimi bankaya sorup kesinleştirir. Zamanlanmış görev çağırır. */
    public function reconcile(string $orderId): ?Attempt
    {
        return $this->store->withLock($orderId, function () use ($orderId) {
            $attempt = $this->store->current($orderId);
            if ($attempt === null || !in_array($attempt->state, [AttemptState::Capturing, AttemptState::Unknown], true)) {
                return $attempt;
            }

            $provider = $this->router->provider($attempt->providerId);
            if ($provider === null || $attempt->paymentId === null) {
                return $attempt;
            }

            return match ($provider->status($attempt->paymentId)) {
                PaymentStatus::Captured => $this->transition($attempt, AttemptState::Captured),
                PaymentStatus::Declined => $this->transition($attempt, AttemptState::Declined, 'declined'),
                // İstek bankaya hiç ulaşmamış. Aynı anahtarla tekrar göndermek güvenli.
                PaymentStatus::Authenticated => $this->capture($provider, $attempt),
                PaymentStatus::Created, PaymentStatus::Unknown => $attempt,
            };
        });
    }

    /** Kısmi veya tam iade. Sonucu belirsiz kalan iade aynı anahtarla tekrar denenir. */
    public function refund(string $orderId, Money $amount): OperationResult
    {
        return $this->store->withLock($orderId, function () use ($orderId, $amount) {
            $attempt = $this->store->current($orderId);
            $provider = $attempt === null ? null : $this->router->provider($attempt->providerId);
            if (
                $attempt === null || $attempt->paymentId === null || $provider === null
                || $attempt->state !== AttemptState::Captured
            ) {
                return OperationResult::declined('not_captured');
            }

            $pending = $attempt->pendingRefund;
            if ($pending !== null && $pending->minor !== $amount->minor) {
                return OperationResult::declined('previous_refund_unknown');
            }

            $pending ??= new PendingRefund(Uuid::v4(), $amount->minor);
            $this->store->save($attempt->withPendingRefund($pending));

            $result = $provider->refund($attempt->paymentId, $amount, $pending->key);
            if ($result->outcome !== Outcome::Unknown) {
                $this->store->save($attempt->withPendingRefund(null));
            }
            $this->log('İade sonucu: ' . $result->outcome->name, $orderId, $attempt->providerId, $result->reason);

            return $result;
        });
    }

    private function capture(PosProvider $provider, Attempt $attempt): Attempt
    {
        // PHP bu noktadan sonra çökse bile kayıt "capturing" kalır ve reconcile() devralır.
        $attempt = $this->transition($attempt, AttemptState::Capturing);
        $paymentId = (string) $attempt->paymentId;
        $result = $provider->capture($paymentId, $attempt->amount, $attempt->id . ':capture');
        if ($result->outcome === Outcome::Declined) {
            $this->release($provider, $attempt->orderId, $paymentId);
        }

        return match ($result->outcome) {
            Outcome::Approved => $this->transition($attempt, AttemptState::Captured),
            Outcome::Declined => $this->transition($attempt, AttemptState::Declined, $result->reason),
            Outcome::Unknown => $this->transition($attempt, AttemptState::Unknown, $result->reason),
        };
    }

    /** Çekim yapmadan vazgeçer. */
    private function abandon(PosProvider $provider, Attempt $attempt, ThreeDSecureResult $result, string $reason): Attempt
    {
        $this->releaseHold($provider, $attempt->orderId, $result);

        return $this->transition($attempt, AttemptState::Declined, $reason);
    }

    private function releaseHold(PosProvider $provider, string $orderId, ThreeDSecureResult $result): void
    {
        if ($result->fundsHeld && $result->paymentId !== null) {
            $this->release($provider, $orderId, $result->paymentId);
        }
    }

    private function release(PosProvider $provider, string $orderId, string $paymentId): void
    {
        $released = $provider->release($paymentId);
        $this->log(
            $released ? 'Kart blokesi kaldırıldı' : 'Kart blokesi kaldırılamadı, bankanın süresi dolunca kendiliğinden kalkar',
            $orderId,
            $provider->config()->id,
        );
    }

    private function transition(Attempt $attempt, AttemptState $state, ?string $reason = null): Attempt
    {
        $next = $attempt->withState($state, $reason);
        $this->store->save($next);
        $this->log("Ödeme durumu: {$attempt->state->value} -> {$state->value}", $attempt->orderId, $attempt->providerId, $reason);

        return $next;
    }

    private function log(string $message, string $orderId, string $providerId, ?string $reason = null): void
    {
        ($this->log)($message, ['order' => $orderId, 'provider' => $providerId, 'reason' => $reason]);
    }
}
