<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            // The rate and amount charged on this ticket, frozen at purchase like the fees.
            $table->unsignedInteger('tax_rate_ppm')->default(0);
            $table->unsignedInteger('tax_cents')->default(0);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('tax_cents')->default(0);
            $table->string('tax_label', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn(['tax_rate_ppm', 'tax_cents']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['tax_cents', 'tax_label']);
        });
    }
};