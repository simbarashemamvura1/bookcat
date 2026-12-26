<?php

namespace App\Services;

use App\Models\BusinessAccount;
use App\Models\Event;
use App\Models\EventFinancialTerms;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Changing one event's fee terms. Tickets already sold keep the fees they were sold with. */
class EventFinancialsAdmin
{
    private const MAX_CENTS = 10_000_000; // 100,000.00
    private const MAX_BPS = 5000;         // 50%
    private const MAX_DELAY_DAYS = 90;

    /** @param array{creation_fee_cents:int, ticket_fee_flat_cents:int, ticket_fee_bps:int, processing_fee_bps:int, minimum_charge_cents:int, payout_delay_business_days:int} $values */
    public function updateTerms(Event $event, BusinessAccount $admin, array $values): void
    {
        if (! $admin->hasPermission('override_financial_terms')) {
            throw new AuthorizationException('Missing permission: override_financial_terms');
        }

        $limits = [
            'creation_fee_cents' => self::MAX_CENTS,
            'ticket_fee_flat_cents' => self::MAX_CENTS,
            'ticket_fee_bps' => self::MAX_BPS,
            'processing_fee_bps' => self::MAX_BPS,
            'minimum_charge_cents' => self::MAX_CENTS,
            'payout_delay_business_days' => self::MAX_DELAY_DAYS,
        ];

        foreach ($limits as $key => $max) {
            $value = $values[$key] ?? null;

            if (! is_int($value) || $value < 0 || $value > $max) {
                throw new DomainException("Check the value for {$key}: it must be a whole number from 0 to {$max}.");
            }
        }

        DB::transaction(function () use ($event, $admin, $values, $limits) {
            $locked = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();

            if ($locked->is_free) {
                throw new DomainException('Free events carry no fees, so there is nothing to change.');
            }

            $terms = EventFinancialTerms::where('event_id', $locked->id)->lockForUpdate()->firstOrFail();

            if ($locked->creation_fee_paid_at !== null && $values['creation_fee_cents'] !== (int) $terms->creation_fee_cents) {
                throw new DomainException('The creation fee has already been paid, so it cannot be changed.');
            }

            $terms->forceFill(array_merge(
                array_intersect_key($values, $limits),
                ['overridden_by' => $admin->id, 'overridden_at' => now()],
            ))->save();
        });
    }
}