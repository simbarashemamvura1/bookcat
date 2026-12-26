<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payout extends Model
{
    public const METHODS = [
        'etransfer' => 'Interac e-Transfer',
        'bank_transfer' => 'Bank transfer',
        'cheque' => 'Cheque',
        'other' => 'Other',
    ];

    // Payouts are created only by the payout service, never from a request.
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'paid_on' => 'date',
            'eligible_on' => 'date',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class, 'recorded_by');
    }
}