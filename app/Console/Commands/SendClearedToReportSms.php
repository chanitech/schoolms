<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\ClearedToReportSms;
use App\Services\ParentSms;
use Illuminate\Console\Command;

class SendClearedToReportSms extends Command
{
    protected $signature = 'sms:cleared-to-report {--school= : Only this school id}';

    protected $description = 'Text the parents of students just cleared to report (once per year), and the staff chosen (for example the registrar) how many were cleared since the last SMS, once a week on the day and hour set under SMS -> Automatic SMS.';

    public function handle(): int
    {
        $schools = School::query()
            ->when($this->option('school'), fn ($q, $id) => $q->whereKey($id))
            ->whereIn('subscription_status', ['active', 'trial'])
            ->get()
            ->filter(fn (School $s) => ParentSms::settings($s)['cleared_staff'] || ParentSms::settings($s)['cleared_parent']);

        foreach ($schools as $school) {
            // Commands have no request, so bind the tenant for the scoped queries and SMS logs.
            app()->instance('currentSchool', $school);
            try {
                $parents = ParentSms::tellClearedIfDue($school);
                if ($parents !== null) {
                    $this->info("{$school->name}: {$parents} parents told their child may report");
                }
                if (ParentSms::settings($school)['cleared_staff']) {
                    $r = ClearedToReportSms::sendIfDue($school);
                    $this->info($r === null
                        ? "{$school->name}: staff count not due (or already sent this week)"
                        : "{$school->name}: {$r['new']} newly cleared, {$r['sent']} SMS sent to staff");
                }
            } finally {
                app()->forgetInstance('currentSchool');
            }
        }

        if ($schools->isEmpty()) {
            $this->info('No school has the cleared to report SMS switched on.');
        }

        return self::SUCCESS;
    }
}
