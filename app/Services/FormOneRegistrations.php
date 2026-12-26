<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Bill;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\PocketMoneyRequest;
use App\Models\PocketTransaction;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Support\FeeBanks;
use App\Support\PhoneNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Form One registrations made on the school website.
 *
 * Each one is a student with status "registered": no admission number and no
 * class until the school admits them (Students → Form One registrations →
 * Admit), and kept out of every student list by Student's "admitted" scope.
 * The joining form's details are in students.registration, the website's
 * bill reference in form_one_reference, and the custodian is the student's
 * guardian (found again by phone number).
 *
 * Their bills are ordinary student bills: the intake year's Form One fees
 * (class bills marked "for new Form One students", with term 1 or 2 for
 * parents who pay the first term only), the school bus and shop (FeeExtras)
 * and pocket money. Parents' bank payments from the website wait on
 * Payments → Review for the bank's accountant, like continuing students'.
 */
class FormOneRegistrations
{
    public const PLAN_TERM1 = 'term1';
    public const PLAN_ANNUAL = 'annual';
    public const PLANS = [self::PLAN_TERM1, self::PLAN_ANNUAL];

    /** Registration details the school can correct on Form One registrations → Edit. */
    public const EDITED_HERE = ['birth_region', 'religion', 'father', 'mother', 'custodian', 'address', 'notes', 'edited_by', 'edited_at'];

    public static function find(School $school, ?string $reference): ?Student
    {
        if (! $reference) {
            return null;
        }

        return Student::withoutGlobalScopes(['school', 'admitted'])
            ->where('school_id', $school->id)
            ->where('form_one_reference', $reference)
            ->first();
    }

    /**
     * A registration the school deleted (Form One registrations -> Delete).
     * The student row stays, soft-deleted, so the website is told "deleted"
     * and removes its own copy instead of sending the form again.
     */
    public static function deleted(School $school, ?string $reference): ?Student
    {
        if (! $reference) {
            return null;
        }

        return Student::withoutGlobalScopes(['school', 'admitted'])->onlyTrashed()
            ->where('school_id', $school->id)
            ->where('form_one_reference', $reference)
            ->first();
    }

    /**
     * Delete a registration made by mistake or for a test, with its bills,
     * its payments (verified ones too) and its pocket money notices and
     * deposits. An admission number it was given is freed for the next student.
     *
     * @return array{payments: int, paid: float, bills: int}
     */
    public static function delete(Student $student, string $by): array
    {
        return DB::transaction(function () use ($student, $by) {
            $payments = Payment::withoutGlobalScope('school')->where('student_id', $student->id);
            $result = [
                'payments' => (clone $payments)->count(),
                'paid' => (float) (clone $payments)->where(fn ($q) => $q->where('applied', true)->orWhereNull('source'))->sum('amount'),
                'bills' => StudentBill::withoutGlobalScope('school')->where('student_id', $student->id)->count(),
            ];

            $payments->delete();
            StudentBill::withoutGlobalScope('school')->where('student_id', $student->id)->delete();
            PocketMoneyRequest::withoutGlobalScope('school')->where('school_id', $student->school_id)
                ->where(fn ($q) => $q->where('student_id', $student->id)->orWhere('form_one_reference', $student->form_one_reference))
                ->delete();
            PocketTransaction::withoutGlobalScope('school')->where('student_id', $student->id)->delete();
            Enrollment::where('student_id', $student->id)->delete();

            $student->forceFill([
                'registration' => array_merge((array) $student->registration, array_filter([
                    'deleted_by' => $by,
                    'deleted_at' => now()->toDateTimeString(),
                    'deleted_admission_no' => $student->admission_no,
                ])),
                'admission_no' => null,
                'class_id' => null,
            ])->save();
            $student->delete();

            return $result;
        });
    }

    /** The intake year's academic session: named "2027", else the newest with 2027 in its name. */
    public static function session(School $school, int $year): ?AcademicSession
    {
        $sessions = AcademicSession::withoutGlobalScope('school')
            ->where('school_id', $school->id)
            ->where('name', 'like', "%{$year}%")
            ->orderByDesc('id')
            ->get();

        return $sessions->first(fn ($s) => trim($s->name) === (string) $year) ?? $sessions->first();
    }

    /** The intake year a session is for: the last 4-digit year in its name. */
    public static function yearOf(?AcademicSession $session): ?int
    {
        return $session && preg_match_all('/\b(20\d\d)\b/', (string) $session->name, $m) ? (int) end($m[1]) : null;
    }

