<?php

namespace App\Models;

use App\Jobs\SendOrderTickets;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Order extends Model
{
    public const TYPE_PURCHASE = 'purchase';
    public const TYPE_COMP = 'comp';

    public const STATUS_PENDING = 'pending_payment';
    public const STATUS_PAID = 'paid';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_PARTIALLY_REFUNDED = 'partially_refunded';
    public const STATUS_REFUNDED = 'refunded';

    // Only what the buyer types. Type, event, status and money are set server-side.
    protected $fillable = ['buyer_name', 'buyer_email'];

    protected function casts(): array
    {
        return [
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            $order->reference ??= self::newReference();
        });

        // A sale is committed the moment an order becomes paid, whichever code path does it
        // (checkout, a late payment, a free order, later comp orders). The email job is queued
        // only after the surrounding transaction commits, so a rolled-back sale never sends tickets.
        static::saved(function (Order $order) {
            if ($order->status === self::STATUS_PAID && ($order->wasRecentlyCreated || $order->wasChanged('status'))) {
                DB::afterCommit(fn () => SendOrderTickets::dispatch($order->id));
            }
        });
    }

    /** Lowercased on write, so linking guest orders to an account is a plain equality match. */
    protected function buyerEmail(): Attribute
    {
        return Attribute::make(set: fn (string $value) => strtolower(trim($value)));
    }

    private static function newReference(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // no 0/O or 1/I

        do {
            $reference = 'BK-';
            for ($i = 0; $i < 8; $i++) {
                $reference .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (self::where('reference', $reference)->exists());

        return $reference;
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function attendeeAccount(): BelongsTo
    {
        return $this->belongsTo(AttendeeAccount::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /** Totals always come from the tickets, so an order can never disagree with its own lines. */
    public function recalculateTotals(): void
    {
        $tickets = $this->tickets()->get(['list_price_cents', 'discount_cents', 'price_paid_cents', 'tax_cents']);

        $tax = (int) $tickets->sum('tax_cents');

        $this->forceFill([
            'subtotal_cents' => (int) $tickets->sum('list_price_cents'),
            'discount_cents' => (int) $tickets->sum('discount_cents'),
            'tax_cents' => $tax,
            // What the buyer pays: ticket prices after coupons, plus tax. Fees are absorbed by the organizer.
            'total_cents' => (int) $tickets->sum('price_paid_cents') + $tax,
        ])->save();
    }
}
