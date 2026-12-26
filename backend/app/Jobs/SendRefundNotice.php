<?php

namespace App\Jobs;

use App\Mail\RefundIssuedEmail;
use App\Models\Refund;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/** Tells the buyer a refund was issued. */
class SendRefundNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var int[] */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $refundId)
    {
    }

    public function handle(): void
    {
        $refund = Refund::with('order')->find($this->refundId);

        if (! $refund || ! $refund->order) {
            return;
        }

        Mail::to($refund->order->buyer_email)->send(new RefundIssuedEmail($refund));
    }
}