    /** Form One fees of an intake year: class bills marked for new Form One students. */
    public static function fees(School $school, int $year): Collection
    {
        $session = self::session($school, $year);
        if (! $session) {
            return collect();
        }

        return Bill::withoutGlobalScope('school')
            ->where('school_id', $school->id)
            ->where('academic_session_id', $session->id)
            ->where('for_new_students', true)
            ->orderBy('due_date')->orderBy('id')
            ->get();
    }

    /** The fees a plan includes: the first term only leaves out second-term fees; no plan, or the whole year, has them all. */
    public static function feesFor(Collection $fees, ?string $plan): Collection
    {
        return $plan === self::PLAN_TERM1
            ? $fees->filter(fn (Bill $b) => (int) $b->term !== 2)->values()
            : $fees->values();
    }

    /** Parents choose first term only or whole year once a second-term fee exists. */
    public static function offersPlans(Collection $fees): bool
    {
        return $fees->contains(fn (Bill $b) => (int) $b->term === 2);
    }

    /** The term a fee's title names ("Term 1", "First term", "Muhula wa pili"...), or null. */
    public static function termFromTitle(?string ...$titles): ?int
    {
        $text = ' '.mb_strtolower(implode(' ', array_filter($titles))).' ';
        $first = (bool) preg_match('/\bterm\s*(1|one|i)\b|\b(first|1st)\s+term\b|\bmuhula\s*(wa\s*)?(1|kwanza|i)\b/u', $text);
        $second = (bool) preg_match('/\bterm\s*(2|two|ii)\b|\b(second|2nd)\s+term\b|\bmuhula\s*(wa\s*)?(2|pili|ii)\b/u', $text);

        return match (true) {
            $first && ! $second => 1,
            $second && ! $first => 2,
            default => null,
        };
    }

    /** What the website's joining form shows: each fee and the total of each plan. */
    public static function feeList(School $school, int $year): array
    {
        $fees = self::fees($school, $year);

        return [
            'year' => $year,
            'session' => self::session($school, $year)?->name,
            'offers_plans' => self::offersPlans($fees),
            'fees' => $fees->map(fn (Bill $b) => [
                'id' => $b->id,
                'title' => $b->title,
                'amount' => (float) $b->amount,
                'term' => $b->term ? (int) $b->term : null,
                'due_date' => $b->due_date?->format('Y-m-d'),
            ])->all(),
            'totals' => [
                self::PLAN_TERM1 => (float) self::feesFor($fees, self::PLAN_TERM1)->sum('amount'),
                self::PLAN_ANNUAL => (float) $fees->sum('amount'),
            ],
        ];
    }

