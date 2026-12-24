<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\ParentSms;
use App\Services\WeeklyFeesSummary;
use Illuminate\Console\Command;

class SendWeeklyFeesSummary extends Command
{
    protected $signature = 'sms:weekly-summary {--school= : Only this school id}';

    protected $description = 'Text the treasurer and the accountants this week\'s fees summary, for schools whose chosen day and hour have come (SMS -> Automatic SMS). Sent once per person per week.';

    public function handle(): int
    {
        $schools = School::query()
            ->when($this->option('school'), fn ($q, $id) => $q->whereKey($id))
            ->whereIn('subscription_status', ['active', 'trial'])
            ->get()
            ->filter(fn (School $s) => ParentSms::settings($s)['weekly_summary']);

        foreach ($schools as $school) {
            // Commands have no request, so bind the tenant for the scoped queries and SMS logs.
            app()->instance('currentSchool', $school);
            try {
                $r = WeeklyFeesSummary::sendIfDue($school);
                $this->info($r === null
                    ? "{$school->name}: not due (or already sent this week)"
                    : "{$school->name}: {$r['sent']} sent to {$r['people']} staff, {$r['unchanged']} left out (nothing changed)");
            } finally {
                app()->forgetInstance('currentSchool');
            }
        }

        if ($schools->isEmpty()) {
            $this->info('No school has the weekly summary switched on.');
        }

        return self::SUCCESS;
    }
}
