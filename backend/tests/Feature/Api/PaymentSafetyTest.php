<?php

namespace Tests\Feature\Api;

use App\Events\SeatsChanged;
use App\Models\BusinessAccount;
use App\Models\Event;
use App\Models\EventSeat;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Payment;
use App\Models\StripeEvent;
use App\Models\Ticket;
use App\Services\CheckoutService;
use App\Services\PaymentReconciler;
use App\Services\Payments\FakePaymentProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Money arriving at awkward moments: late, twice, never announced, or not matching what we asked for.
 * The fake provider stands in for Stripe; the webhook tests sign their messages the way Stripe does.
 */
class PaymentSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_secret_for_tests';
    private const AMOUNT = 5650;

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

        Queue::fake();                         // a paid order queues its ticket email; none of that matters here
        EventBus::fake([SeatsChanged::class]); // no live-seat broadcasts from tests
        config(['services.stripe.webhook_secret' => self::SECRET]);

        FakePaymentProvider::$failRefunds = false;
        FakePaymentProvider::$lookups = [];
    }

    protected function tearDown(): void
    {
        FakePaymentProvider::$failRefunds = false;
        FakePaymentProvider::$lookups = [];

        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * One order with one ticket and one payment, in whatever state the test needs.
     *
     * @param array{order?: string, ticket?: string, payment?: string, ref?: string, seat?: ?string, age?: int, failure?: ?string} $o
     *        seat: null = standing admission, otherwise the status the seat is in
     * @return array{0: Order, 1: Ticket, 2: Payment, 3: ?EventSeat}
     */
    private function scenario(array $o = []): array
    {
        $o = array_merge([
            'order' => Order::STATUS_PENDING,
            'ticket' => Ticket::STATUS_PENDING,
            'payment' => Payment::STATUS_PENDING,
            'ref' => 'pi_'.Str::lower(Str::random(14)),
            'seat' => null,
            'age' => 0,
            'failure' => null,
        ], $o);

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

        $seat = null;

        if ($o['seat'] !== null) {
            $seat = new EventSeat();
            $seat->forceFill([
                'event_id' => $event->id,
                'seat_key' => 'A-1',
                'section' => 'BALC',
                'row_label' => 'A',
                'seat_number' => '1',
                'price_cents' => 5000,
                'status' => $o['seat'],
            ])->save();
        }

        $order = new Order(['buyer_name' => 'Buyer', 'buyer_email' => 'buyer@example.test']);
        $order->forceFill([
            'type' => Order::TYPE_PURCHASE,
            'event_id' => $event->id,
            'currency' => 'CAD',
            'status' => $o['order'],
            'expires_at' => now()->addMinutes(10),
            'subtotal_cents' => 5000,
            'total_cents' => self::AMOUNT,
            'tax_cents' => 650,
        ])->save();

        $ticket = new Ticket(['attendee_name' => 'Guest']);
        $ticket->forceFill([
            'order_id' => $order->id,
            'event_id' => $event->id,
            'event_seat_id' => $seat?->id,
            'admission_type' => $seat ? Ticket::ADMISSION_SEATED : Ticket::ADMISSION_STANDING,
            'kind' => Ticket::KIND_PAID,
            'status' => $o['ticket'],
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
            'provider' => 'fake',
            'provider_reference' => $o['ref'],
            'amount_cents' => self::AMOUNT,
            'currency' => 'CAD',
            'status' => $o['payment'],
            'failure_reason' => $o['payment'] === Payment::STATUS_FAILED ? ($o['failure'] ?? 'cancelled') : null,
            'created_at' => now()->subMinutes($o['age']),
        ])->save();

        return [$order, $ticket, $payment, $seat];
    }

    private function checkout(): CheckoutService
    {
        return app(CheckoutService::class);
    }

    /** @param array<string, mixed> $extra */
    private function eventJson(string $type, string $intentId, array $metadata = [], array $extra = [], ?string $eventId = null): string
    {
        return json_encode([
            'id' => $eventId ?? 'evt_'.Str::random(12),
            'object' => 'event',
            'api_version' => '2024-06-20',
            'type' => $type,
            'data' => ['object' => array_merge([
                'id' => $intentId,
                'object' => 'payment_intent',
                'metadata' => (object) $metadata,
            ], $extra)],
        ], JSON_THROW_ON_ERROR);
    }

    private function sign(string $payload): string
    {
        $t = time();

        return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, self::SECRET);
    }

    private function sendWebhook(string $payload)
    {
        return $this->call('POST', '/api/v1/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $this->sign($payload),
        ], $payload);
    }

    // ---------------------------------------------------------------- late and failed payments

    public function test_a_late_payment_revives_a_cancelled_order_when_the_seat_is_still_free(): void
    {
        [$order, $ticket, $payment, $seat] = $this->scenario([
            'order' => Order::STATUS_CANCELLED,
            'ticket' => Ticket::STATUS_CANCELLED,
            'payment' => Payment::STATUS_FAILED,
            'seat' => EventSeat::STATUS_AVAILABLE,
        ]);

        $result = $this->checkout()->handlePaymentSucceeded($payment->provider_reference);

        $this->assertTrue($result->ok);
        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
        $this->assertSame(Ticket::STATUS_VALID, $ticket->refresh()->status);
        $this->assertSame(EventSeat::STATUS_SOLD, $seat->refresh()->status);
        $this->assertSame(Payment::STATUS_SUCCEEDED, $payment->refresh()->status);
    }

    public function test_a_late_payment_for_a_seat_that_is_gone_is_refunded_in_full(): void
    {
        [$order, $ticket, $payment, $seat] = $this->scenario([
            'order' => Order::STATUS_CANCELLED,
            'ticket' => Ticket::STATUS_CANCELLED,
            'payment' => Payment::STATUS_FAILED,
            'seat' => EventSeat::STATUS_SOLD, // somebody else bought it in the meantime
        ]);

        $result = $this->checkout()->handlePaymentSucceeded($payment->provider_reference);

        $this->assertFalse($result->ok);
        $this->assertSame('refunded', $result->reason);
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->refresh()->status);
        $this->assertSame(self::AMOUNT, $payment->refunded_cents); // the tax goes back with the price
        $this->assertSame(Order::STATUS_CANCELLED, $order->refresh()->status);
        $this->assertSame(Ticket::STATUS_CANCELLED, $ticket->refresh()->status);
    }

    public function test_a_refund_that_cannot_be_sent_stays_queued_and_goes_out_on_retry(): void
    {
        [, , $payment] = $this->scenario([
            'order' => Order::STATUS_CANCELLED,
            'ticket' => Ticket::STATUS_CANCELLED,
            'payment' => Payment::STATUS_FAILED,
            'seat' => EventSeat::STATUS_SOLD,
        ]);

        FakePaymentProvider::$failRefunds = true;

        $result = $this->checkout()->handlePaymentSucceeded($payment->provider_reference);

        $this->assertSame('refund_pending', $result->reason);
        $this->assertSame(Payment::STATUS_REFUND_PENDING, $payment->refresh()->status);
        $this->assertSame(0, $payment->refunded_cents);

        FakePaymentProvider::$failRefunds = false;

        $this->assertSame(1, $this->checkout()->retryPendingRefunds());
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->refresh()->status);
        $this->assertSame(self::AMOUNT, $payment->refunded_cents);

        // Nothing is left to retry.
        $this->assertSame(0, $this->checkout()->retryPendingRefunds());
    }

    public function test_a_failure_message_never_undoes_a_payment_that_already_succeeded(): void
    {
        [$order, $ticket, $payment] = $this->scenario();

        $this->checkout()->handlePaymentSucceeded($payment->provider_reference);
        $this->checkout()->handlePaymentFailed($payment->provider_reference, 'declined');

        $this->assertSame(Payment::STATUS_SUCCEEDED, $payment->refresh()->status);
        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
        $this->assertSame(Ticket::STATUS_VALID, $ticket->refresh()->status);
    }

    // ---------------------------------------------------------------- the webhook log and checks

    public function test_every_verified_message_is_logged_and_a_replay_reuses_its_row(): void
    {
        [$order, , $payment] = $this->scenario();
        $payload = $this->eventJson(
            'payment_intent.succeeded',
            $payment->provider_reference,
            ['bookcat_order' => $order->reference],
            ['amount_received' => self::AMOUNT, 'currency' => 'cad'],
            'evt_replay_test',
        );

        $this->sendWebhook($payload)->assertOk();
        $this->sendWebhook($payload)->assertOk(); // Stripe sends it again

        $this->assertSame(1, StripeEvent::where('stripe_event_id', 'evt_replay_test')->count());

        $row = StripeEvent::where('stripe_event_id', 'evt_replay_test')->firstOrFail();
        $this->assertSame('payment_intent.succeeded', $row->type);
        $this->assertSame($payment->provider_reference, $row->provider_reference);
        $this->assertSame('sold', $row->outcome);
        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
    }

    public function test_messages_that_are_not_ours_are_logged_as_ignored(): void
    {
        $payload = $this->eventJson('payment_intent.succeeded', 'pi_somebody_else', [], [], 'evt_not_ours');

        $this->sendWebhook($payload)->assertOk();

        $this->assertSame('ignored', StripeEvent::where('stripe_event_id', 'evt_not_ours')->value('outcome'));
    }

    public function test_a_payment_that_does_not_match_what_we_asked_for_is_flagged_not_sold(): void
    {
        [$order, $ticket, $payment] = $this->scenario();

        $wrongAmount = $this->eventJson(
            'payment_intent.succeeded',
            $payment->provider_reference,
            ['bookcat_order' => $order->reference],
            ['amount_received' => 100, 'currency' => 'cad'],
            'evt_wrong_amount',
        );

        $this->sendWebhook($wrongAmount)->assertOk();

        $wrongCurrency = $this->eventJson(
            'payment_intent.succeeded',
            $payment->provider_reference,
            ['bookcat_order' => $order->reference],
            ['amount_received' => self::AMOUNT, 'currency' => 'usd'],
            'evt_wrong_currency',
        );

        $this->sendWebhook($wrongCurrency)->assertOk();

        $this->assertSame('amount_mismatch', StripeEvent::where('stripe_event_id', 'evt_wrong_amount')->value('outcome'));
        $this->assertSame('amount_mismatch', StripeEvent::where('stripe_event_id', 'evt_wrong_currency')->value('outcome'));
        $this->assertSame(Order::STATUS_PENDING, $order->refresh()->status);
        $this->assertSame(Ticket::STATUS_PENDING, $ticket->refresh()->status);
        $this->assertSame(Payment::STATUS_PENDING, $payment->refresh()->status);
    }

    public function test_a_payment_that_matches_is_sold(): void
    {
        [$order, , $payment] = $this->scenario();

        $payload = $this->eventJson(
            'payment_intent.succeeded',
            $payment->provider_reference,
            ['bookcat_order' => $order->reference],
            ['amount_received' => self::AMOUNT, 'currency' => 'CAD'], // case does not matter
        );

        $this->sendWebhook($payload)->assertOk();

        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
    }

    // ---------------------------------------------------------------- the safety net for missed webhooks

    public function test_the_reconciler_sells_a_paid_order_whose_webhook_never_arrived(): void
    {
        [$order, $ticket, $payment] = $this->scenario(['age' => 10]);

        FakePaymentProvider::$lookups[$payment->provider_reference] = [
            'status' => 'succeeded', 'amount_cents' => self::AMOUNT, 'currency' => 'cad',
        ];

        $this->assertSame(1, app(PaymentReconciler::class)->run());

        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
        $this->assertSame(Ticket::STATUS_VALID, $ticket->refresh()->status);
        $this->assertSame(Payment::STATUS_SUCCEEDED, $payment->refresh()->status);

        // The next pass has nothing left to look at.
        $this->assertSame(0, app(PaymentReconciler::class)->run());
    }

    public function test_the_reconciler_gives_the_normal_webhook_a_head_start(): void
    {
        [$order, , $payment] = $this->scenario(['age' => 1]);

        FakePaymentProvider::$lookups[$payment->provider_reference] = [
            'status' => 'succeeded', 'amount_cents' => self::AMOUNT, 'currency' => 'cad',
        ];

        $this->assertSame(0, app(PaymentReconciler::class)->run());
        $this->assertSame(Order::STATUS_PENDING, $order->refresh()->status);
    }

    public function test_the_reconciler_leaves_unpaid_and_mismatched_payments_alone(): void
    {
        [$unpaidOrder, , $unpaid] = $this->scenario(['age' => 10]);
        [$oddOrder, , $odd] = $this->scenario(['age' => 10]);

        // $unpaid has no lookup, so the provider says "pending".
        FakePaymentProvider::$lookups[$odd->provider_reference] = [
            'status' => 'succeeded', 'amount_cents' => 100, 'currency' => 'cad',
        ];

        $this->assertSame(2, app(PaymentReconciler::class)->run());

        $this->assertSame(Order::STATUS_PENDING, $unpaidOrder->refresh()->status);
        $this->assertSame(Order::STATUS_PENDING, $oddOrder->refresh()->status);
        $this->assertSame(Payment::STATUS_PENDING, $odd->refresh()->status);
    }

    public function test_the_reconciler_also_rechecks_payments_whose_cancel_was_not_confirmed(): void
    {
        [$order, $ticket, $payment, $seat] = $this->scenario([
            'order' => Order::STATUS_CANCELLED,
            'ticket' => Ticket::STATUS_CANCELLED,
            'payment' => Payment::STATUS_FAILED,
            'failure' => 'cancel_failed',
            'seat' => EventSeat::STATUS_AVAILABLE,
            'age' => 20,
        ]);

        FakePaymentProvider::$lookups[$payment->provider_reference] = [
            'status' => 'succeeded', 'amount_cents' => self::AMOUNT, 'currency' => 'cad',
        ];

        $this->assertSame(1, app(PaymentReconciler::class)->run());

        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
        $this->assertSame(Ticket::STATUS_VALID, $ticket->refresh()->status);
        $this->assertSame(EventSeat::STATUS_SOLD, $seat->refresh()->status);
    }

    public function test_a_payment_cancelled_normally_is_not_rechecked(): void
    {
        $this->scenario([
            'order' => Order::STATUS_CANCELLED,
            'ticket' => Ticket::STATUS_CANCELLED,
            'payment' => Payment::STATUS_FAILED, // failure reason defaults to "cancelled"
            'age' => 20,
        ]);

        $this->assertSame(0, app(PaymentReconciler::class)->run());
    }
}