    /**
     * Create or update a registration from the website's joining form, with
     * its bills. A bill with money on it is never changed by the website:
     * those come back in "locked" and the rest is saved.
     *
     * @return array{student: Student, created: bool, locked: list<string>}
     */
    public static function save(School $school, array $data): array
    {
        return DB::transaction(function () use ($school, $data) {
            $year = (int) $data['intake_year'];
            $session = self::session($school, $year);
            $student = self::find($school, $data['reference']);
            $created = ! $student;
            $plan = in_array($data['fee_plan'] ?? null, self::PLANS, true) ? $data['fee_plan'] : null;

            [$first, $middle, $last] = self::names($data['student']);
            $guardian = self::guardian($school, $data['custodian'], $data['address'] ?? []);

            $registration = array_filter([
                'reference' => $data['reference'],
                'intake_year' => $year,
                'birth_region' => $data['student']['birth_region'] ?? null,
                'religion' => $data['student']['religion'] ?? null,
                'father' => array_filter((array) ($data['father'] ?? [])) ?: null,
                'mother' => array_filter((array) ($data['mother'] ?? [])) ?: null,
                'custodian' => array_filter((array) $data['custodian']),
                'address' => array_filter((array) ($data['address'] ?? [])) ?: null,
                'previous' => array_filter((array) ($data['previous'] ?? [])) ?: null,
                'notes' => $data['notes'] ?? null,
                'fee_plan' => $plan,
                'language' => $data['language'] ?? null,
                'submitted_at' => $data['submitted_at'] ?? null,
                'bill_url' => $data['bill_url'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');
            // Details the school corrected here (Edit details) are kept when the
            // website sends the form again; the bill choices still follow the website.
            if (! empty($student?->registration['edited_at'])) {
                $registration = array_merge($registration, array_intersect_key((array) $student->registration, array_flip(self::EDITED_HERE)));
            }

            $phones = array_values(array_unique(array_filter([
                PhoneNumber::local($data['custodian']['phone'] ?? null),
                PhoneNumber::local($data['father']['phone'] ?? null),
                PhoneNumber::local($data['mother']['phone'] ?? null),
            ])));

            $fields = [
                'guardian_id' => $guardian->id,
                'academic_session_id' => $session?->id,
                'form_one_reference' => $data['reference'],
                'registration' => $registration,
                'billing_phones' => $phones,
            ];
            // The school's own corrections (names, birth date) win over the website's copy.
            if ($created || empty($student->registration['edited_at'])) {
                $fields += [
                    'first_name' => $first,
                    'middle_name' => $middle,
                    'last_name' => $last,
                    'gender' => self::gender($data['student']['gender'] ?? null),
                    // A birth date the website does not have never clears one the school entered.
                    'date_of_birth' => ($data['student']['date_of_birth'] ?? null) ?: $student?->date_of_birth,
                ];
            }

            if ($created) {
                $student = Student::withoutGlobalScopes(['school', 'admitted'])->create($fields + [
                    'school_id' => $school->id,
                    'admission_no' => null,
                    'class_id' => null,
                    'status' => Student::STATUS_REGISTERED,
                ]);
            } else {
                $student->forceFill($fields)->save();
            }

            $locked = self::applyFees($student, $year, $plan)['locked'];

            $extras = FeeExtras::set($student, $year, [
                'bus' => FeeExtras::busBill($year, $data['bus'] ?? null),
                'shop' => FeeExtras::shopBill($year, $data['shop'] ?? null),
            ]);
            if (! $extras['ok']) {
                // A paid bus or shop bill stays; save the other one on its own.
                foreach (['bus', 'shop'] as $category) {
                    if (! in_array($category, $extras['locked'], true)) {
                        FeeExtras::set($student, $year, [$category => $category === 'bus'
                            ? FeeExtras::busBill($year, $data['bus'] ?? null)
                            : FeeExtras::shopBill($year, $data['shop'] ?? null)]);
                    }
                }
                $locked = array_merge($locked, $extras['locked']);
            }
            if (array_key_exists('pocket_amount', $data)) {
                FeeExtras::setPocket($student, $year, $data['pocket_amount'] ? (int) $data['pocket_amount'] : null);
            }

            FeeAccount::useCredit($student);

            return ['student' => $student->fresh(), 'created' => $created, 'locked' => array_values(array_unique($locked))];
        });
    }

    /**
     * Give the student the intake fees their plan includes, and take off the
     * ones it no longer includes while nothing is paid on them.
     *
     * @return array{added: int, removed: int, locked: list<string>}
     */
    public static function applyFees(Student $student, int $year, ?string $plan): array
    {
        $school = School::find($student->school_id);
        $fees = self::fees($school, $year);
        $wanted = self::feesFor($fees, $plan)->keyBy('id');

        $have = StudentBill::withoutGlobalScope('school')
            ->where('student_id', $student->id)
            ->whereIn('bill_id', $fees->pluck('id'))
            ->get()
            ->keyBy('bill_id');

        $added = 0;
        foreach ($wanted as $id => $bill) {
            if (! $have->has($id)) {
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
                $added++;
            }
        }

        $removed = 0;
        $locked = [];
        foreach ($have as $id => $row) {
            if ($wanted->has($id)) {
                continue;
            }
            if (FeeExtras::locked($row)) {
                $locked[] = 'fees';
            } else {
                $row->delete();
                $removed++;
            }
        }

        return ['added' => $added, 'removed' => $removed, 'locked' => array_values(array_unique($locked))];
    }

    /** Gives a new Form One fee to every registration of its year whose plan includes it. */
    public static function giveFee(Bill $bill): int
    {
        $school = School::find($bill->school_id);
        $year = self::yearOf($bill->academicSession()->withoutGlobalScope('school')->first());
        if (! $year) {
            return 0;
        }

        $count = 0;
        foreach (self::lateStudents($bill) as $student) {
            $count += self::applyFees($student, $year, $student->registration['fee_plan'] ?? null)['added'] > 0 ? 1 : 0;
            FeeAccount::useCredit($student);
        }

        return $count;
    }

    /** Registrations of the fee's intake year that should have it and don't. */
    public static function lateStudents(Bill $bill): Collection
    {
        $has = StudentBill::withoutGlobalScope('school')->where('bill_id', $bill->id)->pluck('student_id');

        return Student::withoutGlobalScopes(['school', 'admitted'])
            ->where('school_id', $bill->school_id)
            ->whereNotNull('form_one_reference')
            ->where('academic_session_id', $bill->academic_session_id)
            ->whereIn('status', [Student::STATUS_REGISTERED, 'active'])
            ->whereNotIn('id', $has)
            ->get()
            ->filter(fn (Student $s) => (int) $bill->term !== 2 || ($s->registration['fee_plan'] ?? null) !== self::PLAN_TERM1)
            ->values();
    }

    /**
     * Record a bank payment a parent entered on the website for a Form One
     * bill: it waits, unapplied, for the bank's accountant (Payments → Review).
     */
    public static function recordPayment(Student $student, array $data): Payment
    {
        return Payment::create([
            'school_id' => $student->school_id,
            'student_id' => $student->id,
            'student_bill_id' => null,
            'class_id' => $student->class_id ?? self::formOneClassId($student),
            'amount' => round((float) $data['amount'], 2),
            'payment_method' => $data['method'],
            'bank' => FeeBanks::fromText($data['bank'] ?? null) ?? FeeBanks::fromText($data['method']),
            'reference' => trim($data['reference']),
            'payment_date' => $data['payment_date'],
            'recorded_by' => null,
            'note' => $data['note'] ?? 'Recorded by a parent on the school website (Form One).',
            'status' => 'pending',
            'source' => FeeAccount::SOURCE_WEBSITE,
            'applied' => false,
            'payer_name' => $data['payer_name'] ?? null,
            'payer_phone' => $data['payer_phone'] ?? null,
            'slip_url' => $data['slip_url'] ?? null,
            'external_id' => $data['external_id'] ?? null,
        ]);
    }

    public static function duplicateReference(Student $student, string $reference): bool
    {
        return Payment::withoutGlobalScope('school')
            ->where('student_id', $student->id)
            ->whereRaw('LOWER(reference) = ?', [mb_strtolower(trim($reference))])
            ->where('status', '!=', 'flagged')
            ->exists();
    }

    /** The class of the student's Form One fees, so class accountants see their payments too. */
    public static function formOneClassId(Student $student): ?int
    {
        return Bill::withoutGlobalScope('school')
            ->whereIn('id', StudentBill::withoutGlobalScope('school')->where('student_id', $student->id)->whereNotNull('bill_id')->pluck('bill_id'))
            ->where('for_new_students', true)
            ->value('class_id');
    }

    /** Everything the website's bill page needs. */
    public static function summary(Student $student): array
    {
        $school = School::find($student->school_id);
        $year = (int) ($student->registration['intake_year'] ?? self::yearOf($student->academicSession()->withoutGlobalScope('school')->first()) ?? now()->year);
        $fees = self::fees($school, $year);
        $plan = $student->registration['fee_plan'] ?? null;
        $student->loadMissing(['class' => fn ($q) => $q->withoutGlobalScope('school')]);

        return FeeAccount::summary($student) + [
            'registration' => [
                'reference' => $student->form_one_reference,
                'status' => $student->isRegistration() ? 'registered' : 'admitted',
                'admission_no' => $student->admission_no,
                'admitted_on' => $student->isRegistration() || ! $student->admission_date ? null : \Illuminate\Support\Carbon::parse($student->admission_date)->format('Y-m-d'),
                // Paying the first term admits the student (FirstTermClearance).
                'first_term_remaining' => FirstTermClearance::status($student, $year)['remaining'],
                'class' => $student->class->name ?? null,
                'intake_year' => $year,
                'fee_plan' => $plan,
                'offers_plans' => self::offersPlans($fees),
                'can_add_second_term' => $plan === self::PLAN_TERM1 && self::offersPlans($fees),
                'plan_totals' => [
                    self::PLAN_TERM1 => (float) self::feesFor($fees, self::PLAN_TERM1)->sum('amount'),
                    self::PLAN_ANNUAL => (float) $fees->sum('amount'),
                ],
            ],
            'form_one_payments' => self::payments($student),
            'bank_contacts' => self::bankContacts($school),
        ];
    }

    /**
     * The student's payments as the parent made them: a verified website
     * payment spread over several bills is one payment again, with the
     * website's own number (external_id) so the website can match its copy.
     */
    public static function payments(Student $student): array
    {
        return Payment::withoutGlobalScope('school')
            ->with('verifiedBy:id,name')
            ->where('student_id', $student->id)
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Payment $p) => $p->source === FeeAccount::SOURCE_WEBSITE ? FeeAccount::originId($p) : $p->id)
            ->map(function (Collection $rows, $originId) {
                $p = $rows->firstWhere('id', (int) $originId) ?? $rows->first();
                $website = $p->source === FeeAccount::SOURCE_WEBSITE;
                $state = match (true) {
                    $website && $p->status === 'flagged' && ! $p->applied => 'not_accepted',
                    $website && ! $p->applied => 'waiting',
                    default => 'verified',
                };
                // A flagged payment's note is the accountant's reason (unless none was given).
                $reason = $state === 'not_accepted' && ! str_starts_with((string) $p->note, 'Recorded by a parent') ? $p->note : null;

                return [
                    'id' => $p->id,
                    'external_id' => $p->external_id,
                    'amount' => (float) $rows->sum('amount'),
                    'bank' => $p->bank,
                    'method' => $p->payment_method,
                    'reference' => $p->reference,
                    'date' => $p->payment_date?->format('Y-m-d'),
                    'source' => $p->source,
                    'state' => $state,
                    'reason' => $reason,
                    'reviewed_by' => $state === 'waiting' ? null : $p->verifiedBy?->name,
                    'reviewed_at' => $state === 'waiting' ? null : $p->updated_at?->toDateTimeString(),
                ];
            })
            ->values()
            ->all();
    }

    /** Each bank's accountants with a phone number (Staff → Edit → Fees bank), for parents. */
    public static function bankContacts(School $school): array
    {
        // The phone on the staff record first, as for SMS (ParentSms::staffPhone()).
        return User::withoutGlobalScope('school')
            ->where('school_id', $school->id)
            ->whereNotNull('fee_bank')
            ->with('staff')
            ->orderBy('first_name')
            ->get()
            ->map(fn (User $u) => ['user' => $u, 'phone' => trim((string) ParentSms::staffPhone($u))])
            ->filter(fn ($r) => FeeBanks::of($r['user']) && $r['phone'] !== '')
            ->groupBy(fn ($r) => $r['user']->fee_bank)
            ->map(fn ($rows) => $rows->map(fn ($r) => [
                'name' => trim("{$r['user']->first_name} {$r['user']->last_name}"),
                'phone' => PhoneNumber::local($r['phone']) ?? $r['phone'],
            ])->values()->all())
            ->all();
    }

    /**
     * Admit a registration: it gets its class (Form One stream) and admission
     * number and becomes an active student. Its bills and payments stay.
     */
    public static function admit(Student $student, SchoolClass $class, string $admissionNo, ?string $date = null, ?string $dateOfBirth = null): Student
    {
        $student->forceFill(array_filter(['date_of_birth' => $dateOfBirth]) + [
            'admission_no' => trim($admissionNo),
            'class_id' => $class->id,
            'status' => 'active',
            'admission_date' => $date ?: now()->toDateString(),
        ])->save();

        // Payments made before admission belong to the student's class from now on.
        Payment::withoutGlobalScope('school')->where('student_id', $student->id)->whereNull('class_id')
            ->update(['class_id' => $class->id]);

        // An enrollment in the intake year, which marks, results and attendance go by.
        $session = $student->academicSession()->withoutGlobalScope('school')->first()
            ?? (isset($student->registration['intake_year']) ? self::session(School::find($student->school_id), (int) $student->registration['intake_year']) : null);
        if ($session) {
            $enrollment = Enrollment::withoutGlobalScope('school')->firstOrNew(['student_id' => $student->id, 'academic_session_id' => $session->id]);
            $enrollment->forceFill(['school_id' => $student->school_id, 'class_id' => $class->id, 'status' => $enrollment->status ?: 'active']);
            if (! $enrollment->exists) {
                $enrollment->roll_no = Enrollment::withoutGlobalScope('school')->where('class_id', $class->id)->where('academic_session_id', $session->id)->count() + 1;
            }
            $enrollment->save();
        }

        return $student;
    }

    /** The next admission number in the school's series: the highest number with the same pattern, plus one. */
    public static function suggestAdmissionNo(School $school, ?int $year = null): ?string
    {
        $numbers = Student::withoutGlobalScopes(['school', 'admitted'])->withTrashed()
            ->where('school_id', $school->id)
            ->whereNotNull('admission_no')
            ->pluck('admission_no')
            ->map(fn ($n) => trim((string) $n))
            ->filter(fn ($n) => preg_match('/\d+$/', $n));
        if ($numbers->isEmpty()) {
            return null;
        }

        // Prefer the intake year's own series ("2027/0001") when there is one, else the newest pattern.
        $parse = function (string $n) {
            preg_match('/^(.*?)(\d+)$/', $n, $m);

            return ['prefix' => $m[1], 'digits' => $m[2], 'value' => (int) $m[2]];
        };
        $parsed = $numbers->map($parse);
        $pool = $year ? $parsed->filter(fn ($p) => str_contains($p['prefix'], (string) $year)) : collect();
        if ($pool->isEmpty()) {
            $prefix = $parsed->sortByDesc('value')->first()['prefix'];
            $pool = $parsed->where('prefix', $prefix);
        }
        $top = $pool->sortByDesc('value')->first();
        $taken = $numbers->map(fn ($n) => mb_strtolower($n))->flip();

        $next = $top['value'];
        do {
            $next++;
            $candidate = $top['prefix'].str_pad((string) $next, strlen($top['digits']), '0', STR_PAD_LEFT);
        } while (isset($taken[mb_strtolower($candidate)]));

        return $candidate;
    }

    /** @return array{0: string, 1: ?string, 2: string} first, middle, last */
    private static function names(array $student): array
    {
        $first = trim((string) ($student['first_name'] ?? ''));
        $last = trim((string) ($student['last_name'] ?? ''));
        if ($first !== '' && $last !== '') {
            return [$first, trim((string) ($student['middle_name'] ?? '')) ?: null, $last];
        }

        // Older website bills have the full name only.
        $words = preg_split('/\s+/', trim((string) ($student['full_name'] ?? ''))) ?: [];
        $first = array_shift($words) ?: 'Student';
        $last = array_pop($words) ?: $first;

        return [$first, $words ? implode(' ', $words) : null, $last];
    }

    private static function gender(?string $value): string
    {
        return in_array(mb_strtolower((string) $value), ['female', 'f', 'girl', 'me', 'ke', 'mwanamke', 'msichana'], true) ? 'female' : 'male';
    }

    /** The custodian as the student's guardian: the school's guardian with that phone number, else a new one. */
    private static function guardian(School $school, array $custodian, array $address): Guardian
    {
        $key = PhoneNumber::key($custodian['phone'] ?? null);
        $guardian = $key ? Guardian::withoutGlobalScope('school')
            ->where('school_id', $school->id)
            ->where('phone', 'like', '%'.substr($key, -6).'%')
            ->get()
            ->first(fn (Guardian $g) => PhoneNumber::key($g->phone) === $key) : null;

        $email = filter_var($custodian['email'] ?? null, FILTER_VALIDATE_EMAIL) ?: null;
        $emailFree = $email && ! Guardian::withoutGlobalScope('school')->where('school_id', $school->id)
            ->where('email', $email)->when($guardian, fn ($q) => $q->whereKeyNot($guardian->id))->exists();
        $place = collect([$address['street'] ?? null, $address['district'] ?? null, $address['region'] ?? null])->filter()->implode(', ');

        if ($guardian) {
            $guardian->forceFill(array_filter([
                'email' => $guardian->email ? null : ($emailFree ? $email : null),
                'address' => $guardian->address ? null : ($place ?: null),
            ]))->save();

            return $guardian;
        }

        $words = preg_split('/\s+/', trim((string) ($custodian['name'] ?? ''))) ?: [];
        $first = array_shift($words) ?: 'Mzazi';
        $relation = trim((string) ($custodian['relationship'] ?? '')) ?: 'Guardian';

        return Guardian::withoutGlobalScope('school')->create([
            'school_id' => $school->id,
            'first_name' => $first,
            'last_name' => $words ? implode(' ', $words) : '-',
            'gender' => match (mb_strtolower($relation)) {
                'father', 'baba' => 'male',
                'mother', 'mama' => 'female',
                default => null,
            },
            'relation_to_student' => Str::limit($relation, 60, ''),
            'phone' => PhoneNumber::local($custodian['phone']) ?? $custodian['phone'],
            'email' => $emailFree ? $email : null,
            'address' => $place ?: null,
        ]);
    }
}
