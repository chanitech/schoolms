<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\BalanceBroughtForwardImport;
use Illuminate\Console\Command;
use Throwable;

class ImportBalancesBroughtForward extends Command
{
    protected $signature = 'fees:import-balances
        {file : CSV or Excel file with the columns admission_no, balance, account_code, phones (and optional name)}
        {--year= : Year the balances close (defaults to this year from October, otherwise last year)}
        {--school= : School slug (defaults to the first school)}
        {--dry-run : Check the file and report without saving anything}';

    protected $description = 'Import year-end fee balances (debts and credits) as "balance brought forward" bills, with each student\'s accounting code and parent phones. Re-running replaces the totals; it never adds twice. The same import is on Finance → Balances brought forward.';

    public function handle(): int
    {
        $school = $this->option('school')
            ? School::withoutGlobalScopes()->where('slug', $this->option('school'))->first()
            : School::withoutGlobalScopes()->orderBy('id')->first();
        if (! $school) {
            $this->error('No school found.');

            return self::FAILURE;
        }
        app()->instance('currentSchool', $school);

        try {
            $rows = BalanceBroughtForwardImport::readFile($this->argument('file'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $year = (int) ($this->option('year') ?: BalanceBroughtForwardImport::defaultYear());
        $report = BalanceBroughtForwardImport::run($school, $year, $rows, ! $this->option('dry-run'));

        $this->info(($report['saved'] ? 'Imported' : 'Checked (nothing saved)')." {$report['students']} students for {$school->name}, balances at the end of {$year}.");
        $this->table(['', 'Students', 'TZS'], [
            ['Owe the school', $report['debts'], number_format($report['debt_total'])],
            ['Credit (paid in advance)', $report['credits'], number_format($report['credit_total'])],
            ['Paid up', $report['paid_up'], ''],
        ]);
        foreach ($report['not_found'] as $line) {
            $this->warn("Not found in ShulePRO: {$line}");
        }
        foreach ($report['bad_rows'] as $line) {
            $this->warn($line);
        }
        if ($g = $report['guardians'] ?? null) {
            $this->line("Guardians: {$g['already']} already linked, {$g['to_existing']} to an existing guardian, {$g['to_new']} to {$g['created']} new guardian(s), {$g['no_phone']} without a number.");
            foreach ($g['moved'] as $line) {
                $this->warn("Guardian moved: {$line}");
            }
            foreach ($g['kept'] as $line) {
                $this->warn("Guardian kept: {$line}");
            }
        }
        foreach ($report['other_bills'] as $line) {
            $this->warn("Check: {$line} The brought-forward balance should already include them.");
        }

        return self::SUCCESS;
    }
}
