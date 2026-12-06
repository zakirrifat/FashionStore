<?php

namespace App\Support;

class Money
{
    /** Format cents as "$1,250" or "$99.50" (symbol from config/shop.php). */
    public static function format(?int $cents, ?string $symbol = null): string
    {
        if ($cents === null) {
            return '';
        }

        $decimals = $cents % 100 === 0 ? 0 : 2;

        return ($symbol ?? config('shop.currency_symbol', '$')).number_format($cents / 100, $decimals, '.', ',');
    }
}
