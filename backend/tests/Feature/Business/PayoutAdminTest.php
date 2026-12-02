<?php

namespace Tests\Feature\Business;

use App\Models\BusinessAccount;
use App\Models\Event;
use App\Models\FloorPlan;
use App\Models\FloorPlanSeat;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Payout;
use App\Models\Permission;
use App\Models\Ticket;
use App\Models\Venue;
use App\Services\EventAdmin;
use App\Services\EventFinancialsAdmin;
use App\Services\FeeCalculator;
use App\Services\OrganizerAdmin;
use App\Services\PayoutAdmin;
use App\Services\PayoutStatement;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class PayoutAdminTest extends TestCase
{
    use RefreshDatabase;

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

        Queue::fake(); // paid orders queue ticket emails; none of that matters here
        $this->seed(PermissionSeeder::class);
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

    private function drafted(): Event
    {
        $super = $this->superAdmin();

        $organizer = app(OrganizerAdmin::class)->create($super, [
            'business_name' => 'Demo Co',
            'origin' => 'pre_approved',
            'account_name' => 'Pat Organizer',
            'account_email' => 'pat-'.Str::random(6).'@example.test',
            'account_password' => 'a-long-temporary-password',
        ]);

        $venue = new Venue([
            'name' => 'Test Hall', 'address_line' => '1 Main St', 'city' => 'Windsor',
            'region' => 'ON', 'country' => 'CA', 'postal_code' => 'N9A 1A1', 'timezone' => 'America/Toronto',
        ]);
        $venue->forceFill(['created_by' => $super->id, 'status' => Venue::STATUS_APPROVED])->save();

        $plan = new FloorPlan(['name' => 'Main']);
        $plan->forceFill([
            'venue_id' => $venue->id,
            'kind' => FloorPlan::KIND_TEMPLATE,
            'status' => FloorPlan::STATUS_READY,
            'ready_by' => $super->id,
            'ready_at' => now(),
        ])->save();

        FloorPlanSeat::create([
            'floor_plan_id' => $plan->id,
            'seat_key' => FloorPlanSeat::makeKey('ORCH', 'A', 1),
            'section' => 'ORCH',
            'row_label' => 'A',
            'seat_number' => '1',
        ]);

        return app(EventAdmin::class)->create($super, [
            'organizer_id' => $organizer->id,
            'floor_plan_id' => $plan->id,
            'title' => 'Test Show',
            'starts_at' => now()->addMonths(2),
            'currency' => 'CAD',
            'is_free' => false,
        ]);
    }

    /** An event that ended 19 days ago, with the given fee terms overridden. */
    private function endedEvent(array $terms = ['minimum_charge_cents' => 0]): Event
    {
        $event = $this->drafted();
        $event->forceFill(['starts_at' => now()->subDays(20), 'ends_at' => now()->subDays(19)])->save();
        $event->financialTerms->forceFill($terms)->save();

        return $event->refresh();
    }

    private function sell(Event $event, string $kind, string $status, int $list, int $discount = 0): Ticket
    {
        $order = new Order(['buyer_name' => 'Buyer', 'buyer_email' => 'buyer@example.test']);
        $order->forceFill([
            'type' => Order::TYPE_PURCHASE,
            'event_id' => $event->id,
            'currency' => 'CAD',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ])->save();

        $paid = $list - $discount;
        $fees = FeeCalculator::feesFor($event->financialTerms, $kind, $paid);

        $ticket = new Ticket(['attendee_name' => 'Guest']);
        $ticket->forceFill([
            'order_id' => $order->id,
            'event_id' => $event->id,
            'admission_type' => Ticket::ADMISSION_STANDING,
            'kind' => $kind,
            'status' => $status,
            'list_price_cents' => $list,
            'discount_cents' => $discount,
            'price_paid_cents' => $paid,
            'bookcat_fee_cents' => $fees['bookcat_fee_cents'],
            'processing_fee_cents' => $fees['processing_fee_cents'],
            'refunded_at' => $status === Ticket::STATUS_REFUNDED ? now() : null,
        ])->save();

        return $ticket;
    }

    /**
     * Three valid paid tickets (one with a 500 discount), one refunded paid ticket, one comp ticket,
     * plus a pending and a cancelled ticket that must never be counted.
     */
    private function standardSales(Event $event): void
    {
        $this->sell($event, Ticket::KIND_PAID, Ticket::STATUS_VALID, 5000);
        $this->sell($event, Ticket::KIND_PAID, Ticket::STATUS_VALID, 5000);
        $this->sell($event, Ticket::KIND_PAID, Ticket::STATUS_VALID, 5000, 500);
        $this->sell($event, Ticket::KIND_PAID, Ticket::STATUS_REFUNDED, 5000);
        $this->sell($event, Ticket::KIND_COMP, Ticket::STATUS_VALID, 0);
        $this->sell($event, Ticket::KIND_PAID, Ticket::STATUS_PENDING, 9999);
        $this->sell($event, Ticket::KIND_PAID, Ticket::STATUS_CANCELLED, 9999);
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

    private function payoutData(): array
    {
        return ['paid_on' => now()->toDateString(), 'method' => 'etransfer', 'reference' => 'ET-1001', 'notes' => null];
    }

    // ---------------------------------------------------------------- tests

    public function test_the_statement_adds_up_and_ignores_unpaid_tickets(): void
    {
        $event = $this->endedEvent();
        $this->standardSales($event);

        $s = PayoutStatement::forEvent($event);

        $this->assertSame(3, $s['tickets']);
        $this->assertSame(1, $s['comp_tickets']);
        $this->assertSame(20000, $s['gross_cents']);   // four paid tickets at 5000 (the refunded one counts as sold)
        $this->assertSame(500, $s['discount_cents']);
        $this->assertSame(5000, $s['refund_cents']);
        $this->assertSame(0, $s['tax_cents']);
        // fees: 425 + 425 + 398 for the valid paid tickets, 150 processing kept on the refund, 150 flat on the comp
        $this->assertSame(1548, $s['fee_cents']);
        $this->assertSame(0, $s['topup_cents']);
        $this->assertSame(12952, $s['net_cents']);
    }

    public function test_the_minimum_charge_uses_the_events_own_value_and_is_capped(): void
    {
        $event = $this->endedEvent(['minimum_charge_cents' => 2000]);
        $this->standardSales($event);

        // Bookcat kept 963 in ticket fees, so the gap to 2000 is 1037.
        $s = PayoutStatement::forEvent($event->fresh());
        $this->assertSame(1037, $s['topup_cents']);
        $this->assertSame(11915, $s['net_cents']);

        // A huge minimum can never take more than the organizer would have received.
        $event->financialTerms->forceFill(['minimum_charge_cents' => 50000])->save();
        $s = PayoutStatement::forEvent($event->fresh());
        $this->assertSame(12952, $s['topup_cents']);
        $this->assertSame(0, $s['net_cents']);

        $this->assertRefused(fn () => app(PayoutAdmin::class)->record($event->fresh(), $this->superAdmin(), $this->payoutData()));
    }

    public function test_the_eligible_date_skips_weekends(): void
    {
        $event = $this->drafted();

        // Friday 4 Dec 2026, 10 pm Toronto: five business days later is Friday 11 Dec.
        $event->forceFill(['ends_at' => Carbon::parse('2026-12-04 22:00', 'America/Toronto')])->save();
        $this->assertSame('2026-12-11', PayoutStatement::eligibleOn($event->fresh())->toDateString());

        // Saturday 5 Dec: Monday is business day one, so it is also Friday 11 Dec.
        $event->forceFill(['ends_at' => Carbon::parse('2026-12-05 12:00', 'America/Toronto')])->save();
        $this->assertSame('2026-12-11', PayoutStatement::eligibleOn($event->fresh())->toDateString());

        // A shorter delay set on this event is respected.
        $event->financialTerms->forceFill(['payout_delay_business_days' => 2])->save();
        $this->assertSame('2026-12-08', PayoutStatement::eligibleOn($event->fresh())->toDateString());
    }

    public function test_recording_a_payout_freezes_the_statement_and_works_only_once(): void
    {
        $event = $this->endedEvent();
        $this->standardSales($event);
        $super = $this->superAdmin();

        $payout = app(PayoutAdmin::class)->record($event, $super, $this->payoutData());

        $this->assertSame(1, Payout::count());
        $this->assertSame(12952, $payout->net_cents);
        $this->assertSame(3, $payout->tickets_count);
        $this->assertSame(1, $payout->comp_tickets_count);
        $this->assertSame(1548, $payout->fee_cents);
        $this->assertSame('ET-1001', $payout->reference);
        $this->assertSame($super->id, $payout->recorded_by);
        $this->assertSame($event->organizer_id, $payout->organizer_id);

        $this->assertRefused(fn () => app(PayoutAdmin::class)->record($event, $super, $this->payoutData()));
        $this->assertSame(1, Payout::count());
    }

    public function test_a_payout_waits_for_the_event_to_end_and_the_delay_to_pass(): void
    {
        $service = app(PayoutAdmin::class);
        $super = $this->superAdmin();

        $future = $this->drafted(); // starts in two months
        $this->sell($future, Ticket::KIND_PAID, Ticket::STATUS_VALID, 5000);
        $this->assertRefused(fn () => $service->record($future, $super, $this->payoutData()));

        $recent = $this->endedEvent();
        $recent->forceFill(['ends_at' => now()->subDay()])->save();
        $this->sell($recent, Ticket::KIND_PAID, Ticket::STATUS_VALID, 5000);
        $this->assertRefused(fn () => $service->record($recent->fresh(), $super, $this->payoutData()));

        $this->assertSame(0, Payout::count());
    }

    public function test_recording_needs_the_permission_and_valid_details(): void
    {
        $event = $this->endedEvent();
        $this->standardSales($event);
        $service = app(PayoutAdmin::class);

        $this->assertRefused(
            fn () => $service->record($event, $this->admin(['approve_event']), $this->payoutData()),
            AuthorizationException::class,
        );

        $payer = $this->admin(['record_manual_payout']);

        $this->assertRefused(fn () => $service->record($event, $payer, array_merge($this->payoutData(), ['reference' => '  '])));
        $this->assertRefused(fn () => $service->record($event, $payer, array_merge($this->payoutData(), ['method' => 'bitcoin'])));
        $this->assertRefused(fn () => $service->record($event, $payer, array_merge($this->payoutData(), ['paid_on' => now()->addDays(3)->toDateString()])));
        $this->assertSame(0, Payout::count());

        $service->record($event, $payer, $this->payoutData());
        $this->assertSame(1, Payout::count());
    }

    public function test_fee_terms_can_be_changed_with_permission_and_leave_an_audit_trail(): void
    {
        $service = app(EventFinancialsAdmin::class);
        $event = $this->drafted();

        $new = [
            'creation_fee_cents' => 10000,
            'ticket_fee_flat_cents' => 100,
            'ticket_fee_bps' => 200,
            'processing_fee_bps' => 290,
            'minimum_charge_cents' => 20000,
            'payout_delay_business_days' => 7,
        ];

        $this->assertRefused(fn () => $service->updateTerms($event, $this->admin(['approve_event']), $new), AuthorizationException::class);

        $admin = $this->admin(['override_financial_terms']);
        $service->updateTerms($event, $admin, $new);

        $terms = $event->financialTerms()->first();
        $this->assertSame(20000, (int) $terms->minimum_charge_cents);
        $this->assertSame(7, (int) $terms->payout_delay_business_days);
        $this->assertSame(200, (int) $terms->ticket_fee_bps);
        $this->assertSame($admin->id, $terms->overridden_by);
        $this->assertNotNull($terms->overridden_at);

        // Bad values are refused.
        $this->assertRefused(fn () => $service->updateTerms($event, $admin, array_merge($new, ['ticket_fee_bps' => 9000])));
        $this->assertRefused(fn () => $service->updateTerms($event, $admin, array_merge($new, ['minimum_charge_cents' => -1])));

        // Once the creation fee is paid it cannot change, but the other terms still can.
        $event->forceFill(['creation_fee_paid_at' => now()])->save();
        $this->assertRefused(fn () => $service->updateTerms($event, $admin, array_merge($new, ['creation_fee_cents' => 5000])));
        $service->updateTerms($event, $admin, array_merge($new, ['minimum_charge_cents' => 0]));
        $this->assertSame(0, (int) $event->financialTerms()->first()->minimum_charge_cents);
    }
}