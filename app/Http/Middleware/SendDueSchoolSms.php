<?php

namespace App\Http\Middleware;

use App\Services\WeeklyFeesSummary;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Sends the open school's weekly fees summary once its day and hour have
 * come (SMS -> Automatic SMS), after the response has gone out, so the
 * school needs no cron on the server. WeeklyFeesSummary::sendIfDue() is one
 * cache read when nothing is due, and sends at most once a week. A failure
 * is logged and never affects the page.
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
            WeeklyFeesSummary::sendIfDue(app('currentSchool'));
        } catch (Throwable $e) {
            Log::warning('Weekly fees summary could not be sent', ['school' => app('currentSchool')->id, 'error' => $e->getMessage()]);
        }
    }
}
