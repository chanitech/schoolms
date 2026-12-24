<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\FirstTermClearance;
use App\Services\ParentSms;
use Illuminate\Console\Command;

/**
 * Over SSH: mark who is cleared to report, say where the parents' SMS
 * stand (and why nothing went out, when nothing did), then text every
 * parent still waiting, now.
 */
class SendClearedParentsSms extends Command
{
    protected $signature = 'sms:cleared-parents {--school= : Only this school id} {--check : Only show where things stand, send nothing}';

    protected $description = 'Mark the students cleared to report, show where the parents\' SMS stand, and text every parent still waiting now.';

    public function handle(): int
    {
        $schools = School::query()
            ->when($this->option('school'), fn ($q, $id) => $q->whereKey($id))
            ->whereIn('subscription_status', ['active', 'trial'])
            ->get();

        foreach ($schools as $school) {
            app()->instance('currentSchool', $school);
            try {
                $this->handleSchool($school);
            } finally {
                app()->forgetInstance('currentSchool');
            }
        }

        return self::SUCCESS;
    }

    private function handleSchool(School $school): void
    {
        // Marking newly cleared students texts their parents, so --check only reads.
        $checked = $this->option('check') ? null : FirstTermClearance::checkSchool($school);
        $r = ParentSms::clearedReport($school);

        $this->info("{$school->name} ({$school->id}), year ".($r['year'] ?? 'none'));
        if ($checked) {
            $this->line("  Check: {$checked['cleared']} newly marked cleared, {$checked['admitted']} Form One admitted, {$checked['uncleared']} no longer cleared.");
        }
        $this->line('  Parents\' SMS switched on: '.($r['on'] ? 'yes' : 'NO (SMS -> Automatic SMS -> Student cleared to report -> parent)'));
        $this->line('  SMS set up on this server: '.($r['configured'] ? 'yes' : 'NO (BEEM_API_KEY and BEEM_SECRET_KEY in .env)'));
        $this->line("  Students marked cleared: {$r['marked']}, parents told: {$r['told']}, waiting: {$r['waiting']} (no valid phone: {$r['no_phone']}).");
        $this->line("  SMS so far: {$r['sent']} sent, {$r['failed']} not sent.".($r['last_error'] ? " Last reason: {$r['last_error']}" : ''));

        if ($this->option('check') || $r['waiting'] === 0) {
            return;
        }
        if (! $r['year'] || ! $r['on'] || ! $r['configured']) {
            $this->warn('  Nothing sent: see NO above.');

            return;
        }

        $sent = ParentSms::tellAllCleared($school, fn (string $line) => $this->warn('  Not sent: '.$line));
        $this->info("  Done: {$sent['sent']} sent, {$sent['failed']} not sent, {$sent['skipped']} skipped (no valid phone, or already told by the receipt or admission SMS).");
    }
}
