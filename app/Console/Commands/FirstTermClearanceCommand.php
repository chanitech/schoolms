<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\FirstTermClearance;
use Illuminate\Console\Command;

/**
 * Checks every school's students against the first-term rule
 * (App\Services\FirstTermClearance): admits paid Form One registrations and
 * marks paid students cleared. Bill changes are checked as they happen; this
 * catches anything missed (a new academic session, a changed rule).
 */
class FirstTermClearanceCommand extends Command
{
    protected $signature = 'fees:clearance {--school= : Only this school (slug)}';

    protected $description = 'Admit Form One registrations and clear students whose first-term fees are paid';

    public function handle(): int
    {
        $schools = School::query()->when($this->option('school'), fn ($q, $slug) => $q->where('slug', $slug))->get();
        foreach ($schools as $school) {
            app()->instance('currentSchool', $school);
            $counts = FirstTermClearance::checkSchool($school);
            $this->line(sprintf('%s (%s): %d admitted, %d cleared, %d no longer cleared, %d waiting',
                $school->name, $counts['year'] ?? 'no year', $counts['admitted'], $counts['cleared'], $counts['uncleared'], $counts['waiting']));
        }

        return self::SUCCESS;
    }
}
