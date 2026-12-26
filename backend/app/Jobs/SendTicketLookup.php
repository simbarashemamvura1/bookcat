<?php

namespace App\Jobs;

use App\Mail\TicketLinksEmail;
use App\Models\Order;
use App\Models\Ticket;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/** Emails links to every upcoming ticket tied to an address. Sends nothing when there are none. */
class SendTicketLookup implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var int[] */
    public array $backoff = [30, 120];

    /** Already lowercased and trimmed by the controller. */
    public function __construct(public string $email)
    {
    }

    public function handle(): void
    {
        $tickets = Ticket::query()
            ->where('status', Ticket::STATUS_VALID)
            ->where(function ($query) {
                $query
                    ->whereHas('order', fn ($order) => $order
                        ->where('status', Order::STATUS_PAID)
                        ->where('buyer_email', $this->email))
                    ->orWhereRaw('lower(attendee_email) = ?', [$this->email]);
            })
            // Upcoming events, or ones that ended within the last day.
            ->whereHas('event', fn ($event) => $event->whereRaw('coalesce(ends_at, starts_at) >= ?', [now()->subDay()]))
            ->with(['event.floorPlan.venue', 'eventSeat'])
            ->orderBy('event_id')
            ->orderBy('id')
            ->limit(50)
            ->get();

        if ($tickets->isEmpty()) {
            return;
        }

        Mail::to($this->email)->send(new TicketLinksEmail($tickets));
    }
}