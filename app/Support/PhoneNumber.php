<?php

namespace App\Support;

/**
 * Tanzanian phone numbers in one form. Parents and staff write the same
 * number as 0713 000 000, +255 713 000 000 or 255713000000; the school's
 * normal form is 0713000000, and two numbers are the same when their last
 * nine digits are.
 */
class PhoneNumber
{
    /** Last nine digits, the part every way of writing a Tanzanian number shares. */
    public static function key(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return strlen($digits) >= 9 ? substr($digits, -9) : null;
    }

    /**
     * The normal form, 0713000000. A number that is not Tanzanian (another
     * country code) keeps its digits, with + in front if it had one.
     */
    public static function local(?string $phone): ?string
    {
        $raw = trim((string) $phone);
        $digits = preg_replace('/\D+/', '', $raw);

        if (strlen($digits) === 9 || (strlen($digits) === 10 && $digits[0] === '0') || (strlen($digits) === 12 && str_starts_with($digits, '255'))) {
            return '0'.substr($digits, -9);
        }
        if ($digits === '') {
            return null;
        }

        return (str_starts_with($raw, '+') ? '+' : '').$digits;
    }
}
