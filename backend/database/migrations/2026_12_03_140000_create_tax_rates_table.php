<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_rates', function (Blueprint $table) {
            $table->id();
            $table->string('country', 2);          // CA | US
            $table->string('region', 64);          // province or state code, upper case
            $table->string('label', 40);           // shown to buyers: "HST", "GST + QST"
            $table->unsignedInteger('rate_ppm');   // parts per million: 5% = 50000, 14.975% = 149750
            $table->timestamps();

            $table->unique(['country', 'region']);
        });

        // Canada: standard federal and provincial sales tax. These are a starting point and must be
        // confirmed by an accountant (provincial taxes such as BC PST are not included).
        $rows = [
            ['AB', 'GST', 50000],
            ['BC', 'GST', 50000],
            ['MB', 'GST', 50000],
            ['NB', 'HST', 150000],
            ['NL', 'HST', 150000],
            ['NS', 'HST', 140000],
            ['NT', 'GST', 50000],
            ['NU', 'GST', 50000],
            ['ON', 'HST', 130000],
            ['PE', 'HST', 150000],
            ['QC', 'GST + QST', 149750],
            ['SK', 'GST', 50000],
            ['YT', 'GST', 50000],
        ];

        $now = now();

        DB::table('tax_rates')->insert(array_map(fn (array $row) => [
            'country' => 'CA',
            'region' => $row[0],
            'label' => $row[1],
            'rate_ppm' => $row[2],
            'created_at' => $now,
            'updated_at' => $now,
        ], $rows));
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_rates');
    }
};