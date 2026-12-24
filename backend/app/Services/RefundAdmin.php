<?php

namespace App\Services;

use App\Contracts\PaymentProvider;
use App\Jobs\SendRefundNotice;
use App\Models\BusinessAccount;
use App\Models\Event;
use App\Models\EventSeat;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\Ticket;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An admin gives money back on an order, for the whole order or for chosen tickets.
 *
 * - The buyer gets the ticket price plus its tax. Bookcat's own fee is returned too (a refunded ticket
 *   keeps only the processing fee in the payout statement), and Stripe keeps its fee: the organizer bears it.
 * - The decision (tickets refunded, seats freed, order status) is committed first, in one transaction.
 *   Only then is the provider asked to send the money. If it cannot, the refund stays pending and is retried.
 * - Once an event has been paid out the numbers are frozen, so refunds are refused from then on.
 */
class RefundAdmin
{
    private const NOTE_MAX = 500;

    public function __construct(
        private readonly PaymentProvider $provider,
        private readonly SeatBroadcaster $broadcaster,
    ) {
    }

    /** @param int[] $ticketIds */
    public function refund(Order $order, BusinessAccount $admin, array $ticketIds, string $reason, ?string $note = null): Refund
    {
        if (! $admin->hasPermission('issue_refund')) {
            throw new AuthorizationException('Missing permission: issue_refund');
        }

        if (! array_key_exists($reason, Refund::REASONS)) {
            throw new DomainException('Choose why the refund is being issued.');
        }

        $note = $note === null ? null : trim($note);

        if ($reason === Refund::REASON_OTHER && ($note === null || $note === '')) {
            throw new DomainException('Add a note explaining the refund.');
        }

        if ($note !== null && mb_strlen($note) > self::NOTE_MAX) {
            throw new DomainException('The note is too long (500 characters at most).');
        }

        $ids = array_values(array_unique(array_map('intval', $ticketIds)));

        if ($ids === [] || in_array(0, $ids, true)) {
            throw new DomainException('Choose at least one ticket to refund.');
        }

        $refund = DB::transaction(function () use ($order, $admin, $ids, $reason, $note) {
            // Lock order: payment first, then order, then event (the same order checkout uses).
            $payment = Payment::where('order_id', $order->id)
                ->where('status', Payment::STATUS_SUCCEEDED)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $event = Event::whereKey($locked->event_id)->lockForUpdate()->firstOrFail();

            if ($locked->type !== Order::TYPE_PURCHASE
                || ! in_array($locked->status, [Order::STATUS_PAID, Order::STATUS_PARTIALLY_REFUNDED], true)) {
                throw new DomainException('Only paid purchase orders can be refunded.');
            }

            if (Payout::where('event_id', $event->id)->exists()) {
                throw new DomainException('This event has already been paid out, so its numbers are frozen. Refund this buyer outside the platform and tell the team.');
            }

            /** @var Collection<int, Ticket> $tickets */
            $tickets = Ticket::where('order_id', $locked->id)->whereIn('id', $ids)->lockForUpdate()->get();

            if ($tickets->count() !== count($ids)) {
                throw new DomainException('One of those tickets is not on this order.');
            }

            foreach ($tickets as $ticket) {
                if ($ticket->status !== Ticket::STATUS_VALID || $ticket->kind !== Ticket::KIND_PAID) {
                    throw new DomainException('One of those tickets cannot be refunded (it is already refunded, cancelled or not a paid ticket).');
                }
            }

            $tax = (int) $tickets->sum('tax_cents');
            $amount = (int) $tickets->sum('price_paid_cents') + $tax;

            if ($amount > 0) {
                if (! $payment) {
                    throw new DomainException('This order has no completed payment to refund.');
                }

                $pending = (int) Refund::where('payment_id', $payment->id)->where('status', Refund::STATUS_PENDING)->sum('amount_cents');

                if ((int) $payment->refunded_cents + $pending + $amount > (int) $payment->amount_cents) {
                    throw new DomainException('That would refund more than the buyer paid.');
                }
            }

            $refund = new Refund();
            $refund->forceFill([
                'order_id' => $locked->id,
                'payment_id' => $amount > 0 ? $payment->id : null,
                'amount_cents' => $amount,
                'tax_cents' => $tax,
                'currency' => $locked->currency,
                'reason' => $reason,
                'note' => $note === '' ? null : $note,
                'status' => Refund::STATUS_PENDING,
                'issued_by' => $admin->id,
            ])->save();

            Ticket::whereIn('id', $tickets->pluck('id'))->update([
                'status' => Ticket::STATUS_REFUNDED,
                'refunded_at' => now(),
                'refund_id' => $refund->id,
            ]);

            // A refunded ticket frees its seat for resale.
            $seatIds = $tickets->pluck('event_seat_id')->filter()->all();

            if ($seatIds !== []) {
                $seats = EventSeat::whereIn('id', $seatIds)->where('status', EventSeat::STATUS_SOLD)->lockForUpdate()->get();

                EventSeat::whereIn('id', $seats->pluck('id'))->update(['status' => EventSeat::STATUS_AVAILABLE]);

                $this->broadcaster->available($event, $seats->pluck('seat_key')->all());
            }

            $stillValid = Ticket::where('order_id', $locked->id)->where('status', Ticket::STATUS_VALID)->exists();

            $locked->forceFill([
                'status' => $stillValid ? Order::STATUS_PARTIALLY_REFUNDED : Order::STATUS_REFUNDED,
            ])->save();

            // The buyer hears about it only once the decision is final.
            DB::afterCommit(fn () => SendRefundNotice::dispatch($refund->id));

            return $refund;
        });

        // Talking to the provider happens outside the database transaction.
        $this->settle($refund);

        return $refund->refresh();
    }

