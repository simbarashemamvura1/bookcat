<?php

namespace App\Console\Commands;

use App\Services\PaymentReconciler;
use Illuminate\Console\Command;

class ReconcilePayments extends Command
{
    protected $signature = 'checkout:reconcile';

    protected $description = 'Ask the payment provider about payments still waiting, so a missed webhook cannot leave a buyer who paid with no tickets.';

    public function handle(PaymentReconciler $reconciler): int
    {
        $this->info('Checked '.$reconciler->run().' payment(s).');

        return self::SUCCESS;
    }
}
