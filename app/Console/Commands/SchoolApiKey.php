<?php

namespace App\Console\Commands;

use App\Models\School;
use Illuminate\Console\Command;

/**
 * Issues the key a school's own website uses for the public API
 * (students-by-class, guardian-registration). Put the printed key in that
 * website's .env (e.g. SCHOOLMS_API_KEY on the Kitungwa site).
 */
class SchoolApiKey extends Command
{
    protected $signature = 'school:api-key
        {school : School code (slug), e.g. kitungwa}
        {--rotate : Replace the existing key (the old key stops working immediately)}';

    protected $description = "Show or issue a school's own key for the public website API";

    public function handle(): int
    {
        $school = School::where('slug', School::canonicalSlug((string) $this->argument('school')))->first();

        if (! $school) {
            $this->error("No school with code [{$this->argument('school')}].");

            return self::FAILURE;
        }

        if ($school->public_api_key && ! $this->option('rotate')) {
            $this->info("{$school->name} already has a key:");
            $this->line($school->public_api_key);
            $this->comment('Use --rotate to replace it.');

            return self::SUCCESS;
        }

        $key = $school->regeneratePublicApiKey();

        $this->info("New key for {$school->name}. Put it in that school's website .env, then clear its config cache:");
        $this->line($key);
        $this->comment('From now on only this key works for this school; the shared PUBLIC_API_KEY no longer does.');

        return self::SUCCESS;
    }
}
