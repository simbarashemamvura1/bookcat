<?php

namespace App\Support;

/** One place for turning integer cents into text, so every screen shows money the same way. */
final class Money
{
    public static function amount(int $cents): string
    {
        return number_format($cents / 100, 2);
    }

    public static function format(int $cents, string $currency): string
    {
        return self::amount($cents).' '.$currency;
    }
}