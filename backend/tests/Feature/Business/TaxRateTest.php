<?php

namespace Tests\Feature\Business;

use App\Models\TaxRate;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class TaxRateTest extends TestCase
{
    use RefreshDatabase;

    /** RefreshDatabase wipes whatever database is configured. Refuse to touch anything but the test one. */
    protected function beforeRefreshingDatabase(): void
    {
        $name = DB::connection()->getDatabaseName();

        if ($name !== 'bookcat_test') {
            throw new RuntimeException("Refusing to run: tests point at '{$name}', not 'bookcat_test'.");
        }
    }

    public function test_tax_rounds_half_up(): void
    {
        $this->assertSame(650, TaxRate::taxFor(5000, 130000));   // 13% of 50.00
        $this->assertSame(749, TaxRate::taxFor(4999, 149750));   // 14.975% of 49.99 = 7.486
        $this->assertSame(0, TaxRate::taxFor(0, 130000));
        $this->assertSame(0, TaxRate::taxFor(5000, 0));
    }

    public function test_a_venue_finds_its_rate_by_code_or_by_province_name(): void
    {
        $byName = new Venue(['country' => 'CA', 'region' => 'Ontario']);
        $byCode = new Venue(['country' => 'ca', 'region' => ' on ']);
        $quebec = new Venue(['country' => 'CA', 'region' => 'QC']);

        $this->assertSame(130000, TaxRate::forVenue($byName)?->rate_ppm);
        $this->assertSame(130000, TaxRate::forVenue($byCode)?->rate_ppm);
        $this->assertSame('GST + QST 14.975%', TaxRate::forVenue($quebec)?->displayLabel());
    }

    public function test_a_region_with_no_rate_has_none(): void
    {
        $this->assertNull(TaxRate::forVenue(new Venue(['country' => 'US', 'region' => 'NY'])));
        $this->assertNull(TaxRate::forVenue(new Venue(['country' => 'CA', 'region' => ''])));
        $this->assertNull(TaxRate::forVenue(null));
    }

    public function test_every_canadian_province_and_territory_is_seeded(): void
    {
        $this->assertSame(13, TaxRate::where('country', 'CA')->count());
    }

    public function test_currency_follows_the_venue_country(): void
    {
        $this->assertSame('CAD', (new Venue(['country' => 'CA']))->currency());
        $this->assertSame('USD', (new Venue(['country' => 'us']))->currency());
        $this->assertNull((new Venue(['country' => 'MX']))->currency());

        $this->assertSame(125, config('bookcat.fees.USD.ticket_fee_flat_cents'));
    }
}