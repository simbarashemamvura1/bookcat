<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per message Stripe has sent us. Written only by the webhook controller.
 *
 * outcome: received | ignored | sold | refunded | refund_pending | unknown_payment | amount_mismatch
 */
class StripeEvent extends Model
{
    protected $fillable = [];
}
