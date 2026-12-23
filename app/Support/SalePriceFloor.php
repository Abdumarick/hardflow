<?php

namespace App\Support;

use App\Models\Business;

final class SalePriceFloor
{
    public static function enforced(Business $business): bool
    {
        return ! (bool) $business->settings()->where('key', 'allow_selling_below_cost')->first()?->value;
    }

    public static function perUnit(string $averageCost, string $conversion): string
    {
        return bcmul($averageCost, $conversion, 2);
    }

    public static function belowMinimum(string $unitPrice, string $quantity, string $netTotal, string $minimum): bool
    {
        return bccomp($unitPrice, $minimum, 2) < 0
            || bccomp($netTotal, bcmul($minimum, $quantity, 2), 2) < 0;
    }
}
