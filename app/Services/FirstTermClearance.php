<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A student is cleared to report for a year once these are paid:
 *
 * - the year's first-term fees: the class bills of that academic year whose
 *   term is 1, or not set (a title such as "School Fees Term 2" makes a bill
 *   second term, which does not count);
 * - any debt from earlier years (the balance brought forward and older bills),
 *   while a credit from earlier years counts towards the first term.
 *
 * The bus, the shop and pocket money do not count, and only money the
 * accountant verified does. A Form One registration that is cleared is
 * admitted at once (the next admission number, the Form One class with the
 * fewest students); every other student is marked cleared
 * (students.cleared_for_year). The year is the newest academic session's
 * (2027 from the moment the "2027" session exists); for registrations, their
 * intake year.
 *
 * Every change to a student's bills is checked after the request
 * (StudentBill's saved event), and every student once a day (fees:clearance).
 */
class FirstTermClearance
{
    public static bool $enabled = true;

    /** Per-request lists kept in the container, so each request (and each test) starts empty. */
    private static function bag(string $name): \ArrayObject
    {
        $key = self::class.'.'.$name;
        if (! app()->bound($key)) {
            app()->instance($key, new \ArrayObject());
        }

        return app($key);
    }

    /** The year students are cleared for: the newest academic session's. */
    public static function year(School $school): ?int
    {
        // Read once per request: a bill made for a whole class checks every student.
        $years = self::bag('years');
        if (! $years->offsetExists($school->id)) {
            $years[$school->id] = AcademicSession::withoutGlobalScope('school')
                ->where('school_id', $school->id)
                ->pluck('name')
                ->map(fn ($name) => FormOneRegistrations::yearOf(new AcademicSession(['name' => $name])))
                ->filter()->max();
        }

        return $years[$school->id];
    }

    /** The year this student is cleared for: a registration's intake year, else the school's. */
    public static function yearFor(Student $student, ?School $school = null): ?int
    {
        if ($student->isRegistration() && ! empty($student->registration['intake_year'])) {
            return (int) $student->registration['intake_year'];
        }

        return self::year($school ?? School::find($student->school_id));
    }

    /**
     * Where a student stands: what the first term needs (fees of the year plus
     * earlier debt, less earlier credit), what is still to pay, and whether
     * the year has any first-term fees on the account yet.
     *
     * @param  Collection<int, StudentBill>|null  $bills  the student's bills, already loaded with bill.academicSession
     * @return array{year:?int, has_fees:bool, first_term:float, debt:float, required:float, remaining:float, cleared:bool}
     */
    public static function status(Student $student, ?int $year = null, ?Collection $bills = null): array
    {
        $year ??= self::yearFor($student);
        $bills ??= StudentBill::withoutGlobalScope('school')
            ->with(['bill' => fn ($q) => $q->withoutGlobalScope('school'), 'bill.academicSession' => fn ($q) => $q->withoutGlobalScope('school')->withTrashed()])
            ->where('student_id', $student->id)->get();

        $firstTerm = $debt = $remaining = 0.0;
        $hasFees = false;
        foreach ($bills as $bill) {
            $part = self::part($bill, $year);
            if ($part === 'first_term') {
                $hasFees = true;
                $firstTerm += (float) $bill->total_amount;
            } elseif ($part === 'earlier') {
                $debt += (float) $bill->total_amount;
            } else {
                continue;
            }
            $remaining += (float) $bill->balance;
        }

        return [
            'year' => $year,
            'has_fees' => $hasFees,
            'first_term' => round($firstTerm, 2),
            'debt' => round($debt, 2),
            'required' => round($firstTerm + $debt, 2),
            'remaining' => round(max(0, $remaining), 2),
            'cleared' => $year !== null && $hasFees && $remaining <= 0.009,
        ];
    }

    /**
     * Which part of the clearance a bill is: 'first_term' (fees of the year,
     * first term), 'earlier' (debt or credit from earlier years), or null (the
     * second term, a later year, the bus, the shop, pocket money).
     */
    public static function part(StudentBill $bill, ?int $year): ?string
    {
        if ($year === null || $bill->category) {
            return null;
        }
        if ($bill->carried_from_year) {
            return (int) $bill->carried_from_year < $year ? 'earlier' : null;
        }

        $billYear = self::billYear($bill);
        if ($billYear === null || $billYear < $year) {
            // An older bill (or one with no year at all) still open is a debt on the account.
            return 'earlier';
        }
        if ($billYear > $year) {
            return null;
        }

        $term = $bill->bill?->term ?? FormOneRegistrations::termFromTitle($bill->bill?->title ?? $bill->notes, $bill->bill?->description);

        return (int) $term === 2 ? null : 'first_term';
    }

    /** A bill's academic year: its session's name, else its due date's year. */
    public static function billYear(StudentBill $bill): ?int
    {
        return FormOneRegistrations::yearOf($bill->bill?->academicSession)
            ?? ($bill->due_date ? (int) $bill->due_date->format('Y') : null);
    }

    // ---- Acting on it ----------------------------------------------------

    /**
     * Check one student: admit a cleared Form One registration, or mark an
     * admitted student cleared (or no longer cleared, if money was moved back).
     *
     * @return string|null 'admitted', 'cleared', 'uncleared', 'needs_birth_date', 'no_class', 'no_number', or null when nothing changed
     */
    public static function check(Student $student): ?string
    {
        if (! self::$enabled || $student->trashed()) {
            return null;
        }
        $school = School::find($student->school_id);
        if (! $school) {
            return null;
        }
        $status = self::status($student, self::yearFor($student, $school));

        if ($student->isRegistration()) {
            return $status['cleared'] ? self::admit($school, $student, $status['year']) : null;
        }
        if ($student->status !== 'active') {
            return null;
        }

        if ($status['cleared'] && (int) $student->cleared_for_year !== $status['year']) {
            $student->forceFill(['cleared_for_year' => $status['year'], 'cleared_at' => now()])->saveQuietly();
            self::bag('changed')[$student->id] = 'cleared';
            ParentSms::tellClearedSoon($student->id, $status['year']);   // the parent's SMS, at the end of this request

            return 'cleared';
        }
        if (! $status['cleared'] && $status['year'] && (int) $student->cleared_for_year === $status['year']) {
            $student->forceFill(['cleared_for_year' => null, 'cleared_at' => null])->saveQuietly();

            return 'uncleared';
        }

        return null;
    }

    /** Admit a Form One registration whose first term is paid. */
    private static function admit(School $school, Student $student, int $year): ?string
    {
        if (! $student->date_of_birth) {
            return 'needs_birth_date';   // the school admits by hand, entering it
        }
        $class = self::formOneClass($school, $student);
        if (! $class) {
            return 'no_class';
        }

        // One admission at a time per school, so two payments verified together never share a number.
        return Cache::lock('first-term-admit:'.$school->id, 20)->block(10, function () use ($school, $student, $class, $year) {
            $student->refresh();
            if (! $student->isRegistration()) {
                return null;
            }
            $number = FormOneRegistrations::suggestAdmissionNo($school, $year);
            if (! $number) {
                return 'no_number';   // no admission numbers yet to follow: admit by hand
            }

            FormOneRegistrations::admit($student, $class, $number, now()->toDateString());
            $student->forceFill(['cleared_for_year' => $year, 'cleared_at' => now()])->saveQuietly();
            self::bag('changed')[$student->id] = 'admitted';
            Log::info('Form One registration admitted after paying the first term', ['student' => $student->id, 'admission_no' => $number]);

            // The parent and the chosen staff are told (SMS → Automatic SMS).
            app(ParentSms::class)->studentAdmitted($student->fresh(), null);

            return 'admitted';
        });
    }

    /**
     * The class a Form One registration joins: of the Form One classes (the
     * class of the student's Form One fees, and the classes of the same level),
     * the one with the fewest students.
     */
    public static function formOneClass(School $school, Student $student): ?SchoolClass
    {
        $feeClass = FormOneRegistrations::formOneClassId($student);
        $base = $feeClass ? SchoolClass::withoutGlobalScope('school')->find($feeClass) : null;
        if (! $base) {
            return null;
        }
        $classes = $base->level !== null && $base->level !== ''
            ? SchoolClass::withoutGlobalScope('school')->where('school_id', $school->id)->where('level', $base->level)->get()
            : collect([$base]);

        $sizes = Student::withoutGlobalScopes(['school', 'admitted'])->whereIn('class_id', $classes->pluck('id'))
            ->where('status', 'active')->groupBy('class_id')->selectRaw('class_id, count(*) as n')->pluck('n', 'class_id');

        return $classes->sortBy(fn (SchoolClass $c) => [(int) ($sizes[$c->id] ?? 0), $c->name])->first();
    }

    // ---- When to check ---------------------------------------------------

    /**
     * Check the student now (if the end-of-request check has not yet) and say
     * whether this request cleared or admitted them: the payment receipt SMS
     * then says the student may report, in the same one SMS.
     */
    public static function changedNow(Student $student): ?string
    {
        self::check($student);

        return self::bag('changed')[$student->id] ?? null;
    }

    /** A student's bills changed: check them once the request is done. */
    public static function queue(?int $studentId): void
    {
        if (! self::$enabled || ! $studentId) {
            return;
        }
        $queued = self::bag('queued');
        $first = count($queued) === 0;
        $queued[$studentId] = true;
        if (! $first) {
            return;
        }
        app()->terminating(function () use ($queued) {
            $ids = array_keys($queued->getArrayCopy());
            $queued->exchangeArray([]);
            foreach ($ids as $id) {
                try {
                    $student = Student::withoutGlobalScopes(['school', 'admitted'])->find($id);
                    $student && self::check($student);
                } catch (\Throwable $e) {
                    Log::error('First-term clearance check failed: '.$e->getMessage(), ['student' => $id, 'exception' => $e]);
                }
            }
        });
    }

    /**
     * Check every student of the school with fees in the year, and every
     * registration of that intake.
     *
     * @return array{admitted:int, cleared:int, uncleared:int, waiting:int}
     */
    public static function checkSchool(School $school): array
    {
        $counts = ['admitted' => 0, 'cleared' => 0, 'uncleared' => 0, 'waiting' => 0];
        $year = self::year($school);

        Student::withoutGlobalScopes(['school', 'admitted'])
            ->where('school_id', $school->id)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('status', Student::STATUS_REGISTERED))
            ->whereHas('studentBills', fn ($q) => $q->withoutGlobalScope('school'))
            ->orderBy('id')
            ->chunkById(200, function ($students) use (&$counts) {
                foreach ($students as $student) {
                    $result = self::check($student);
                    if (isset($counts[$result])) {
                        $counts[$result]++;
                    } elseif (in_array($result, ['needs_birth_date', 'no_class', 'no_number'], true)) {
                        $counts['waiting']++;
                    }
                }
            });

        return $counts + ['year' => $year];
    }

    /**
     * checkSchool() at most once an hour, after a page of the school
     * (SendDueSchoolSms). The nightly fees:clearance needs a cron, which the
     * school's server does not run: without this, students cleared before
     * the check existed, or by a change the bill hooks miss, show as cleared
     * on the clearance page (worked out from the bills) but stay unmarked,
     * so the "cleared to report" SMS never see them.
     *
     * @return array|null the counts, null when it was not time
     */
    public static function checkSchoolIfDue(School $school): ?array
    {
        if (! self::$enabled || ! Cache::add("first-term-check:{$school->id}", 1, 3600)) {
            return null;
        }

        return self::checkSchool($school);
    }

    /**
     * The school's students by class with where each stands, for the
     * clearance page. Bills are read in one go.
     *
     * @return Collection<int, array{student:Student, status:array}>
     */
    public static function overview(School $school, ?int $year, ?int $classId = null): Collection
    {
        $students = Student::withoutGlobalScope('school')
            ->where('school_id', $school->id)->where('status', 'active')
            ->when($classId, fn ($q) => $q->where('class_id', $classId))
            ->with(['class' => fn ($q) => $q->withoutGlobalScope('school')])
            ->orderBy('class_id')->orderBy('first_name')->orderBy('last_name')
            ->get();
        $bills = StudentBill::withoutGlobalScope('school')
            ->with(['bill' => fn ($q) => $q->withoutGlobalScope('school'), 'bill.academicSession' => fn ($q) => $q->withoutGlobalScope('school')->withTrashed()])
            ->whereIn('student_id', $students->pluck('id'))->get()->groupBy('student_id');

        return $students->map(fn (Student $s) => [
            'student' => $s,
            'status' => self::status($s, $year, $bills[$s->id] ?? collect()),
        ]);
    }
}
