<?php

namespace App\Domain\Billing;

use InvalidArgumentException;

final class AdmissionPrice
{
    // Initial supported currencies all use two decimal minor units.
    public const CURRENCIES = ['CAD', 'USD', 'EUR', 'GBP', 'MXN', 'AUD', 'NZD', 'CHF', 'BRL'];

    public const MAX_MINOR = 99999999;

    public static function toMinor(string $amount): int
    {
        if (preg_match('/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/', $amount) !== 1) {
            throw new InvalidArgumentException('Use a positive decimal amount with at most two decimal places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $minor = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        if ($minor < 1 || $minor > self::MAX_MINOR) {
            throw new InvalidArgumentException('Admission price must be between 0.01 and 999999.99.');
        }

        return $minor;
    }

    public static function format(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function valid(?int $minor, ?string $currency): bool
    {
        return $minor !== null && $minor > 0 && $minor <= self::MAX_MINOR
            && in_array($currency, self::CURRENCIES, true);
    }
}
