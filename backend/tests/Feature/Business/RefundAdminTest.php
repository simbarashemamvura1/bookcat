<?php

namespace Tests\Feature\Business;

use App\Events\SeatsChanged;
use App\Jobs\SendRefundNotice;
use App\Models\BusinessAccount;
use App\Models\Event;
use App\Models\EventSeat;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Permission;
use App\Models\Refund;
use App\Models\Ticket;
use App\Services\PayoutStatement;
use App\Services\Payments\FakePaymentProvider;
use App\Services\RefundAdmin;
use Database\Seeders\PermissionSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class RefundAdminTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE = 5000;
    private const TAX = 650;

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

        Queue::fake();
        EventBus::fake([SeatsChanged::class]);
        FakePaymentProvider::$failRefunds = false;
        $this->seed(PermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        FakePaymentProvider::$failRefunds = false;

        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function account(string $role): BusinessAccount
    {
        $account = new BusinessAccount([
            'name' => ucfirst($role),
            'email' => $role.'-'.Str::random(8).'@bookcat.test',
            'password' => 'password',
        ]);
        $account->forceFill(['role' => $role, 'status' => 'active'])->save();

        return $account;
    }

    private function superAdmin(): BusinessAccount
    {
        return BusinessAccount::where('role', BusinessAccount::ROLE_SUPER_ADMIN)->first()
            ?? $this->account(BusinessAccount::ROLE_SUPER_ADMIN);
    }

    /** An admin holding exactly these permissions. */
    private function admin(array $keys): BusinessAccount
    {
        $super = $this->superAdmin();
        $admin = $this->account(BusinessAccount::ROLE_ADMIN);

        foreach (Permission::whereIn('key', $keys)->get() as $permission) {
            $admin->permissions()->attach($permission->id, ['granted_by' => $super->id, 'granted_at' => now()]);
        }

        return $admin;
    }

    private function refunder(): BusinessAccount
    {
        return $this->admin(['issue_refund']);
    }

    /**
     * A paid order with $count seated tickets (each 50.00 plus 6.50 tax), its sold seats and a succeeded payment.
     *
     * @return array{0: Order, 1: array<int, Ticket>, 2: Payment, 3: array<int, EventSeat>}
     */
    private function paidOrder(int $count = 2, ?Event $event = null): array
    {
        if ($event === null) {
            $account = new BusinessAccount(['name' => 'Org', 'email' => 'org-'.Str::random(8).'@bookcat.test', 'password' => 'password']);
            $account->forceFill(['role' => BusinessAccount::ROLE_ORGANIZER, 'status' => 'active'])->save();

            $organizer = $account->organizer()->make(['business_name' => 'Demo Co']);
            $organizer->forceFill(['origin' => 'sales_assisted', 'application_status' => Organizer::STATUS_APPROVED])->save();

            $event = new Event(['title' => 'Test Show', 'currency' => 'CAD', 'is_free' => false, 'refund_policy' => 'No refunds within a week of the show.']);
            $event->forceFill([
                'organizer_id' => $organizer->id,
                'created_by' => $account->id,
                'slug' => Event::generateSlug('Test Show'),
                'starts_at' => now()->addDays(30),
                'ends_at' => now()->addDays(30)->addHours(3),
            ])->save();
        }

        $total = ($count * (self::PRICE + self::TAX));

        $order = new Order(['buyer_name' => 'Buyer', 'buyer_email' => 'buyer@example.test']);
        $order->forceFill([
            'type' => Order::TYPE_PURCHASE,
            'event_id' => $event->id,
            'currency' => 'CAD',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
            'subtotal_cents' => $count * self::PRICE,
            'tax_cents' => $count * self::TAX,
            'tax_label' => 'HST 13%',
            'total_cents' => $total,
        ])->save();

        $tickets = [];
        $seats = [];

        for ($i = 1; $i <= $count; $i++) {
            $seat = new EventSeat();
            $seat->forceFill([
                'event_id' => $event->id,
                'seat_key' => Str::upper(Str::random(4)).'-'.$i,
                'section' => 'BALC',
                'row_label' => 'A',
                'seat_number' => (string) $i,
                'price_cents' => self::PRICE,
                'status' => EventSeat::STATUS_SOLD,
            ])->save();

            $ticket = new Ticket(['attendee_name' => 'Guest '.$i]);
            $ticket->forceFill([
                'order_id' => $order->id,
                'event_id' => $event->id,
                'event_seat_id' => $seat->id,
                'admission_type' => Ticket::ADMISSION_SEATED,
                'kind' => Ticket::KIND_PAID,
                'status' => Ticket::STATUS_VALID,
                'list_price_cents' => self::PRICE,
                'price_paid_cents' => self::PRICE,
                'tax_rate_ppm' => 130000,
                'tax_cents' => self::TAX,
                'bookcat_fee_cents' => 275,
                'processing_fee_cents' => 150,
            ])->save();

            $tickets[] = $ticket;
            $seats[] = $seat;
        }

        $payment = new Payment();
        $payment->forceFill([
            'order_id' => $order->id,
            'provider' => 'fake',
            'provider_reference' => 'pi_'.Str::lower(Str::random(14)),
            'amount_cents' => $total,
            'currency' => 'CAD',
            'status' => Payment::STATUS_SUCCEEDED,
            'succeeded_at' => now(),
        ])->save();

        return [$order, $tickets, $payment, $seats];
    }

    private function service(): RefundAdmin
    {
        return app(RefundAdmin::class);
    }

    private function assertRefused(callable $fn, string $exception = DomainException::class): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);

            return;
        }

        $this->fail('Expected '.$exception.' but nothing was thrown.');
    }

    // ---------------------------------------------------------------- tests

    public function test_a_full_refund_returns_price_and_tax_frees_the_seats_and_closes_the_order(): void
    {
        [$order, $tickets, $payment, $seats] = $this->paidOrder(2);
        $admin = $this->refunder();

        $refund = $this->service()->refund($order, $admin, [$tickets[0]->id, $tickets[1]->id], Refund::REASON_BUYER_REQUEST, null);

        $this->assertSame(Refund::STATUS_SUCCEEDED, $refund->status);
        $this->assertSame(2 * (self::PRICE + self::TAX), $refund->amount_cents); // price AND tax go back
        $this->assertSame(2 * self::TAX, $refund->tax_cents);
        $this->assertSame($admin->id, $refund->issued_by);

        foreach ($tickets as $i => $ticket) {
            $ticket->refresh();
            $this->assertSame(Ticket::STATUS_REFUNDED, $ticket->status);
            $this->assertNotNull($ticket->refunded_at);
            $this->assertSame($refund->id, $ticket->refund_id);
            $this->assertSame(EventSeat::STATUS_AVAILABLE, $seats[$i]->refresh()->status);
        }

        $this->assertSame(Order::STATUS_REFUNDED, $order->refresh()->status);
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->refresh()->status);
        $this->assertSame(2 * (self::PRICE + self::TAX), $payment->refunded_cents);

        Queue::assertPushed(SendRefundNotice::class, fn (SendRefundNotice $job) => $job->refundId === $refund->id);
        EventBus::assertDispatched(SeatsChanged::class); // the seats show as free again
    }

    public function test_a_partial_refund_keeps_the_rest_of_the_order_alive(): void
    {
        [$order, $tickets, $payment, $seats] = $this->paidOrder(2);
        $admin = $this->refunder();

        $first = $this->service()->refund($order, $admin, [$tickets[0]->id], Refund::REASON_BUYER_REQUEST, null);

        $this->assertSame(self::PRICE + self::TAX, $first->amount_cents);
        $this->assertSame(Ticket::STATUS_REFUNDED, $tickets[0]->refresh()->status);
        $this->assertSame(Ticket::STATUS_VALID, $tickets[1]->refresh()->status);
        $this->assertSame(EventSeat::STATUS_AVAILABLE, $seats[0]->refresh()->status);
        $this->assertSame(EventSeat::STATUS_SOLD, $seats[1]->refresh()->status);
        $this->assertSame(Order::STATUS_PARTIALLY_REFUNDED, $order->refresh()->status);
        $this->assertSame(Payment::STATUS_SUCCEEDED, $payment->refresh()->status); // not fully refunded yet
        $this->assertSame(self::PRICE + self::TAX, $payment->refunded_cents);

        // Refunding the rest later closes the order.
        $this->service()->refund($order->refresh(), $admin, [$tickets[1]->id], Refund::REASON_BUYER_REQUEST, null);

        $this->assertSame(Order::STATUS_REFUNDED, $order->refresh()->status);
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->refresh()->status);
        $this->assertSame(2, Refund::where('order_id', $order->id)->count());
    }

    public function test_tickets_cannot_be_refunded_twice_or_taken_from_another_order(): void
    {
        [$order, $tickets] = $this->paidOrder(2);
        [, $otherTickets] = $this->paidOrder(1);
        $admin = $this->refunder();

        $this->service()->refund($order, $admin, [$tickets[0]->id], Refund::REASON_BUYER_REQUEST, null);

        // Same ticket again.
        $this->assertRefused(fn () => $this->service()->refund($order->refresh(), $admin, [$tickets[0]->id], Refund::REASON_BUYER_REQUEST, null));
        // A ticket from a different order.
        $this->assertRefused(fn () => $this->service()->refund($order->refresh(), $admin, [$otherTickets[0]->id], Refund::REASON_BUYER_REQUEST, null));
        // Nothing chosen.
        $this->assertRefused(fn () => $this->service()->refund($order->refresh(), $admin, [], Refund::REASON_BUYER_REQUEST, null));

        $this->assertSame(1, Refund::count());
        $this->assertSame(Ticket::STATUS_VALID, $otherTickets[0]->refresh()->status);
    }

    public function test_refunds_need_the_permission_a_clear_reason_and_a_paid_purchase_order(): void
    {
        [$order, $tickets, $payment] = $this->paidOrder(1);

        // Wrong permission.
        $this->assertRefused(
            fn () => $this->service()->refund($order, $this->admin(['record_manual_payout']), [$tickets[0]->id], Refund::REASON_BUYER_REQUEST, null),
            AuthorizationException::class,
        );

        $admin = $this->refunder();

        // Unknown reason; "other" with no note.
        $this->assertRefused(fn () => $this->service()->refund($order, $admin, [$tickets[0]->id], 'felt like it', null));
        $this->assertRefused(fn () => $this->service()->refund($order, $admin, [$tickets[0]->id], Refund::REASON_OTHER, '   '));

        // An order that was never paid.
        $order->forceFill(['status' => Order::STATUS_PENDING])->save();
        $this->assertRefused(fn () => $this->service()->refund($order, $admin, [$tickets[0]->id], Refund::REASON_BUYER_REQUEST, null));

        // A comp order.
        $order->forceFill(['status' => Order::STATUS_PAID, 'type' => Order::TYPE_COMP])->save();
        $this->assertRefused(fn () => $this->service()->refund($order, $admin, [$tickets[0]->id], Refund::REASON_BUYER_REQUEST, null));

        $this->assertSame(0, Refund::count());
        $this->assertSame(Ticket::STATUS_VALID, $tickets[0]->refresh()->status);
        $this->assertSame(0, $payment->refresh()->refunded_cents);

        // With everything in order it goes through, and "other" works once it has a note.
        $order->forceFill(['type' => Order::TYPE_PURCHASE])->save();
        $refund = $this->service()->refund($order, $admin, [$tickets[0]->id], Refund::REASON_OTHER, 'Buyer was double charged elsewhere');
        $this->assertSame('Buyer was double charged elsewhere', $refund->note);
    }

    public function test_a_refund_the_provider_cannot_take_yet_is_recorded_and_retried(): void
    {
        [$order, $tickets, $payment, $seats] = $this->paidOrder(1);

        FakePaymentProvider::$failRefunds = true;

        $refund = $this->service()->refund($order, $this->refunder(), [$tickets[0]->id], Refund::REASON_EVENT_CANCELLED, null);

        // The decision stands: ticket refunded, seat free, order closed. Only the money is waiting.
        $this->assertSame(Refund::STATUS_PENDING, $refund->status);
        $this->assertSame(Ticket::STATUS_REFUNDED, $tickets[0]->refresh()->status);
        $this->assertSame(EventSeat::STATUS_AVAILABLE, $seats[0]->refresh()->status);
        $this->assertSame(Order::STATUS_REFUNDED, $order->refresh()->status);
        $this->assertSame(0, $payment->refresh()->refunded_cents);
        $this->assertSame(Payment::STATUS_SUCCEEDED, $payment->status);

        FakePaymentProvider::$failRefunds = false;

        // Too fresh to be retried: the original attempt might still be in flight.
        $this->assertSame(0, $this->service()->retryPending());

        $refund->forceFill(['created_at' => now()->subMinutes(5)])->save();

        $this->assertSame(1, $this->service()->retryPending());
        $this->assertSame(Refund::STATUS_SUCCEEDED, $refund->refresh()->status);
        $this->assertSame(self::PRICE + self::TAX, $payment->refresh()->refunded_cents);
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->status);

        // Nothing is left to send, and settling again never refunds twice.
        $this->assertSame(0, $this->service()->retryPending());
        $this->assertTrue($this->service()->settle($refund));
        $this->assertSame(self::PRICE + self::TAX, $payment->refresh()->refunded_cents);
    }

    public function test_no_refund_once_the_event_has_been_paid_out(): void
    {
        [$order, $tickets] = $this->paidOrder(1);
        $admin = $this->refunder();

        $payout = new Payout();
        $payout->forceFill([
            'event_id' => $order->event_id,
            'organizer_id' => $order->event->organizer_id,
            'currency' => 'CAD',
            'tickets_count' => 1,
            'comp_tickets_count' => 0,
            'gross_cents' => self::PRICE,
            'discount_cents' => 0,
            'refund_cents' => 0,
            'tax_cents' => 0,
            'fee_cents' => 425,
            'topup_cents' => 0,
            'net_cents' => self::PRICE - 425,
            'eligible_on' => now()->toDateString(),
            'paid_on' => now()->toDateString(),
            'method' => 'etransfer',
            'reference' => 'ET-1',
            'notes' => null,
            'recorded_by' => $admin->id,
        ])->save();

        $this->assertRefused(fn () => $this->service()->refund($order, $admin, [$tickets[0]->id], Refund::REASON_BUYER_REQUEST, null));

        $this->assertSame(0, Refund::count());
        $this->assertSame(Ticket::STATUS_VALID, $tickets[0]->refresh()->status);
    }

    public function test_the_payout_statement_counts_a_refunded_ticket_but_never_its_tax(): void
    {
        [$order, $tickets] = $this->paidOrder(2);

        $this->service()->refund($order, $this->refunder(), [$tickets[0]->id], Refund::REASON_BUYER_REQUEST, null);

        $statement = PayoutStatement::forEvent($order->event);

        $this->assertSame(1, $statement['tickets']);                      // one ticket still stands
        $this->assertSame(2 * self::PRICE, $statement['gross_cents']);
        $this->assertSame(self::PRICE, $statement['refund_cents']);       // the price only: tax was never the organizer's
        $this->assertSame(0, $statement['tax_cents']);
        // Valid ticket: 275 + 150. Refunded ticket: Bookcat's fee returned, the 150 processing fee stays.
        $this->assertSame(275 + 150 + 150, $statement['fee_cents']);
        $this->assertSame(2 * self::PRICE - self::PRICE - 575, $statement['net_cents']);
    }

    public function test_the_policy_hint_says_whether_the_48_hour_rule_is_met(): void
    {
        [$order] = $this->paidOrder(1); // bought just now, event in 30 days

        $hint = RefundAdmin::policyHint($order);
        $this->assertStringContainsString('The 48-hour rule is met', $hint);
        $this->assertStringContainsString('No refunds within a week of the show.', $hint);

        $order->forceFill(['paid_at' => now()->subDays(3)])->save();
        $hint = RefundAdmin::policyHint($order->refresh());
        $this->assertStringContainsString('The 48-hour rule is not met', $hint);
        $this->assertStringContainsString('bought more than 48 hours ago', $hint);

        $order->event->forceFill(['starts_at' => now()->addDays(3)])->save();
        $order->forceFill(['paid_at' => now()])->save();
        $hint = RefundAdmin::policyHint($order->refresh());
        $this->assertStringContainsString('the event is less than 7 days away', $hint);
    }
}
