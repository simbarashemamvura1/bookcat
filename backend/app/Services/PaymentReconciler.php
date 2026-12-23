<?php

namespace App\Services;

use App\Contracts\PaymentProvider;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;
use Throwable;

/**
 * The safety net under the webhook. If Stripe's message never reached us (server down, wrong secret,
 * network), a buyer could have paid and got nothing. This asks the provider about payments that are
 * still waiting and sells the ones that turn out to be paid. Safe to run as often as you like:
 * a payment that is already handled is simply left alone.
 */
class PaymentReconciler
{
    private const MIN_AGE_MINUTES = 3; // give the normal webhook a head start
    private const MAX_AGE_DAYS = 3;    // roughly how long Stripe keeps retrying a webhook

    public function __construct(
        private readonly PaymentProvider $provider,
        private readonly CheckoutService $checkout,
    ) {
    }

    /** @return int how many payments were checked with the provider */
    public function run(): int
    {
        $checked = 0;

        Payment::query()
            ->where('provider', $this->provider->name())
            ->where('created_at', '<', now()->subMinutes(self::MIN_AGE_MINUTES))
            ->where('created_at', '>', now()->subDays(self::MAX_AGE_DAYS))
            ->where(function ($query) {
                // Still waiting, or cancelled on our side but the provider would not confirm the cancel.
                $query->where('status', Payment::STATUS_PENDING)
                    ->orWhere(fn ($q) => $q->where('status', Payment::STATUS_FAILED)->where('failure_reason', 'cancel_failed'));
            })
            ->orderBy('id')
            ->chunkById(100, function (Collection $payments) use (&$checked) {
                foreach ($payments as $payment) {
                    $checked++;
                    $this->check($payment);
                }
            });

        return $checked;
    }

    private function check(Payment $payment): void
    {
        try {
            $info = $this->provider->lookupPayment($payment->provider_reference);
        } catch (Throwable $e) {
            report($e);

            return;
        }

        if ($info['status'] !== 'succeeded') {
            return;
        }

        if ($info['amount_cents'] !== (int) $payment->amount_cents
            || strtolower($info['currency']) !== strtolower((string) $payment->currency)) {
            report(new RuntimeException("Payment {$payment->provider_reference} succeeded at the provider but does not match our records. Not sold; check it by hand."));

            return;
        }

        $this->checkout->handlePaymentSucceeded($payment->provider_reference);
    }
}
