<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ApiResponses;
use App\Http\Controllers\Controller;
use App\Jobs\SendTicketLookup;
use App\Models\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class TicketController extends Controller
{
    use ApiResponses;

    /**
     * One ticket, opened from its link. Only valid and refunded tickets exist as far as this page
     * is concerned. A refunded ticket is shown as refunded and never returns its QR token.
     */
    public function show(string $token): JsonResponse
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{32,64}$/', $token) === 1, 404);

        $ticket = Ticket::where('token', $token)
            ->whereIn('status', [Ticket::STATUS_VALID, Ticket::STATUS_REFUNDED])
            ->with(['event.floorPlan.venue', 'event.organizer', 'eventSeat'])
            ->first();

        abort_unless($ticket !== null, 404);

        $event = $ticket->event;
        $venue = $event->venue;

        return response()->json(['ticket' => [
            'status' => $ticket->status,
            'token' => $ticket->status === Ticket::STATUS_VALID ? $ticket->token : null,
            'attendeeName' => $ticket->attendee_name,
            'seat' => $ticket->eventSeat?->seat_key,
            'event' => [
                'title' => $event->title,
                'startsAt' => $event->starts_at?->toIso8601String(),
                'endsAt' => $event->ends_at?->toIso8601String(),
                'timezone' => $venue?->timezone ?: config('app.timezone'),
                'organizer' => $event->organizer?->business_name,
                'venue' => $venue ? [
                    'name' => $venue->name,
                    'addressLine' => $venue->address_line,
                    'city' => $venue->city,
                    'region' => $venue->region,
                ] : null,
            ],
        ]])
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex');
    }

    /**
     * Always the same answer. Whether the address has tickets is decided later, inside the queued job,
     * so neither the reply nor its timing says anything about who has bought tickets.
     */
    public function lookup(Request $request): JsonResponse
    {
        $data = $this->validated($request, [
            'email' => ['required', 'string', 'email:rfc', 'max:190'],
        ]);

        $email = strtolower(trim($data['email']));

        // At most one email per address every 10 minutes, however often the form is submitted.
        if (Cache::add('ticket-lookup:'.sha1($email), 1, now()->addMinutes(10))) {
            SendTicketLookup::dispatch($email);
        }

        return response()->json(['status' => 'ok'], 202)->header('Cache-Control', 'no-store');
    }
}