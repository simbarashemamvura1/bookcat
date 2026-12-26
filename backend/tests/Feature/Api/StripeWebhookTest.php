<?php

namespace Tests\Feature\Api;

use App\Models\BusinessAccount;
use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Payment;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_secret_for_tests';

    /** RefreshDatabase wipes whatever database is configured. Refuse to touch anything but the test one. */
    protected function beforeRefreshingDatabase(): void
    {
        $name = DB::connection()->getDatabaseName();

        if ($name !== 'bookcat_test') {
            throw new RuntimeException("Refusing to run: tests point at '{$name}', not 'bookcat_test'.");
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake(); // a paid order queues its ticket email; none of that matters here
        config(['services.stripe.webhook_secret' => self::SECRET]);
    }

    // ---------------------------------------------------------------- helpers

    private function eventJson(string $type, string $intentId, array $metadata = []): string
    {
        return json_encode([
            'id' => 'evt_'.Str::random(12),
            'object' => 'event',
            'api_version' => '2024-06-20',
            'type' => $type,
            'data' => ['object' => [
                'id' => $intentId,
                'object' => 'payment_intent',
                'metadata' => (object) $metadata,
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    /** What Stripe sends: a timestamp plus an HMAC of "timestamp.body" made with the webhook secret. */
    private function signature(string $payload, string $secret = self::SECRET): string
    {
        $t = time();

        return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, $secret);
    }

    private function sendWebhook(string $payload, ?string $signature)
    {
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($signature !== null) {
            $server['HTTP_STRIPE_SIGNATURE'] = $signature;
        }

        return $this->call('POST', '/api/v1/webhooks/stripe', [], [], [], $server, $payload);
    }

    /** A pending order with one standing ticket and a pending Stripe payment for it. */
    private function pendingPayment(string $intentId): array
    {
        $account = new BusinessAccount(['name' => 'Org', 'email' => 'org-'.Str::random(8).'@bookcat.test', 'password' => 'password']);
        $account->forceFill(['role' => BusinessAccount::ROLE_ORGANIZER, 'status' => 'active'])->save();

        $organizer = $account->organizer()->make(['business_name' => 'Demo Co']);
        $organizer->forceFill(['origin' => 'sales_assisted', 'application_status' => Organizer::STATUS_APPROVED])->save();

        $event = new Event(['title' => 'Test Show', 'currency' => 'CAD', 'is_free' => false]);
        $event->forceFill([
            'organizer_id' => $organizer->id,
            'created_by' => $account->id,
            'slug' => Event::generateSlug('Test Show'),
            'starts_at' => now()->addMonth(),
        ])->save();

        $order = new Order(['buyer_name' => 'Buyer', 'buyer_email' => 'buyer@example.test']);
        $order->forceFill([
            'type' => Order::TYPE_PURCHASE,
            'event_id' => $event->id,
            'currency' => 'CAD',
            'status' => Order::STATUS_PENDING,
            'expires_at' => now()->addMinutes(10),
            'subtotal_cents' => 5000,
            'total_cents' => 5650,
            'tax_cents' => 650,
        ])->save();

        $ticket = new Ticket(['attendee_name' => 'Guest']);
        $ticket->forceFill([
            'order_id' => $order->id,
            'event_id' => $event->id,
            'admission_type' => Ticket::ADMISSION_STANDING,
            'kind' => Ticket::KIND_PAID,
            'status' => Ticket::STATUS_PENDING,
            'list_price_cents' => 5000,
            'price_paid_cents' => 5000,
            'tax_rate_ppm' => 130000,
            'tax_cents' => 650,
            'bookcat_fee_cents' => 275,
            'processing_fee_cents' => 150,
        ])->save();

        $payment = new Payment();
        $payment->forceFill([
            'order_id' => $order->id,
            'provider' => 'stripe',
            'provider_reference' => $intentId,
            'amount_cents' => 5650,
            'currency' => 'CAD',
            'status' => Payment::STATUS_PENDING,
        ])->save();

        return [$order, $ticket, $payment];
    }

    // ---------------------------------------------------------------- tests

    public function test_a_wrong_or_missing_signature_is_refused_and_changes_nothing(): void
    {
        [$order, , $payment] = $this->pendingPayment('pi_sig_test');
        $payload = $this->eventJson('payment_intent.succeeded', 'pi_sig_test', ['bookcat_order' => $order->reference]);

        $this->sendWebhook($payload, $this->signature($payload, 'whsec_somebody_elses_secret'))->assertStatus(400);
        $this->sendWebhook($payload, null)->assertStatus(400);
        $this->sendWebhook($payload, 't=1,v1=abc')->assertStatus(400);

        $this->assertSame(Order::STATUS_PENDING, $order->refresh()->status);
        $this->assertSame(Payment::STATUS_PENDING, $payment->refresh()->status);
    }

    public function test_a_successful_payment_sells_the_tickets_and_a_replay_is_harmless(): void
    {
        [$order, $ticket, $payment] = $this->pendingPayment('pi_success_test');
        $payload = $this->eventJson('payment_intent.succeeded', 'pi_success_test', ['bookcat_order' => $order->reference]);

        $this->sendWebhook($payload, $this->signature($payload))->assertOk()->assertJson(['received' => true]);

        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
        $this->assertSame(Ticket::STATUS_VALID, $ticket->refresh()->status);
        $this->assertSame(Payment::STATUS_SUCCEEDED, $payment->refresh()->status);

        // Stripe sends the same event again: still fine, nothing changes.
        $this->sendWebhook($payload, $this->signature($payload))->assertOk();

        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
        $this->assertSame(1, Ticket::where('order_id', $order->id)->where('status', Ticket::STATUS_VALID)->count());
    }

    public function test_a_payment_we_do_not_know_yet_is_retried_by_stripe(): void
    {
        $payload = $this->eventJson('payment_intent.succeeded', 'pi_not_in_our_database', ['bookcat_order' => 'BK-NOPE0000']);

        $this->sendWebhook($payload, $this->signature($payload))->assertStatus(503);
    }

    public function test_payments_that_are_not_ours_and_failed_cards_are_acknowledged_and_ignored(): void
    {
        [$order, , $payment] = $this->pendingPayment('pi_failed_test');

        // Someone else's payment on the same Stripe account: no Bookcat order reference.
        $other = $this->eventJson('payment_intent.succeeded', 'pi_somebody_else');
        $this->sendWebhook($other, $this->signature($other))->assertOk();

        // A declined card leaves the order waiting, so the buyer can try another card.
        $failed = $this->eventJson('payment_intent.payment_failed', 'pi_failed_test', ['bookcat_order' => $order->reference]);
        $this->sendWebhook($failed, $this->signature($failed))->assertOk();

        $this->assertSame(Order::STATUS_PENDING, $order->refresh()->status);
        $this->assertSame(Payment::STATUS_PENDING, $payment->refresh()->status);
    }

    public function test_a_missing_webhook_secret_fails_loudly_instead_of_trusting_anyone(): void
    {
        config(['services.stripe.webhook_secret' => null]);

        $payload = $this->eventJson('payment_intent.succeeded', 'pi_x', ['bookcat_order' => 'BK-NOPE0000']);

        $this->sendWebhook($payload, $this->signature($payload))->assertStatus(500);
    }
}