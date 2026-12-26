<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Ticket;
use Carbon\CarbonImmutable;

/**
 * The money an organizer is owed for one event, summed from the ticket snapshots.
 *
 * - Refunded tickets give back the Bookcat fee but keep the processing fee (the organizer bears it).
 * - Comp tickets carry only the flat Bookcat fee.
 * - The minimum charge tops Bookcat's ticket fees up to the event's own minimum, and never takes
 *   more than the organizer would otherwise receive.
 * - Tax is not calculated yet, so it is always 0 and is not part of the net.
 */
final class PayoutStatement
{
    /**
     * @return array{currency:string, tickets:int, comp_tickets:int, gross_cents:int, discount_cents:int, refund_cents:int, tax_cents:int, fee_cents:int, minimum_charge_cents:int, topup_cents:int, net_cents:int, eligible_on:CarbonImmutable}
     */
    public static function forEvent(Event $event): array
    {
        $rows = Ticket::query()
            ->where('event_id', $event->id)
            ->whereIn('status', [Ticket::STATUS_VALID, Ticket::STATUS_REFUNDED])
            ->selectRaw('kind, status, count(*) as n, sum(list_price_cents) as list_cents, sum(discount_cents) as discount_cents, sum(price_paid_cents) as paid_cents, sum(bookcat_fee_cents) as bookcat_cents, sum(processing_fee_cents) as processing_cents')
            ->groupBy('kind', 'status')
            ->get();

        $gross = $discounts = $refunds = $fees = $bookcatKept = $tickets = $comp = 0;

        foreach ($rows as $row) {
            $isPaidKind = $row->kind === Ticket::KIND_PAID;
            $isValid = $row->status === Ticket::STATUS_VALID;

            if ($isPaidKind) {
                $gross += (int) $row->list_cents;
                $discounts += (int) $row->discount_cents;

                if ($isValid) {
                    $tickets += (int) $row->n;
                } else {
                    $refunds += (int) $row->paid_cents;
                }
            } elseif ($isValid) {
                $comp += (int) $row->n;
            }

            if ($isValid) {
                $fees += (int) $row->bookcat_cents + (int) $row->processing_cents;
                $bookcatKept += (int) $row->bookcat_cents;
            } else {
                $fees += (int) $row->processing_cents; // refunded: Bookcat fee returned, processing fee kept
            }
        }

        $minimum = (int) ($event->financialTerms?->minimum_charge_cents ?? 0);
        $netBeforeTopup = $gross - $discounts - $refunds - $fees;
        $topup = $minimum > 0
            ? min(max(0, $minimum - $bookcatKept), max(0, $netBeforeTopup))
            : 0;

        return [
            'currency' => $event->currency,
            'tickets' => $tickets,
            'comp_tickets' => $comp,
            'gross_cents' => $gross,
            'discount_cents' => $discounts,
            'refund_cents' => $refunds,
            'tax_cents' => 0,
            'fee_cents' => $fees,
            'minimum_charge_cents' => $minimum,
            'topup_cents' => $topup,
            'net_cents' => $netBeforeTopup - $topup,
            'eligible_on' => self::eligibleOn($event),
        ];
    }

    /** The event's end date in the venue's time zone, plus the payout delay in business days (weekends skipped, no holiday calendar). */
    public static function eligibleOn(Event $event): CarbonImmutable
    {
        $zone = $event->venue?->timezone ?? 'America/Toronto';
        $end = $event->ends_at ?? $event->starts_at ?? now();
        $delay = (int) ($event->financialTerms?->payout_delay_business_days
            ?? config("bookcat.fees.{$event->currency}.payout_delay_business_days", 5));

        $day = CarbonImmutable::instance($end)->setTimezone($zone)->startOfDay();
        $added = 0;

        while ($added < $delay) {
            $day = $day->addDay();

            if (! $day->isWeekend()) {
                $added++;
            }
        }

        return $day;
    }
}