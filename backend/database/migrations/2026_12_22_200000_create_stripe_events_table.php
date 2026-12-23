<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A record of every message Stripe sends us and what we did with it.
        // It is the first place to look when a live payment does not behave.
        Schema::create('stripe_events', function (Blueprint $table) {
            $table->id();
            $table->string('stripe_event_id', 64)->unique(); // Stripe's own id, so a replay finds its row
            $table->string('type', 80);
            $table->string('provider_reference')->nullable()->index(); // the payment intent id, when it is ours
            $table->string('outcome', 40)->default('received');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_events');
    }
};
