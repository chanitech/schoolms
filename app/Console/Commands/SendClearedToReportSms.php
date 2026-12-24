<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\ClearedToReportSms;
use App\Services\ParentSms;
use Illuminate\Console\Command;

class SendClearedToReportSms extends Command
{
    protected $signature = 'sms:cleared-to-report {--school= : Only this school id}';

    protected $description = 'Text the staff chosen (for example the registrar) how many students were cleared to report since the last SMS, once a week on the day and hour set under SMS -> Automatic SMS.';

    public function handle(): int
    {
        $schools = School::query()
            ->when($this->option('school'), fn ($q, $id) => $q->whereKey($id))
            ->whereIn('subscription_status', ['active', 'trial'])
            ->get()
            ->filter(fn (School $s) => ParentSms::settings($s)['cleared_staff']);

        foreach ($schools as $school) {
            // Commands have no request, so bind the tenant for the scoped queries and SMS logs.
            app()->instance('currentSchool', $school);
            try {
                $r = ClearedToReportSms::sendIfDue($school);
                $this->info($r === null
                    ? "{$school->name}: not due (or already sent this week)"
                    : "{$school->name}: {$r['new']} newly cleared, {$r['sent']} SMS sent");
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
