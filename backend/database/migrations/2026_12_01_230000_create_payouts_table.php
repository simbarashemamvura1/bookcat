<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('payouts', function (Blueprint $table) {
            $table->id();

            // One payout per event. Money is a snapshot of the statement at the moment it was recorded.
            $table->foreignId('event_id')->unique()->constrained('events');
            $table->foreignId('organizer_id')->constrained('organizers');
            $table->string('currency', 3);

            $table->unsignedInteger('tickets_count');
            $table->unsignedInteger('comp_tickets_count')->default(0);
            $table->integer('gross_cents');                 // paid tickets at list price
            $table->integer('discount_cents');
            $table->integer('refund_cents');
            $table->integer('tax_cents')->default(0);       // reserved until tax is built
            $table->integer('fee_cents');                   // Bookcat + processing fees kept
            $table->integer('topup_cents')->default(0);     // minimum-charge top-up
            $table->integer('net_cents');                   // what the organizer is paid

            $table->date('eligible_on');
            $table->date('paid_on');
            $table->string('method', 32);                   // etransfer | bank_transfer | cheque | other
            $table->string('reference', 100);
            $table->text('notes')->nullable();

            $table->foreignId('recorded_by')->constrained('business_accounts');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payouts');
    }
};