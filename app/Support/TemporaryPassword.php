<?php

namespace App\Support;

/**
 * One-time passwords for new guardian accounts, e.g. "K7MQ-4TPZ".
 * Random, so a parent's phone number is never their password; the parent
 * replaces it with their own the first time they log in. No 0/O or 1/I/L,
 * so it can be read out or copied from paper without mistakes.
 */
class TemporaryPassword
{
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function generate(): string
    {
        $chars = '';
        $max = strlen(self::ALPHABET) - 1;

        for ($i = 0; $i < 8; $i++) {
            $chars .= self::ALPHABET[random_int(0, $max)];
        }

        return substr($chars, 0, 4).'-'.substr($chars, 4);
    }
}
