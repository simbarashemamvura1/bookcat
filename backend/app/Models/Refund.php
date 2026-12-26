<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Refund extends Model
{
    public const STATUS_PENDING = 'pending';     // decided and recorded, not yet confirmed by the provider
    public const STATUS_SUCCEEDED = 'succeeded';

    public const REASON_BUYER_REQUEST = 'buyer_request';
    public const REASON_EVENT_CANCELLED = 'event_cancelled';
    public const REASON_DUPLICATE = 'duplicate';
    public const REASON_OTHER = 'other';

    public const REASONS = [
        self::REASON_BUYER_REQUEST => 'Buyer asked to cancel',
        self::REASON_EVENT_CANCELLED => 'Event cancelled',
        self::REASON_DUPLICATE => 'Duplicate purchase',
        self::REASON_OTHER => 'Other (explain in the note)',
    ];

    // Refunds are created and changed only by the refund service, never from a request.
    protected $fillable = [];

    protected function casts(): array
    {
        return ['succeeded_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class, 'issued_by');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }
}
