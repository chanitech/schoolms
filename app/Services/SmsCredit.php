<?php

namespace App\Services;

use App\Models\SmsLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The SMS credit summary at the top of the SMS pages: the credit left on the
 * server's Beem account (shared by every school that sends through it), what
 * the open school used this month, and how long the credit lasts at the last
 * 30 days' pace.
 *
 * Beem is asked at most every 5 minutes (a failed answer is kept 1 minute),
 * so opening the SMS pages never waits on Beem; "Check now" asks again.
 */
class SmsCredit
{
    public const BALANCE_URL = 'https://apisms.beem.africa/public/v1/vendors/balance';

    /** Below this many days at the recent pace (or credits when nothing was sent lately), the credit shows as low. */
    public const LOW_DAYS = 14;
    public const LOW_CREDITS = 200;

    /** @return array{ok: bool, balance: ?float, error: ?string, checked_at: string} */
    public static function balance(bool $fresh = false): array
    {
        $key = (string) config('services.beem.api_key');
        $secret = (string) config('services.beem.secret_key');
        if ($key === '' || $secret === '') {
            return ['ok' => false, 'balance' => null, 'error' => 'SMS is not set up: BEEM_API_KEY and BEEM_SECRET_KEY are not in the server\'s .env file.', 'checked_at' => now()->toIso8601String()];
        }

        $cacheKey = 'beem-credit:' . md5($key);
        if (! $fresh && is_array($cached = Cache::get($cacheKey))) {
            return $cached;
        }

        try {
            $response = Http::withBasicAuth($key, $secret)->acceptJson()->connectTimeout(5)->timeout(8)->get(self::BALANCE_URL);
            $balance = $response->json('data.credit_balance') ?? $response->json('credit_balance') ?? $response->json('balance');
            $result = $response->successful() && is_numeric($balance)
                ? ['ok' => true, 'balance' => (float) $balance, 'error' => null]
                : ['ok' => false, 'balance' => null, 'error' => SmsService::explain($response, (string) config('services.beem.sender_id'))];
        } catch (Throwable $e) {
            $result = ['ok' => false, 'balance' => null, 'error' => 'Beem could not be reached: ' . $e->getMessage()];
        }

        $result['checked_at'] = now()->toIso8601String();
        Cache::put($cacheKey, $result, $result['ok'] ? 300 : 60);

        return $result;
    }

    /** SMS a message is charged as (plain text: 160 characters, or 153 each when longer). */
    public static function parts(string $message): int
    {
        $length = mb_strlen($message);

        return $length <= 160 ? 1 : (int) ceil($length / 153);
    }

    /** Credits used by sent messages: grouped by text, since one announcement goes to many parents. */
    private static function used($query): array
    {
        $rows = $query->where('status', 'sent')->selectRaw('message, count(*) as n')->groupBy('message')->get();

        return [
            'messages' => (int) $rows->sum('n'),
            'credits' => (int) $rows->sum(fn ($r) => self::parts((string) $r->message) * (int) $r->n),
        ];
    }

    public static function summary(bool $fresh = false): array
    {
        $balance = self::balance($fresh);
        $monthStart = now()->startOfMonth();

        $month = self::used(SmsLog::query()->where('created_at', '>=', $monthStart));
        $today = self::used(SmsLog::query()->where('created_at', '>=', now()->startOfDay()));
        $failed = SmsLog::query()->where('created_at', '>=', $monthStart)->where('status', 'failed')->count();

        // The credit is the whole Beem account's, so its pace counts every school's messages.
        $recent = self::used(SmsLog::withoutGlobalScope('school')->where('created_at', '>=', now()->subDays(30)));
        $perDay = $recent['credits'] / 30;
        $daysLeft = $balance['ok'] && $perDay > 0 ? (int) floor($balance['balance'] / $perDay) : null;

        $low = $balance['ok'] && ($daysLeft !== null ? $daysLeft < self::LOW_DAYS : $balance['balance'] < self::LOW_CREDITS);

        return compact('balance', 'month', 'today', 'failed', 'recent', 'daysLeft', 'low');
    }
}
