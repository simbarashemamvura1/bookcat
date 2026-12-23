<?php

namespace App\Console\Commands;

use App\Services\PaymentReconciler;
use App\Services\RefundAdmin;
use Illuminate\Console\Command;

class ReconcilePayments extends Command
{
    protected $signature = 'checkout:reconcile';

    protected $description = 'Ask the payment provider about payments still waiting (so a missed webhook cannot leave a buyer with no tickets), and resend refunds it could not take earlier.';

    public function handle(PaymentReconciler $reconciler, RefundAdmin $refunds): int
    {
        $this->info('Checked '.$reconciler->run().' payment(s).');
        $this->info('Retried '.$refunds->retryPending().' refund(s).');

        return self::SUCCESS;
    }
}
