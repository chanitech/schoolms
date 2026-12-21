<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The banks that take school fees (config/fees.php) and which payments an
 * accountant handles: an accountant given a bank (users.fee_bank) sees,
 * verifies and flags only the payments made through that bank.
 */
class FeeBanks
{
    /** @return array<string, string> code => name */
    public static function all(): array
    {
        return (array) config('fees.banks', []);
    }

    public static function codes(): array
    {
        return array_keys(self::all());
    }

    public static function name(?string $code): ?string
    {
        return $code ? (self::all()[$code] ?? strtoupper($code)) : null;
    }

    /** The bank a text names ("NMB Bank", "nmb", "CRDB deposit"), or null. */
    public static function fromText(?string $text): ?string
    {
        $text = mb_strtolower(trim((string) $text));
        if ($text === '') {
            return null;
        }

        foreach (self::all() as $code => $name) {
            if ($text === $code || $text === mb_strtolower($name)
                || preg_match('/\b'.preg_quote($code, '/').'\b/', $text)) {
                return $code;
            }
        }

        return null;
    }

    /** The bank this user handles, or null for everyone else. */
    public static function of(?User $user): ?string
    {
        $bank = $user?->fee_bank;

        return $bank && array_key_exists($bank, self::all()) ? $bank : null;
    }

    /** Limits a payments query to the user's bank, when they have one. */
    public static function limit(Builder $query, ?User $user): Builder
    {
        $bank = self::of($user);

        return $bank ? $query->where('bank', $bank) : $query;
    }

    /** A bank's accountant may only open their bank's payments. */
    public static function allows(?User $user, Payment $payment): bool
    {
        $bank = self::of($user);

        return $bank === null || $payment->bank === $bank;
    }
}
