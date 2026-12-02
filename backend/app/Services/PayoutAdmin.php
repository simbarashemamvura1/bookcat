<?php

namespace App\Services;

use App\Models\BusinessAccount;
use App\Models\Event;
use App\Models\Payout;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Records that an admin paid an organizer by hand. The numbers are frozen at that moment. */
class PayoutAdmin
{
    /** @param array{paid_on: mixed, method: string, reference: string, notes?: ?string} $data */
    public function record(Event $event, BusinessAccount $admin, array $data): Payout
    {
        if (! $admin->hasPermission('record_manual_payout')) {
            throw new AuthorizationException('Missing permission: record_manual_payout');
        }

        $method = (string) ($data['method'] ?? '');

        if (! array_key_exists($method, Payout::METHODS)) {
            throw new DomainException('Choose how the organizer was paid.');
        }

        $reference = trim((string) ($data['reference'] ?? ''));

        if ($reference === '' || mb_strlen($reference) > 100) {
            throw new DomainException('Enter the payment reference (100 characters or fewer).');
        }

        try {
            $paidOn = CarbonImmutable::parse($data['paid_on'] ?? null);
        } catch (Throwable) {
            throw new DomainException('Enter the date the payment was made.');
        }

        if ($paidOn->startOfDay()->gt(CarbonImmutable::now()->endOfDay())) {
            throw new DomainException('The payment date cannot be in the future.');
        }

        return DB::transaction(function () use ($event, $admin, $data, $method, $reference, $paidOn) {
            $locked = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();

            if (Payout::where('event_id', $locked->id)->exists()) {
                throw new DomainException('This event has already been paid out.');
            }

            $end = $locked->ends_at ?? $locked->starts_at;

            if ($end === null || $end->isFuture()) {
                throw new DomainException('This event has not ended yet.');
            }

            $statement = PayoutStatement::forEvent($locked);

            if (now()->lt($statement['eligible_on'])) {
                throw new DomainException('This event is not eligible for payout until '.$statement['eligible_on']->format('M j, Y').'.');
            }

            if ($statement['net_cents'] <= 0) {
                throw new DomainException('There is nothing to pay out for this event.');
            }

            $payout = new Payout();
            $payout->forceFill([
                'event_id' => $locked->id,
                'organizer_id' => $locked->organizer_id,
                'currency' => $statement['currency'],
                'tickets_count' => $statement['tickets'],
                'comp_tickets_count' => $statement['comp_tickets'],
                'gross_cents' => $statement['gross_cents'],
                'discount_cents' => $statement['discount_cents'],
                'refund_cents' => $statement['refund_cents'],
                'tax_cents' => $statement['tax_cents'],
                'fee_cents' => $statement['fee_cents'],
                'topup_cents' => $statement['topup_cents'],
                'net_cents' => $statement['net_cents'],
                'eligible_on' => $statement['eligible_on']->toDateString(),
                'paid_on' => $paidOn->toDateString(),
                'method' => $method,
                'reference' => $reference,
                'notes' => ($data['notes'] ?? null) ?: null,
                'recorded_by' => $admin->id,
            ])->save();

            return $payout;
        });
    }
}