<?php

namespace App\Services;

use App\Models\School;
use App\Models\SmsLog;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Once a week (the user chose weekly to keep the SMS cost low) the staff in
 * the roles chosen (for example the registrar) get one SMS with how many
 * students were cleared to report since the last one (FirstTermClearance:
 * the year's first-term fees and any old debt paid) and the total so far.
 * Nothing is sent in a week nobody was cleared, and the names are on
 * Students -> Cleared to report. Switched on under SMS -> Automatic SMS
 * ("Students cleared to report -> staff"), with the day and hour.
 *
 * No cron is needed: SendDueSchoolSms calls sendIfDue() after a page of the
 * school is opened, so it goes out with the first visit after the time
 * chosen. sms:cleared-to-report does the same when a cron runs the
 * scheduler.
 */
class ClearedToReportSms
{
    public const TEMPLATES = [
        'sw' => [
            'digest' => 'Wanafunzi {new} wamekidhi kuripoti {year} tangu {since}. Jumla: {cleared} kati ya {total}. Orodha: ShulePRO > Cleared to report.',
            'digest_short' => 'Wanafunzi {new} wamekidhi kuripoti {year} tangu {since}. Jumla: {cleared}/{total}.',
        ],
        'en' => [
            'digest' => '{new} students cleared to report for {year} since {since}. Total: {cleared} of {total}. List: ShulePRO > Cleared to report.',
            'digest_short' => '{new} students cleared to report for {year} since {since}. Total: {cleared}/{total}.',
        ],
    ];

    public static function message(array $figures, string $language): string
    {
        $t = self::TEMPLATES[$language] ?? self::TEMPLATES['sw'];
        $vars = [
            'new' => number_format($figures['new']),
            'year' => $figures['year'],
            'since' => $figures['since']->format('d/m H:i'),
            'cleared' => number_format($figures['cleared']),
            'total' => number_format($figures['total']),
        ];

        return ParentSms::fit([ParentSms::render($t['digest'], $vars), ParentSms::render($t['digest_short'], $vars)]);
    }

    /**
     * The students cleared since the last SMS (else since the start of the
     * week), and the cleared and total counts of the Cleared to report page.
     *
     * @return array{year:?int, since:Carbon, new:int, cleared:int, total:int}
     */
    public static function figures(School $school, ?Carbon $now = null): array
    {
        $now ??= now();
        $year = FirstTermClearance::year($school);
        $last = SmsLog::withoutGlobalScope('school')->where('school_id', $school->id)
            ->where('category', 'cleared_staff')->where('status', 'sent')->max('created_at');
        $since = $last ? Carbon::parse($last) : $now->copy()->startOfWeek(Carbon::MONDAY);

        if ($year === null) {
            return ['year' => null, 'since' => $since, 'new' => 0, 'cleared' => 0, 'total' => 0];
        }

        $new = Student::withoutGlobalScope('school')->where('school_id', $school->id)->where('status', 'active')
            ->where('cleared_for_year', $year)->where('cleared_at', '>', $since)->where('cleared_at', '<=', $now)->count();
        if ($new === 0) {
            return ['year' => $year, 'since' => $since, 'new' => 0, 'cleared' => 0, 'total' => 0];
        }

        $rows = FirstTermClearance::overview($school, $year);

        return [
            'year' => $year,
            'since' => $since,
            'new' => $new,
            'cleared' => $rows->where('status.cleared', true)->count(),
            'total' => $rows->where('status.has_fees', true)->count(),
        ];
    }

    /** This week's sending time: the day and hour chosen (weeks start on Monday). */
    public static function sendAt(School $school, ?Carbon $now = null): Carbon
    {
        $s = ParentSms::settings($school);
        $day = min(7, max(1, (int) $s['cleared_day']));

        return ($now ?? now())->copy()->startOfWeek(Carbon::MONDAY)->addDays($day - 1)->setTime((int) $s['cleared_hour'], 0);
    }

    /**
     * Send this week's SMS if it is switched on, its time has come and it has
     * not gone out this week. One cache read per page when nothing is due.
     *
     * @return array{sent:int, new:int}|null null when nothing was due
     */
    public static function sendIfDue(School $school, ?Carbon $now = null): ?array
    {
        $now ??= now();
        if (! ParentSms::settings($school)['cleared_staff'] || $now->lt(self::sendAt($school, $now))) {
            return null;
        }

        $done = "cleared-to-report-sms:{$school->id}:".$now->format('o-\WW');
        if (Cache::has($done) || ! Cache::add("cleared-to-report-sms-lock:{$school->id}", 1, 600)) {
            return null;
        }

        try {
            $result = self::send($school, $now);
            Cache::put($done, 1, $now->copy()->endOfWeek(Carbon::SUNDAY));

            return $result;
        } finally {
            Cache::forget("cleared-to-report-sms-lock:{$school->id}");
        }
    }

    /** @return array{sent:int, new:int} */
    public static function send(School $school, ?Carbon $now = null): array
    {
        $now ??= now();
        $s = ParentSms::settings($school);
        $people = ParentSms::admissionStaff((array) $s['cleared_roles']);
        if ($people->isEmpty()) {
            return ['sent' => 0, 'new' => 0];
        }

        $figures = self::figures($school, $now);
        if ($figures['new'] === 0) {
            return ['sent' => 0, 'new' => 0];
        }

        $key = "cleared_staff:{$school->id}:".$now->format('o-\WW');
        if (SmsLog::withoutGlobalScope('school')->where('dedupe_key', $key)->where('status', 'sent')->exists()) {
            return ['sent' => 0, 'new' => $figures['new']];      // already sent this week
        }
        $sent = app(SmsService::class)->sendBulk($people->all(), self::message($figures, $s['language']), 'cleared_staff', $key)['sent'];

        return ['sent' => $sent, 'new' => $figures['new']];
    }
}
