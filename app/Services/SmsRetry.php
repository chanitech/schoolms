<?php

namespace App\Services;

use App\Models\School;
use App\Models\SmsLog;
use Illuminate\Support\Facades\Cache;

/**
 * Sends again the SMS that never reached Beem: the server could not look
 * up or connect to it (SmsService::neverReached()), for example
 * "cURL error 28: Resolving timed out" when its DNS was slow for a moment.
 * SmsService already tries three times within a few seconds; this catches
 * longer outages. It runs when anyone opens ShulePRO (SendDueSchoolSms),
 * at most every few minutes, for messages of the last hours, and stops
 * after a few tries or once the same text reached that number.
 */
class SmsRetry
{
    public const WITHIN_HOURS = 24;
    public const MAX_TRIES = 4;        // the first send and three more
    public const EVERY_MINUTES = 5;
    public const PER_RUN = 20;

    /** @return int|null SMS sent again, or null when it is not time yet */
    public static function resendIfDue(School $school): ?int
    {
        if (! Cache::add("sms-retry:{$school->id}", 1, now()->addMinutes(self::EVERY_MINUTES))) {
            return null;
        }

        return self::resend($school);
    }

    public static function resend(School $school): int
    {
        $bound = app()->bound('currentSchool');
        if (! $bound) app()->instance('currentSchool', $school);
        try {
            $sms = app(SmsService::class);
            $sent = 0;
            foreach (self::waiting($school)->take(self::PER_RUN) as $log) {
                $sent += $sms->sendSingle($log->recipient_phone, $log->message, $log->category, $log->recipient_name, $log->dedupe_key)['sent'];
            }

            return $sent;
        } finally {
            if (! $bound) app()->forgetInstance('currentSchool');
        }
    }

    /**
     * The latest failed try of each text (number and message) that never
     * reached Beem, has not reached that number since and has tries left.
     *
     * @return \Illuminate\Support\Collection<int, SmsLog>
     */
    public static function waiting(School $school)
    {
        $logs = SmsLog::withoutGlobalScope('school')->where('school_id', $school->id)
            ->where('created_at', '>=', now()->subHours(self::WITHIN_HOURS))
            ->orderBy('id')->get(['id', 'category', 'dedupe_key', 'recipient_name', 'recipient_phone', 'message', 'status', 'error_message', 'created_at']);

        return $logs->groupBy(fn (SmsLog $l) => $l->recipient_phone . "\n" . $l->message)
            ->filter(function ($tries) {
                $last = $tries->last();

                return $last->status === 'failed'
                    && SmsService::neverReached($last->error_message)
                    && ! $tries->contains('status', 'sent')
                    && $tries->where('status', 'failed')->count() < self::MAX_TRIES;
            })
            ->map->last()
            ->values();
    }

    /** Whether a failed row will be sent again by itself (shown on Sent SMS). */
    public static function willRetry(SmsLog $log): bool
    {
        return $log->status === 'failed'
            && SmsService::neverReached($log->error_message)
            && $log->created_at?->gte(now()->subHours(self::WITHIN_HOURS))
            && SmsLog::where('recipient_phone', $log->recipient_phone)->where('message', $log->message)
                ->where('status', 'failed')->where('created_at', '>=', now()->subHours(self::WITHIN_HOURS))->count() < self::MAX_TRIES;
    }
}
