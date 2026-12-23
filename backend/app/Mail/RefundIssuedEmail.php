<?php

namespace App\Mail;

use App\Models\Refund;
use App\Models\Ticket;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** What the buyer is told when an admin refunds an order or some of its tickets. */
class RefundIssuedEmail extends Mailable
{
    public function __construct(public Refund $refund)
    {
    }

    public function envelope(): Envelope
    {
        $order = $this->refund->order;

        return new Envelope(subject: 'Your refund for '.$order->event->title.' ('.$order->reference.')');
    }

    public function content(): Content
    {
        $refund = $this->refund;
        $order = $refund->order;
        $event = $order->event;
        $venue = $event->venue;
        $zone = $venue?->timezone ?: config('app.timezone');
        $when = $event->starts_at?->copy()->setTimezone($zone);
        $tax = (int) $refund->tax_cents;

        $tickets = $refund->tickets()->with('eventSeat')->get();

        return new Content(
            view: 'emails.refund',
            text: 'emails.refund-text',
            with: [
                'buyerName' => $order->buyer_name,
                'reference' => $order->reference,
                'eventTitle' => $event->title,
                'when' => $when?->format('l, F j, Y \a\t g:i A T'),
                'rows' => $tickets->map(fn (Ticket $ticket) => [
                    'name' => $ticket->attendee_name,
                    'seat' => $this->seatLabel($ticket),
                ])->values()->all(),
                'free' => (int) $refund->amount_cents === 0,
                'amount' => $this->money((int) $refund->amount_cents, $refund->currency),
                'price' => $tax > 0 ? $this->money((int) $refund->amount_cents - $tax, $refund->currency) : null,
                'taxLabel' => $tax > 0 ? ($order->tax_label ?: 'Tax') : null,
                'tax' => $tax > 0 ? $this->money($tax, $refund->currency) : null,
                'eventCancelled' => $refund->reason === Refund::REASON_EVENT_CANCELLED,
            ],
        );
    }

    private function seatLabel(Ticket $ticket): string
    {
        $seat = $ticket->eventSeat;

        if (! $seat) {
            return 'Standing admission';
        }

        return 'Section '.$seat->section.' · Row '.$seat->row_label.' · Seat '.$seat->seat_number;
    }

    private function money(int $cents, string $currency): string
    {
        return $currency.' '.number_format($cents / 100, 2);
    }
}