    /**
     * Ask the provider to send the money, then record that it did. Safe to repeat: the provider
     * gets a fixed idempotency key, and a refund that is already done is left alone.
     */
    public function settle(Refund $refund): bool
    {
        $fresh = Refund::whereKey($refund->id)->first();

        if (! $fresh) {
            return false;
        }

        if ($fresh->status !== Refund::STATUS_PENDING) {
            return $fresh->status === Refund::STATUS_SUCCEEDED;
        }

        if ($fresh->amount_cents > 0) {
            $payment = Payment::findOrFail($fresh->payment_id);

            try {
                $this->provider->refund(
                    $payment->provider_reference,
                    (int) $fresh->amount_cents,
                    'refund:'.$fresh->reason,
                    'admin-refund-'.$fresh->id,
                );
            } catch (Throwable $e) {
                Log::warning('Refund not completed at the provider; it stays pending and will be retried.', [
                    'refund_id' => $fresh->id,
                    'order_id' => $fresh->order_id,
                    'amount_cents' => $fresh->amount_cents,
                    'provider_reference' => $payment->provider_reference,
                    'error' => get_class($e).': '.$e->getMessage(),
                ]);
                report($e);

                return false; // stays pending; checkout:reconcile retries it
            }
        }

        DB::transaction(function () use ($fresh) {
            $locked = Refund::whereKey($fresh->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== Refund::STATUS_PENDING) {
                return;
            }

            if ($locked->amount_cents > 0) {
                $payment = Payment::whereKey($locked->payment_id)->lockForUpdate()->firstOrFail();
                $refunded = (int) $payment->refunded_cents + (int) $locked->amount_cents;

                $payment->forceFill([
                    'refunded_cents' => $refunded,
                    'status' => $refunded >= (int) $payment->amount_cents ? Payment::STATUS_REFUNDED : $payment->status,
                ])->save();
            }

            $locked->forceFill(['status' => Refund::STATUS_SUCCEEDED, 'succeeded_at' => now()])->save();
        });

        return true;
    }

    /** Housekeeping: send refunds the provider could not take earlier. Returns how many were attempted. */
    public function retryPending(): int
    {
        $attempted = 0;

        Refund::where('status', Refund::STATUS_PENDING)
            ->where('created_at', '<', now()->subMinute()) // do not race the refund that is still being sent
            ->orderBy('id')
            ->chunkById(50, function ($refunds) use (&$attempted) {
                foreach ($refunds as $refund) {
                    $attempted++;
                    $this->settle($refund);
                }
            });

        return $attempted;
    }

    /**
     * What the admin should know before refunding: does the buyer meet the 48-hour rule, and what does
     * the organizer's own policy say? Only a hint: the admin decides.
     */
    public static function policyHint(Order $order): string
    {
        $event = $order->event;

        $within48 = $order->paid_at !== null && $order->paid_at->gt(now()->subHours(48));
        $farEnough = $event?->starts_at !== null && $event->starts_at->gte(now()->addDays(7));

        if ($within48 && $farEnough) {
            $lines = ['The 48-hour rule is met: the buyer may cancel for a full refund.'];
        } else {
            $why = array_filter([
                $within48 ? null : 'bought more than 48 hours ago',
                $farEnough ? null : 'the event is less than 7 days away',
            ]);

            $lines = ['The 48-hour rule is not met ('.implode(', ', $why).'), so the organizer\'s refund policy applies.'];
        }

        $policy = trim((string) $event?->refund_policy);
        $lines[] = $policy === ''
            ? 'The organizer has not written a refund policy.'
            : 'Organizer policy: '.mb_substr($policy, 0, 300);
        $lines[] = 'If the organizer cancelled the event, refund the full price. The buyer gets back the price and the tax; Stripe keeps its processing fee.';

        return implode(' ', $lines);
    }
}
