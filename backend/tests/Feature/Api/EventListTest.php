<?php

namespace Tests\Feature\Api;

use App\Models\BusinessAccount;
use App\Models\Event;
use App\Models\EventSeat;
use App\Models\Organizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class EventListTest extends TestCase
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

    private ?Organizer $organizer = null;
    private ?BusinessAccount $account = null;

    private function organizer(): Organizer
    {
        if ($this->organizer) {
            return $this->organizer;
        }

        $account = new BusinessAccount(['name' => 'Org', 'email' => 'org-'.Str::random(8).'@bookcat.test', 'password' => 'password']);
        $account->forceFill(['role' => BusinessAccount::ROLE_ORGANIZER, 'status' => 'active'])->save();

        $this->account = $account;

        $organizer = $account->organizer()->make(['business_name' => 'Demo Co']);
        $organizer->forceFill(['origin' => 'sales_assisted', 'application_status' => Organizer::STATUS_APPROVED])->save();

        return $this->organizer = $organizer;
    }

    /**
     * An event that passes every public check by default. Each test breaks one thing.
     *
     * @param array<string, mixed> $o
     */
    private function event(string $title, array $o = []): Event
    {
        $o = array_merge([
            'review_status' => Event::REVIEW_APPROVED,
            'activated_at' => now()->subDay(),
            'made_public_at' => now()->subDay(),
            'is_free' => true,
            'creation_fee_paid_at' => null,
            'starts_at' => now()->addWeek(),
            'ends_at' => null,
            'sales_status' => Event::SALES_OPEN,
        ], $o);

        $event = new Event(['title' => $title, 'currency' => 'CAD', 'is_free' => $o['is_free']]);
        $event->forceFill([
            'organizer_id' => $this->organizer()->id,
            'created_by' => $this->account->id,
            'slug' => Event::generateSlug($title),
            'starts_at' => $o['starts_at'],
            'ends_at' => $o['ends_at'],
            'review_status' => $o['review_status'],
            'activated_at' => $o['activated_at'],
            'made_public_at' => $o['made_public_at'],
            'creation_fee_paid_at' => $o['creation_fee_paid_at'],
            'sales_status' => $o['sales_status'],
        ])->save();

        return $event;
    }

    private function seat(Event $event, string $key, ?int $price): void
    {
        $seat = new EventSeat();
        $seat->forceFill([
            'event_id' => $event->id,
            'seat_key' => $key,
            'section' => 'ORCH',
            'row_label' => 'A',
            'seat_number' => $key,
            'price_cents' => $price,
            'status' => EventSeat::STATUS_AVAILABLE,
        ])->save();
    }

    /** @return list<string> */
    private function titles(): array
    {
        $res = $this->getJson('/api/v1/events')->assertOk();

        return array_column($res->json('events'), 'title');
    }

    public function test_lists_public_upcoming_events_soonest_first(): void
    {
        $this->event('Later Show', ['starts_at' => now()->addMonth()]);
        $this->event('Sooner Show', ['starts_at' => now()->addDays(3)]);

        $this->assertSame(['Sooner Show', 'Later Show'], $this->titles());
    }

    public function test_hides_events_that_are_not_ready_for_the_public(): void
    {
        $this->event('Visible');
        $this->event('Still a draft', ['review_status' => Event::REVIEW_DRAFT]);
        $this->event('Not made public', ['made_public_at' => null]);
        $this->event('Not activated', ['activated_at' => null]);
        $this->event('Fee unpaid', ['is_free' => false, 'creation_fee_paid_at' => null]);

        $this->assertSame(['Visible'], $this->titles());
    }

    public function test_an_event_whose_creation_fee_is_paid_is_listed(): void
    {
        $this->event('Paid fee', ['is_free' => false, 'creation_fee_paid_at' => now()->subDay()]);

        $this->assertSame(['Paid fee'], $this->titles());
    }

    public function test_hides_events_that_are_over_but_keeps_ones_still_running(): void
    {
        $this->event('Over', ['starts_at' => now()->subDays(2)]);
        $this->event('Over with an end', ['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()]);
        $this->event('Running now', ['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);

        $this->assertSame(['Running now'], $this->titles());
    }

    public function test_shows_the_lowest_price_and_the_sale_state(): void
    {
        $event = $this->event('Priced');
        $this->seat($event, '1', 7500);
        $this->seat($event, '2', 5000);
        $this->seat($event, '3', null);

        $this->event('Sold out one', ['starts_at' => now()->addMonth(), 'sales_status' => Event::SALES_SOLD_OUT]);
        $this->event('Paused one', ['starts_at' => now()->addMonths(2), 'sales_status' => Event::SALES_FROZEN]);

        $list = $this->getJson('/api/v1/events')->assertOk()->json('events');

        $this->assertSame(5000, $list[0]['priceFromCents']);
        $this->assertSame('countdown', $list[0]['saleState']); // public, but no ready floor plan yet
        $this->assertSame('Demo Co', $list[0]['organizer']['name']);
        $this->assertNull($list[0]['venue']);
        $this->assertNull($list[1]['priceFromCents']);
        $this->assertSame('sold_out', $list[1]['saleState']);
        $this->assertSame('paused', $list[2]['saleState']);
    }

    public function test_an_empty_list_is_an_empty_array(): void
    {
        $this->getJson('/api/v1/events')->assertOk()->assertExactJson(['events' => []]);
    }

    public function test_the_list_does_not_break_the_event_page_route(): void
    {
        $event = $this->event('Page works');

        $this->getJson('/api/v1/events/'.$event->slug)->assertOk()->assertJsonPath('event.title', 'Page works');
    }
}
