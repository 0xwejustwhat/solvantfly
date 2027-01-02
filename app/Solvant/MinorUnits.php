<?php

declare(strict_types=1);

namespace FireflyIII\Solvant;

/** Never silently truncate a native fractional cent into financial evidence. */
final class MinorUnits
{
    public static function cents(string $amount): int
    {
        History::require((bool)preg_match('/^-?\d+(?:\.\d+)?$/D', $amount), 'Invalid native amount');
        $parts = explode('.', $amount, 2);
        History::require(trim(substr($parts[1] ?? '', 2), '0') === '', 'Native amount has sub-cent precision');
        $cents = bcmul($amount, '100', 0);
        History::require(bccomp($cents, (string)PHP_INT_MAX, 0) <= 0 && bccomp($cents, (string)PHP_INT_MIN, 0) >= 0, 'Native amount exceeds integer capacity');
        return (int)$cents;
    }
}
