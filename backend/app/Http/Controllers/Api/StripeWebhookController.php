<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\StripeEvent;
use App\Services\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Throwable;
use UnexpectedValueException;

/**
 * Stripe's messages. Nothing here is trusted until the signature checks out against the raw body.
 * Replays are safe: the checkout service treats a repeated "succeeded" as already done.
 * Every verified message is written to stripe_events with what we did about it.
 */
class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, CheckoutService $checkout): JsonResponse
    {
        $secret = config('services.stripe.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            report(new RuntimeException('STRIPE_WEBHOOK_SECRET is not set, so Stripe webhooks cannot be checked.'));

            return response()->json(['error' => 'not_configured'], 500);
        }

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->header('Stripe-Signature'),
                $secret,
            );
        } catch (SignatureVerificationException|UnexpectedValueException) {
            return response()->json(['error' => 'invalid_signature'], 400);
        }

        // Only payments we created carry our order reference. Anything else on the account is ignored.
        $object = $event->data->object->toArray();
        $intentId = is_string($object['id'] ?? null) ? $object['id'] : null;
        $isOurs = $intentId !== null && ! empty($object['metadata']['bookcat_order']);

        $log = $this->record((string) $event->id, (string) $event->type, $isOurs ? $intentId : null);

        // A declined card is deliberately not handled: the buyer can try another card on the same
        // payment until the hold runs out, and the housekeeping job cancels what is left unpaid.
        if ($event->type !== 'payment_intent.succeeded' || ! $isOurs) {
            $this->finish($log, 'ignored');

            return response()->json(['received' => true]);
        }

        // What Stripe took must be what we asked for. Anything else is not sold automatically:
        // it is flagged for a person to look at, and the money stays untouched at Stripe.
        $payment = Payment::where('provider_reference', $intentId)->first();

        if ($payment && $this->differs($payment, $object)) {
            report(new RuntimeException("Stripe payment {$intentId} does not match our records (amount or currency). Not sold; check it by hand."));
            $this->finish($log, 'amount_mismatch');

            return response()->json(['received' => true]);
        }

        $result = $checkout->handlePaymentSucceeded($intentId);

        // The event can beat our own database write by a moment. A 503 makes Stripe send it again.
        if ($result->reason === 'unknown_payment') {
            $this->finish($log, 'unknown_payment');

            return response()->json(['error' => 'payment_not_found_yet'], 503);
        }

        $this->finish($log, $result->ok ? 'sold' : $result->reason);

        return response()->json(['received' => true]);
    }

    /** @param array<string, mixed> $object */
    private function differs(Payment $payment, array $object): bool
    {
        $received = $object['amount_received'] ?? null;
        $currency = $object['currency'] ?? null;

        if (is_int($received) && $received !== (int) $payment->amount_cents) {
            return true;
        }

        return is_string($currency) && strtolower($currency) !== strtolower((string) $payment->currency);
    }

    /** The log is a record-keeping aid: failing to write it must never stop a sale. */
    private function record(string $eventId, string $type, ?string $reference): ?StripeEvent
    {
        try {
            $log = StripeEvent::where('stripe_event_id', $eventId)->first();

            if (! $log) {
                $log = new StripeEvent();
                $log->forceFill([
                    'stripe_event_id' => $eventId,
                    'type' => mb_substr($type, 0, 80),
                    'provider_reference' => $reference,
                    'outcome' => 'received',
                ])->save();
            }

            return $log;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function finish(?StripeEvent $log, string $outcome): void
    {
        if ($log === null) {
            return;
        }

        try {
            $log->forceFill(['outcome' => mb_substr($outcome, 0, 40)])->save();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
