<?php

namespace App\Http\Middleware;

use App\Services\ClearedToReportSms;
use App\Services\FirstTermClearance;
use App\Services\ParentSms;
use App\Services\SmsRetry;
use App\Services\WeeklyFeesSummary;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Marks the students cleared to report (FirstTermClearance, at most hourly)
 * and sends the open school's timed SMS once their hour has come (SMS ->
 * Automatic SMS), after the response has gone out, so the school needs no
 * cron on the server: the weekly fees summary (WeeklyFeesSummary, at most
 * once a week), the weekly "cleared to report" count (ClearedToReportSms,
 * at most once a week) and the parents of students just cleared to report
 * (ParentSms::tellClearedIfDue, at most every 10 minutes). Each is one cache
 * read when nothing is due. A
 * failure is logged and never affects the page.
 */
class SendDueSchoolSms
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! app()->bound('currentSchool')) {
            return;
        }

        try {
            // First mark who is cleared (hourly; the nightly check needs a cron), so the SMS below see them.
            FirstTermClearance::checkSchoolIfDue(app('currentSchool'));
        } catch (Throwable $e) {
            Log::warning('First-term clearance check could not run', ['school' => app('currentSchool')->id, 'error' => $e->getMessage()]);
        }

        try {
            WeeklyFeesSummary::sendIfDue(app('currentSchool'));
        } catch (Throwable $e) {
            Log::warning('Weekly fees summary could not be sent', ['school' => app('currentSchool')->id, 'error' => $e->getMessage()]);
        }

        try {
            ClearedToReportSms::sendIfDue(app('currentSchool'));
        } catch (Throwable $e) {
            Log::warning('Cleared to report SMS could not be sent', ['school' => app('currentSchool')->id, 'error' => $e->getMessage()]);
        }

        try {
            ParentSms::tellClearedIfDue(app('currentSchool'));
        } catch (Throwable $e) {
            Log::warning('Cleared to report parent SMS could not be sent', ['school' => app('currentSchool')->id, 'error' => $e->getMessage()]);
        }

        try {
            // SMS that never reached Beem (a passing network or DNS problem): send them again.
            SmsRetry::resendIfDue(app('currentSchool'));
        } catch (Throwable $e) {
            Log::warning('Failed SMS could not be sent again', ['school' => app('currentSchool')->id, 'error' => $e->getMessage()]);
        }
    }
}
