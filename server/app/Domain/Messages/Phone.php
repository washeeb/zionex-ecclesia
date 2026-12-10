<?php

namespace App\Domain\Messages;

/** Phone numbers for SMS, written as international digits without "+": 024 123 4567 in Ghana is 233241234567. */
final class Phone
{
    public static function normalise(?string $number, string $countryCode): ?string
    {
        $raw = trim((string) $number);
        $digits = preg_replace('/\D/', '', $raw);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($raw, '+')) {
            // Already international.
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = $countryCode.substr($digits, 1);
        } elseif (strlen($digits) <= 9) {
            $digits = $countryCode.$digits;
        }

        return strlen($digits) >= 10 && strlen($digits) <= 15 ? $digits : null;
    }

    /** Shown in lists: the last digits only. */
    public static function hint(?string $digits): ?string
    {
        return $digits ? '…'.substr($digits, -4) : null;
    }
}
