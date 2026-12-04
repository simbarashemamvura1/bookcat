<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Stripe's messages. Nothing here is trusted until the signature checks out against the raw body.
 * Replays are safe: the checkout service treats a repeated "succeeded" as already done.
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
        $intentId = $object['id'] ?? null;
        $isOurs = is_string($intentId) && ! empty($object['metadata']['bookcat_order']);

        if ($event->type === 'payment_intent.succeeded' && $isOurs) {
            $result = $checkout->handlePaymentSucceeded($intentId);

            // The event can beat our own database write by a moment. A 503 makes Stripe send it again.
            if ($result->reason === 'unknown_payment') {
                return response()->json(['error' => 'payment_not_found_yet'], 503);
            }
        }

        // A declined card is deliberately not handled: the buyer can try another card on the same
        // payment until the hold runs out, and the housekeeping job cancels what is left unpaid.

        return response()->json(['received' => true]);
    }
}