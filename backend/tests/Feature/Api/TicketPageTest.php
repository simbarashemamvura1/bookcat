<?php

namespace Tests\Feature\Api;

use App\Jobs\SendTicketLookup;
use App\Mail\TicketLinksEmail;
use App\Models\BusinessAccount;
use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class TicketPageTest extends TestCase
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

        Queue::fake(); // a paid order queues its ticket email; none of that matters here
    }

    // ---------------------------------------------------------------- helpers

    private function event(array $overrides = []): Event
    {
        $account = new BusinessAccount([
            'name' => 'Org',
            'email' => 'org-'.Str::random(8).'@bookcat.test',
            'password' => 'password',
        ]);
        $account->forceFill(['role' => BusinessAccount::ROLE_ORGANIZER, 'status' => 'active'])->save();

        $organizer = $account->organizer()->make(['business_name' => 'Demo Co']);
        $organizer->forceFill(['origin' => 'sales_assisted', 'application_status' => Organizer::STATUS_APPROVED])->save();

        $event = new Event(['title' => 'Test Show', 'currency' => 'CAD', 'is_free' => false]);
        $event->forceFill(array_merge([
            'organizer_id' => $organizer->id,
            'created_by' => $account->id,
            'slug' => Event::generateSlug('Test Show'),
            'starts_at' => now()->addMonth(),
        ], $overrides))->save();

        return $event;
    }

    /** A paid order with one standing ticket on it. */
    private function ticket(Event $event, string $buyerEmail, string $status = Ticket::STATUS_VALID, ?string $attendeeEmail = null, string $name = 'Guest'): Ticket
    {
        $order = new Order(['buyer_name' => 'Buyer', 'buyer_email' => $buyerEmail]);
        $order->forceFill([
            'type' => Order::TYPE_PURCHASE,
            'event_id' => $event->id,
            'currency' => 'CAD',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ])->save();

        $ticket = new Ticket(['attendee_name' => $name, 'attendee_email' => $attendeeEmail]);
        $ticket->forceFill([
            'order_id' => $order->id,
            'event_id' => $event->id,
            'admission_type' => Ticket::ADMISSION_STANDING,
            'kind' => Ticket::KIND_PAID,
            'status' => $status,
            'list_price_cents' => 5000,
            'price_paid_cents' => 5000,
            'bookcat_fee_cents' => 275,
            'processing_fee_cents' => 150,
        ])->save();

        return $ticket;
    }

    private function uniqueEmail(): string
    {
        return 'person-'.Str::lower(Str::random(10)).'@example.test';
    }

    /** Each request comes from its own address, so rate limiter state from other runs never interferes. */
    private function lookup(string $email)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '10.'.random_int(1, 254).'.'.random_int(1, 254).'.'.random_int(1, 254)])
            ->postJson('/api/v1/tickets/lookup', ['email' => $email]);
    }

    // ---------------------------------------------------------------- the ticket page

    public function test_a_ticket_link_shows_the_event_and_the_qr_token(): void
    {
        $ticket = $this->ticket($this->event(), 'buyer@example.test');

        $response = $this->getJson('/api/v1/tickets/'.$ticket->token);

        $response->assertOk()
            ->assertJsonPath('ticket.status', 'valid')
            ->assertJsonPath('ticket.token', $ticket->token)
            ->assertJsonPath('ticket.attendeeName', 'Guest')
            ->assertJsonPath('ticket.event.title', 'Test Show')
            ->assertJsonPath('ticket.event.organizer', 'Demo Co');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_unusable_tickets_and_bad_tokens_are_handled_safely(): void
    {
        $event = $this->event();

        $refunded = $this->ticket($event, 'buyer@example.test', Ticket::STATUS_REFUNDED);
        $this->getJson('/api/v1/tickets/'.$refunded->token)
            ->assertOk()
            ->assertJsonPath('ticket.status', 'refunded')
            ->assertJsonPath('ticket.token', null); // a refunded ticket never hands out its QR token

        $pending = $this->ticket($event, 'buyer@example.test', Ticket::STATUS_PENDING);
        $this->getJson('/api/v1/tickets/'.$pending->token)->assertNotFound();

        $cancelled = $this->ticket($event, 'buyer@example.test', Ticket::STATUS_CANCELLED);
        $this->getJson('/api/v1/tickets/'.$cancelled->token)->assertNotFound();

        $this->getJson('/api/v1/tickets/'.Str::random(40))->assertNotFound();
        $this->getJson('/api/v1/tickets/short')->assertNotFound();
    }

    // ---------------------------------------------------------------- find my tickets

    public function test_the_lookup_answers_the_same_for_every_address_and_sends_at_most_one_email_per_window(): void
    {
        $known = $this->uniqueEmail();
        $unknown = $this->uniqueEmail();
        $this->ticket($this->event(), $known);

        $first = $this->lookup($known);
        $second = $this->lookup($unknown);

        $first->assertStatus(202)->assertExactJson(['status' => 'ok']);
        $second->assertStatus(202)->assertExactJson(['status' => 'ok']);

        // Asking again straight away queues nothing new.
        $this->lookup($known)->assertStatus(202);
        $this->lookup($unknown)->assertStatus(202);

        Queue::assertPushed(SendTicketLookup::class, 2);
    }

    public function test_the_lookup_rejects_an_invalid_address(): void
    {
        $this->lookup('not-an-email')
            ->assertStatus(422)
            ->assertJsonPath('error', 'validation_failed');

        Queue::assertNotPushed(SendTicketLookup::class);
    }

    public function test_the_lookup_job_emails_buyer_and_attendee_tickets_but_not_old_or_refunded_ones(): void
    {
        Mail::fake();

        $buyer = $this->uniqueEmail();
        $attendee = $this->uniqueEmail();

        $upcoming = $this->event(['title' => 'Upcoming Show']);
        $bought = $this->ticket($upcoming, $buyer, Ticket::STATUS_VALID, null, 'Buyer Seat');
        $this->ticket($upcoming, $buyer, Ticket::STATUS_VALID, strtoupper($attendee), 'Friend Seat'); // attendee email in capitals

        $this->ticket($upcoming, $buyer, Ticket::STATUS_REFUNDED, null, 'Refunded Seat');

        $past = $this->event(['title' => 'Old Show', 'starts_at' => now()->subDays(10), 'ends_at' => now()->subDays(10)->addHours(3)]);
        $this->ticket($past, $buyer, Ticket::STATUS_VALID, null, 'Old Seat');

        (new SendTicketLookup($buyer))->handle();

        Mail::assertSent(TicketLinksEmail::class, fn (TicketLinksEmail $mail) => $mail->hasTo($buyer)
            && $mail->tickets->count() === 2
            && $mail->tickets->contains('id', $bought->id));

        // The attendee, searching by their own address, finds only their own ticket.
        (new SendTicketLookup($attendee))->handle();

        Mail::assertSent(TicketLinksEmail::class, fn (TicketLinksEmail $mail) => $mail->hasTo($attendee)
            && $mail->tickets->count() === 1
            && $mail->tickets->first()->attendee_name === 'Friend Seat');
    }

    public function test_an_address_with_no_tickets_gets_no_email(): void
    {
        Mail::fake();

        $this->ticket($this->event(), $this->uniqueEmail());

        (new SendTicketLookup($this->uniqueEmail()))->handle();

        Mail::assertNothingSent();
    }

    public function test_the_links_email_renders_a_link_for_each_ticket(): void
    {
        config(['bookcat.frontend_url' => 'https://tickets.example.test/']);

        $buyer = $this->uniqueEmail();
        $ticket = $this->ticket($this->event(), $buyer, Ticket::STATUS_VALID, null, 'Pat');

        $tickets = Ticket::with(['event.floorPlan.venue', 'eventSeat'])->whereKey($ticket->id)->get();
        $mail = new TicketLinksEmail($tickets);

        $html = $mail->render();

        $this->assertStringContainsString('https://tickets.example.test/tickets/'.$ticket->token, $html);
        $this->assertStringContainsString('Test Show', $html);
        $this->assertStringContainsString('Standing admission', $html);
    }
}