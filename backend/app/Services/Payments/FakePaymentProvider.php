<?php

namespace App\Services\Payments;

use App\Contracts\PaymentProvider;
use App\Models\Order;
use Illuminate\Support\Str;
use RuntimeException;

/** Local development and tests only. Nothing is charged; tests drive the "webhook" by hand. */
class FakePaymentProvider implements PaymentProvider
{
    // Switches for tests to simulate the provider being down.
    public static bool $failCreate = false;
    public static bool $failRefunds = false;

    /**
     * What lookupPayment() answers per payment reference. Tests fill this in; anything else is "pending".
     *
     * @var array<string, array{status: string, amount_cents: int, currency: string}>
     */
    public static array $lookups = [];

    public function name(): string
    {
        return 'fake';
    }

    public function createPayment(Order $order): array
    {
        if (self::$failCreate) {
            throw new RuntimeException('Fake provider: create failed.');
        }

        return ['reference' => 'fake_pi_'.Str::lower(Str::random(20)), 'client_secret' => null];
    }

    public function clientSecretFor(string $reference): ?string
    {
        return null;
    }

    public function lookupPayment(string $reference): array
    {
        return self::$lookups[$reference] ?? ['status' => 'pending', 'amount_cents' => 0, 'currency' => 'cad'];
    }

    public function cancelPayment(string $reference): void
    {
    }

    public function refund(string $reference, int $amountCents, string $reason, string $idempotencyKey): void
    {
        if (self::$failRefunds) {
            throw new RuntimeException('Fake provider: refund failed.');
        }
    }
}
