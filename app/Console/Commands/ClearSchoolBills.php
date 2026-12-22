<?php

namespace App\Console\Commands;

use App\Models\Bill;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Services\FeeAccount;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Removes one school's bills and the payments recorded by staff, for
 * example after testing, before real balances are imported.
 *
 * - Only the named school: rows are found by school_id and, for rows that
 *   older code saved without one, by the school's students and classes.
 * - Payments parents recorded on the school website are kept. One that was
 *   already verified onto a deleted bill goes back to "pending", so an
 *   accountant can verify it again against the new bills.
 * - Year-end balances brought forward are kept unless --with-brought-forward.
 * - Every row is written to storage/app/backups first.
 */
class ClearSchoolBills extends Command
{
    protected $signature = 'fees:clear-bills
        {--school= : School slug or code (required), e.g. kitungwa}
        {--dry-run : Only show what would be deleted}
        {--with-brought-forward : Also delete the year-end balances brought forward}
        {--force : Do not ask for confirmation}';

    protected $description = 'Delete one school\'s bills, student bills and staff-recorded payments (e.g. test data), after saving a backup. Website payments by parents are kept.';

    public function handle(): int
    {
        if (! $this->option('school')) {
            $this->error('Name the school: --school=<slug>.');

            return self::FAILURE;
        }
        $school = School::withoutGlobalScopes()->where('slug', $this->option('school'))->first();
        if (! $school) {
            $this->error("No school with the slug \"{$this->option('school')}\".");

            return self::FAILURE;
        }
        app()->instance('currentSchool', $school);

        $studentIds = Student::withoutGlobalScopes(['school', 'admitted'])->where('school_id', $school->id)->pluck('id');
        $classIds = SchoolClass::withoutGlobalScope('school')->where('school_id', $school->id)->pluck('id');
        $withCarried = (bool) $this->option('with-brought-forward');

        $studentBills = fn (): Builder => StudentBill::withoutGlobalScope('school')
            ->where(fn ($q) => $q->where('school_id', $school->id)->orWhereIn('student_id', $studentIds))
            ->when(! $withCarried, fn ($q) => $q->whereNull('carried_from_year'));
        $bills = fn (): Builder => Bill::withoutGlobalScope('school')
            ->where(fn ($q) => $q->where('school_id', $school->id)->orWhereIn('class_id', $classIds));
        $schoolPayments = fn (): Builder => Payment::withoutGlobalScope('school')
            ->where(fn ($q) => $q->where('school_id', $school->id)->orWhereIn('student_id', $studentIds));
        $staffPayments = fn (): Builder => $schoolPayments()
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', FeeAccount::SOURCE_WEBSITE));
        $billIds = $studentBills()->pluck('id');
        // Website payments verified onto a bill that goes: the whole payment
        // (all its parts) is taken off the bills and made pending again.
        $websiteToReset = fn (): Builder => Payment::withoutGlobalScope('school')
            ->whereIn('id', $schoolPayments()
                ->where('source', FeeAccount::SOURCE_WEBSITE)
                ->where('applied', true)
                ->whereIn('student_bill_id', $billIds)
                ->get()
                ->map(fn (Payment $p) => FeeAccount::originId($p))
                ->unique()
                ->values());

        $carriedKept = $withCarried ? 0 : StudentBill::withoutGlobalScope('school')
            ->where(fn ($q) => $q->where('school_id', $school->id)->orWhereIn('student_id', $studentIds))
            ->whereNotNull('carried_from_year')->count();
        $websiteKept = $schoolPayments()->where('source', FeeAccount::SOURCE_WEBSITE)->get()
            ->map(fn (Payment $p) => FeeAccount::originId($p))->unique()->count();
        $firstPayment = $staffPayments()->min('payment_date');
        $lastPayment = $staffPayments()->max('payment_date');

        $this->info("{$school->name} ({$school->slug})");
        $this->table(['To delete', 'Rows', 'TZS'], [
            ['Bills (class bills)', $bills()->count(), number_format((float) $bills()->sum('amount'))],
            ['Student bills', $studentBills()->count(), number_format((float) $studentBills()->sum('total_amount')).' billed, '.number_format((float) $studentBills()->sum('amount_paid')).' paid'],
            ['Payments recorded by staff', $staffPayments()->count(), number_format((float) $staffPayments()->sum('amount'))],
        ]);
        if ($firstPayment) {
            $this->line('Staff payments dated '.substr($firstPayment, 0, 10).' to '.substr($lastPayment, 0, 10).'.');
        }
        $resetCount = $websiteToReset()->count();
        $this->line("Kept: {$websiteKept} website payment(s) by parents".($resetCount ? " ({$resetCount} go back to pending, to verify again)" : '')
            .($withCarried ? '.' : ", {$carriedKept} balance(s) brought forward."));

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was deleted.');

            return self::SUCCESS;
        }
        if (! $this->option('force') && ! $this->confirm('Delete these rows? A backup is saved first.')) {
            $this->line('Nothing was deleted.');

            return self::SUCCESS;
        }

        $path = 'backups/bills-'.$school->slug.'-'.now()->format('Ymd-His').'.json';
        Storage::disk('local')->put($path, json_encode([
            'school' => ['id' => $school->id, 'slug' => $school->slug],
            'made_at' => now()->toIso8601String(),
            'bills' => $bills()->get()->map->getAttributes(),
            'student_bills' => $studentBills()->get()->map->getAttributes(),
            'payments' => $staffPayments()->get()->map->getAttributes(),
            'website_payments' => $schoolPayments()->where('source', FeeAccount::SOURCE_WEBSITE)->get()->map->getAttributes(),
        ], JSON_PRETTY_PRINT));
        $this->line('Backup: '.Storage::disk('local')->path($path));

        DB::transaction(function () use ($websiteToReset, $staffPayments, $studentBills, $bills) {
            foreach ($websiteToReset()->get() as $payment) {
                FeeAccount::unapplyWebsitePayment($payment);
            }
            $staffPayments()->delete();
            $studentBills()->delete();
            $bills()->delete();
        });

        $this->info('Deleted. The school\'s bills and staff payments are cleared.');

        return self::SUCCESS;
    }
}
