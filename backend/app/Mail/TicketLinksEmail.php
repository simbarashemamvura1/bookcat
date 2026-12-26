<?php

namespace App\Mail;

use App\Models\Ticket;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Links only, no QR codes: the ticket page shows the code. Sent by "Find my tickets". */
class TicketLinksEmail extends Mailable
{
    /** @param Collection<int, Ticket> $tickets */
    public function __construct(public Collection $tickets)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Bookcat ticket links');
    }

    public function content(): Content
    {
        $base = rtrim((string) config('bookcat.frontend_url'), '/');

        $groups = $this->tickets
            ->groupBy('event_id')
            ->map(function ($tickets) use ($base) {
                $event = $tickets->first()->event;
                $venue = $event->venue;
                $zone = $venue?->timezone ?: config('app.timezone');
                $when = $event->starts_at?->copy()->setTimezone($zone);

                return [
                    'title' => $event->title,
                    'when' => $when?->format('l, F j, Y \a\t g:i A T'),
                    'venueName' => $venue?->name,
                    'tickets' => $tickets->map(fn (Ticket $ticket) => [
                        'name' => $ticket->attendee_name,
                        'seat' => $this->seatLabel($ticket),
                        'url' => $base.'/tickets/'.$ticket->token,
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();

        return new Content(
            view: 'emails.ticket-links',
            text: 'emails.ticket-links-text',
            with: ['groups' => $groups],
        );
    }

    private function seatLabel(Ticket $ticket): string
    {
        $seat = $ticket->eventSeat;

        if (! $seat) {
            return 'Standing admission';
        }

        $dot = " \u{00B7} ";

        return 'Section '.$seat->section
            .($seat->row_label !== null ? $dot.'Row '.$seat->row_label : '')
            .$dot.'Seat '.$seat->seat_number;
    }
}