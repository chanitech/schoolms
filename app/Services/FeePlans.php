<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\StudentFeePlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The fees a continuing student's parent chose for a year on the school
 * website, like the Form One fee plan: the first term only, or the whole
 * year. With the first term only, the class bills of the year's second term
 * are left off the student's account (taken off if nothing is paid on them,
 * and not given when the school makes them) until the parent chooses the
 * whole year. Students with no plan carry every fee.
 */
class FeePlans
{
    public const TERM1 = 'term1';

    public const ANNUAL = 'annual';

    public const PLANS = [self::TERM1, self::ANNUAL];

    public static function of(Student $student, int $year): ?string
    {
        return StudentFeePlan::withoutGlobalScope('school')
            ->where('student_id', $student->id)->where('year', $year)->value('plan');
    }

    /** The year of a class bill: its academic year's, else its due date's. */
    public static function yearOf(Bill $bill): ?int
    {
        return FormOneRegistrations::yearOf($bill->academicSession)
            ?? ($bill->due_date ? (int) $bill->due_date->format('Y') : null);
    }

    /** A continuing class's fee of the second term (term 2, or "term 2" in its title). */
    public static function isSecondTerm(Bill $bill): bool
    {
        return ! $bill->for_new_students
            && (int) ($bill->term ?? FormOneRegistrations::termFromTitle($bill->title, $bill->description)) === 2;
    }

    /** Students of these who chose the first term only for the year of this second-term bill. */
    public static function withoutSecondTerm(Bill $bill, Collection $students): Collection
    {
        if (! self::isSecondTerm($bill) || ! ($year = self::yearOf($bill)) || $students->isEmpty()) {
            return $students;
        }
        $term1 = StudentFeePlan::withoutGlobalScope('school')
            ->whereIn('student_id', $students->pluck('id'))->where('year', $year)->where('plan', self::TERM1)
            ->pluck('student_id')->flip();

        return $students->reject(fn (Student $s) => $term1->has($s->id))->values();
    }

    /**
     * The class bills of the year for the student's class (not Form One fees).
     *
     * @return Collection<int, Bill>
     */
    public static function classBills(Student $student, int $year): Collection
    {
        if (! $student->class_id) {
            return collect();
        }

        return Bill::withoutGlobalScope('school')
            ->with(['academicSession' => fn ($q) => $q->withoutGlobalScope('school')->withTrashed()])
            ->where('school_id', $student->school_id)
            ->where('class_id', $student->class_id)
            ->where(fn ($q) => $q->whereNull('for_new_students')->orWhere('for_new_students', false))
            ->get()
            ->filter(fn (Bill $bill) => self::yearOf($bill) === $year)
            ->values();
    }

    /**
     * The year's fees for the choice: the first term's and the second term's
     * class bills (a bill with no term counts in the first term). Null while
     * the school has made no class bill of the year yet.
     *
     * @return array{term1: float, term2: float}|null
     */
    public static function fees(Student $student, int $year): ?array
    {
        $bills = self::classBills($student, $year);
        if ($bills->isEmpty()) {
            return null;
        }
        [$second, $first] = $bills->partition(fn (Bill $bill) => self::isSecondTerm($bill));

        return ['term1' => round((float) $first->sum('amount'), 2), 'term2' => round((float) $second->sum('amount'), 2)];
    }

    /**
     * What the website shows for the choice.
     *
     * @return array{year:int, plan:?string, term1:?float, term2:?float}
     */
    public static function summary(Student $student, int $year): array
    {
        $fees = self::fees($student, $year);

        return ['year' => $year, 'plan' => self::of($student, $year), 'term1' => $fees['term1'] ?? null, 'term2' => $fees['term2'] ?? null];
    }

    /**
     * Whether the first term only can be chosen now: false when money is
     * already on a second-term bill of the year.
     */
    public static function canChooseTerm1(Student $student, int $year): bool
    {
        return self::secondTermStudentBills($student, $year)->every(fn (StudentBill $b) => ! self::moneyOn($b));
    }

    /**
     * Save the parent's choice and put the second term's class bills on the
     * account or take them off.
     *
     * @return array{ok: bool, change: string}  change: set, changed or unchanged; ok false when money is on the second term
     */
    public static function set(Student $student, int $year, string $plan): array
    {
        return DB::transaction(function () use ($student, $year, $plan) {
            $old = self::of($student, $year);
            $second = self::secondTermStudentBills($student, $year);

            if ($plan === self::TERM1) {
                if ($second->contains(fn (StudentBill $b) => self::moneyOn($b))) {
                    return ['ok' => false, 'change' => 'unchanged'];
                }
                // What the credit paid on them goes back to the credit.
                $fromCredit = round((float) $second->sum(fn (StudentBill $b) => (float) $b->amount_paid), 2);
                $second->each->delete();
                FeeAccount::returnCredit($student, $fromCredit);
            } else {
                $have = $second->pluck('bill_id')->flip();
                $missing = self::classBills($student, $year)
                    ->filter(fn (Bill $bill) => self::isSecondTerm($bill) && ! $have->has($bill->id));
                foreach ($missing as $bill) {
                    StudentBill::withoutGlobalScope('school')->create([
                        'school_id' => $student->school_id,
                        'student_id' => $student->id,
                        'bill_id' => $bill->id,
                        'total_amount' => $bill->amount,
                        'amount_paid' => 0,
                        'balance' => $bill->amount,
                        'status' => 'unpaid',
                        'due_date' => $bill->due_date,
                    ]);
                }
                if ($missing->isNotEmpty()) {
                    FeeAccount::useCredit($student);
                }
            }

            StudentFeePlan::withoutGlobalScope('school')->updateOrCreate(
                ['student_id' => $student->id, 'year' => $year],
                ['school_id' => $student->school_id, 'plan' => $plan],
            );

            return ['ok' => true, 'change' => match (true) {
                $old === null => 'set',
                $old !== $plan => 'changed',
                default => 'unchanged',
            }];
        });
    }

    /**
     * A payment is recorded on the bill. Credit used on it (from 2026, or
     * an overpayment) is not: it goes back to the credit when the second
     * term is taken off.
     */
    private static function moneyOn(StudentBill $bill): bool
    {
        return Payment::withoutGlobalScope('school')->where('student_bill_id', $bill->id)->exists();
    }

    /** The student's bills for the year's second-term class fees. */
    private static function secondTermStudentBills(Student $student, int $year): Collection
    {
        $ids = self::classBills($student, $year)->filter(fn (Bill $bill) => self::isSecondTerm($bill))->pluck('id');
        if ($ids->isEmpty()) {
            return collect();
        }

        return StudentBill::withoutGlobalScope('school')
            ->where('student_id', $student->id)->whereIn('bill_id', $ids)->lockForUpdate()->get();
    }
}
