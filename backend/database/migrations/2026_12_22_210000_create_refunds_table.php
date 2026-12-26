<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per refund an admin issues: who, why, how much, and whether Stripe has paid it out yet.
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders');
            $table->foreignId('payment_id')->nullable()->constrained('payments'); // null only for a refund of 0 (free tickets)
            $table->unsignedInteger('amount_cents');   // ticket prices plus their tax: what the buyer gets back
            $table->unsignedInteger('tax_cents')->default(0); // the tax part of amount_cents
            $table->string('currency', 3);
            $table->string('reason', 30);              // buyer_request | event_cancelled | duplicate | other
            $table->string('note', 500)->nullable();   // the admin's note, never shown to the buyer
            $table->string('status', 20)->default('pending'); // pending | succeeded
            $table->foreignId('issued_by')->nullable()->constrained('business_accounts')->nullOnDelete();
            $table->timestamp('succeeded_at')->nullable();
            $table->timestamps();

            $table->index('order_id');
            $table->index('status');
        });

        // Which refund gave each ticket back.
        Schema::table('tickets', function (Blueprint $table) {
            $table->foreignId('refund_id')->nullable()->constrained('refunds')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('refund_id');
        });

        Schema::dropIfExists('refunds');
    }
};
