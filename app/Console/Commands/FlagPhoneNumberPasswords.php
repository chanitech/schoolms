<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Accounts used to be created with the person's phone number as password.
 * New logins with a phone-number password are caught at the login form;
 * run this once to also catch accounts already logged in (or remembered)
 * with one: they are logged out of remembered devices and must choose a
 * new password on their next request.
 */
class FlagPhoneNumberPasswords extends Command
{
    protected $signature = 'users:flag-phone-passwords
        {--school= : Only this school (code / slug)}
        {--dry-run : Only count the accounts, change nothing}';

    protected $description = 'Make accounts whose password is still their phone number choose a new one';

    public function handle(): int
    {
        $query = User::withoutSchoolScope()->where('must_change_password', false);

        if ($code = $this->option('school')) {
            $school = School::where('slug', School::canonicalSlug((string) $code))->first();

            if (! $school) {
                $this->error("No school with code [{$code}].");

                return self::FAILURE;
            }

            $query->where('school_id', $school->id);
        }

        $dryRun = (bool) $this->option('dry-run');
        $found = 0;

        $bar = $this->output->createProgressBar((clone $query)->count());

        // One hash check per phone number on file, so this takes a while.
        $query->chunkById(100, function ($users) use (&$found, $dryRun, $bar) {
            foreach ($users as $user) {
                $bar->advance();

                if (! $user->passwordIsPhoneNumber()) {
                    continue;
                }

                $found++;

                if (! $dryRun) {
                    $user->forceFill([
                        'must_change_password' => true,
                        'remember_token'       => Str::random(60),
                    ])->save();
                }
            }
        });

        $bar->finish();
        $this->newLine(2);

        $this->info($dryRun
            ? "{$found} account(s) still use their phone number as password (nothing changed: dry run)."
            : "{$found} account(s) flagged: they must choose a new password on their next request.");

        return self::SUCCESS;
    }
}
