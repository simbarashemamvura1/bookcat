<?php

namespace App\Services\Payments;

use App\Contracts\PaymentProvider;
use App\Models\Order;
use Stripe\StripeClient;

/**
 * Card payments through Stripe PaymentIntents. The buyer pays inside our own page (Stripe's card
 * form); Stripe tells us the result through the signed webhook, which is the only thing that sells tickets.
 */
class StripePaymentProvider implements PaymentProvider
{
    private StripeClient $stripe;

    public function __construct(string $secretKey)
    {
        $this->stripe = new StripeClient($secretKey);
    }

    public function name(): string
    {
        return 'stripe';
    }

    public function createPayment(Order $order): array
    {
        $intent = $this->stripe->paymentIntents->create([
            'amount' => $order->total_cents,            // CAD and USD are in cents already
            'currency' => strtolower($order->currency),
            'automatic_payment_methods' => ['enabled' => true],
            'description' => 'Bookcat order '.$order->reference,
            // The webhook uses this to tell our payments from anything else on the account.
            'metadata' => [
                'bookcat_order' => $order->reference,
                'bookcat_order_id' => (string) $order->id,
            ],
        ], [
            'idempotency_key' => 'bookcat-pi-'.$order->id,
        ]);

        return ['reference' => $intent->id, 'client_secret' => $intent->client_secret];
    }

    public function clientSecretFor(string $reference): ?string
    {
        $intent = $this->stripe->paymentIntents->retrieve($reference);

        return $intent->status === 'requires_payment_method' ? $intent->client_secret : null;
    }

    public function lookupPayment(string $reference): array
    {
        $intent = $this->stripe->paymentIntents->retrieve($reference);

        return [
            'status' => match ($intent->status) {
                'succeeded' => 'succeeded',
                'canceled' => 'canceled',
                default => 'pending',
            },
            'amount_cents' => (int) $intent->amount_received,
            'currency' => strtolower((string) $intent->currency),
        ];
    }

    public function cancelPayment(string $reference): void
    {
        $this->stripe->paymentIntents->cancel($reference);
    }

    public function refund(string $reference, int $amountCents, string $reason, string $idempotencyKey): void
    {
        // Stripe keeps its own processing fee on a refund. That matches the refund decision: the organizer bears it.
        $this->stripe->refunds->create([
            'payment_intent' => $reference,
            'amount' => $amountCents,
            'reason' => 'requested_by_customer',
            'metadata' => ['bookcat_reason' => mb_substr($reason, 0, 100)],
        ], [
            'idempotency_key' => $idempotencyKey,
        ]);
    }
}
