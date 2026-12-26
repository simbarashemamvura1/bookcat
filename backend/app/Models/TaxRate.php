<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaxRate extends Model
{
    protected $fillable = ['country', 'region', 'label', 'rate_ppm'];

    private const CA_REGIONS = [
        'ALBERTA' => 'AB',
        'BRITISH COLUMBIA' => 'BC',
        'MANITOBA' => 'MB',
        'NEW BRUNSWICK' => 'NB',
        'NEWFOUNDLAND AND LABRADOR' => 'NL',
        'NEWFOUNDLAND' => 'NL',
        'NOVA SCOTIA' => 'NS',
        'NORTHWEST TERRITORIES' => 'NT',
        'NUNAVUT' => 'NU',
        'ONTARIO' => 'ON',
        'PRINCE EDWARD ISLAND' => 'PE',
        'QUEBEC' => 'QC',
        'SASKATCHEWAN' => 'SK',
        'YUKON' => 'YT',
    ];

    /** Upper case, trimmed, and Canadian province names turned into their two-letter codes. */
    public static function normalizeRegion(string $country, string $region): string
    {
        $region = strtoupper(trim($region));

        if (strtoupper(trim($country)) === 'CA') {
            return self::CA_REGIONS[$region] ?? $region;
        }

        return $region;
    }

    /** The rate for a venue's province or state, or null when none has been set up. */
    public static function forVenue(?Venue $venue): ?self
    {
        if (! $venue || ! $venue->country || ! $venue->region) {
            return null;
        }

        return self::where('country', strtoupper($venue->country))
            ->where('region', self::normalizeRegion($venue->country, $venue->region))
            ->first();
    }

    /** Tax on one ticket price, rounded half up: 5.00 at 13% is 0.65. */
    public static function taxFor(int $priceCents, int $ratePpm): int
    {
        return intdiv($priceCents * $ratePpm + 500000, 1000000);
    }

    public function percent(): string
    {
        return rtrim(rtrim(number_format($this->rate_ppm / 10000, 3, '.', ''), '0'), '.');
    }

    /** "HST 13%" */
    public function displayLabel(): string
    {
        return $this->label.' '.$this->percent().'%';
    }
}