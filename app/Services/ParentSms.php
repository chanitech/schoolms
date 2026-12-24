<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\Mark;
use App\Models\Payment;
use App\Models\School;
use App\Models\SmsLog;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Support\FeeBanks;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Automatic SMS to parents, switched on per school under SMS → Automatic SMS:
 * absence, results published, payment receipt, payment not accepted, fee
 * reminders, an alert to the bank's accountant when a parent records a
 * payment on the school website, and, when the school admits a Form One
 * registration, one SMS to the parent and one to the staff roles chosen
 * (for example the second master or the registrar). Fee balances are sent by hand from
 * SMS → Fee Balances. Fee texts are kept to one SMS (160 characters), since
 * the school pays for each one.
 *
 * Every message carries a dedupe key, so one event texts a parent once even
 * if a register is saved twice or an exam is unpublished and published again.
 */
class ParentSms
{
    public const DEFAULTS = [
        'absence'       => false,
        'results'       => false,
        'receipt'       => false,
        'fee_reminder'  => false,
        'not_accepted'  => false,
        'accountant_alert' => false,
        'admitted'      => false,  // a Form One registration admitted: the parent
        'admitted_staff' => false, // ...and the staff in admitted_roles
        'admitted_roles' => [],
        'weekly_summary' => false, // once a week: the year's fees summary to the staff in summary_roles (WeeklyFeesSummary)
        'summary_roles' => ['treasurer', 'accountant'],
        'summary_day' => 1,        // 1 = Monday ... 7 = Sunday
        'summary_hour' => 7,       // from 07:00
        'cleared_staff' => false,  // once a week: students cleared to report, to the staff in cleared_roles (ClearedToReportSms)
        'cleared_roles' => [],
        'cleared_day' => 1,        // 1 = Monday ... 7 = Sunday
        'cleared_hour' => 7,       // from 07:00
        'language'      => 'sw',
        'reminder_days' => 3,
        'signature'     => null,
        'sender_id'     => null,   // empty: the server's BEEM_SENDER_ID
        'pay_info'      => null,   // the payment line of the fee balance SMS
    ];

    /** One SMS: longer texts are charged as two or more. */
    public const SMS_LENGTH = 160;

    public const TEMPLATES = [
        'sw' => [
            'absence'      => 'Habari {guardian}, {student} ({class}) hakuhudhuria shule leo {date}. Tafadhali wasiliana na shule. {school}',
            'results'      => 'Mzazi, matokeo ya {exam} yametoka. Ingia kwenye programu ya ShulePRO kuona matokeo ya mwanafunzi wako. {school}',
            'receipt'      => 'Tumepokea TZS {amount} ya {bill} kwa {student}. Salio: TZS {balance}. Risiti #{receipt}. Asante. {school}',
            'receipt_form_one' => 'Tumepokea TZS {amount} kwa {student}. Ada ya Kidato cha Kwanza imelipwa yote; aripoti shuleni Januari {year}. Risiti #{receipt}. {school}',
            'receipt_form_one_short' => 'Tumepokea TZS {amount} kwa {student}. Ada ya Kidato cha Kwanza imelipwa yote; aripoti Januari {year}. {school}',
            'fee_reminder' => 'Mzazi, kumbukumbu: {bill} ya {student}, salio TZS {balance}, inatakiwa kulipwa {due}. {school}',
            'fee_due'      => 'Mzazi, leo ni mwisho wa kulipa {bill} ya {student}. Salio: TZS {balance}. {school}',
            'not_accepted' => 'Mzazi, malipo ya TZS {amount} kwa ajili ya {student} (kumb. {reference}) hayakukubaliwa. {reason} {school}',
            'reason'       => 'Sababu: {note}.',
            'reason_call'  => 'Wasiliana na mhasibu {phone}.',
            'reason_none'  => 'Wasiliana na mhasibu wa shule.',
            'accountant_alert' => 'Malipo mapya ya tovuti: TZS {amount}, {student} ({adm}), {bank}, kumb. {reference}. Yahakiki kwenye ShulePRO.',
            'admitted'     => 'Mzazi, {student} amepokelewa rasmi {class}. Namba ya usajili: {adm}. Karibu {school}',
            'admitted_short' => 'Mzazi, {student} amepokelewa {class}. Namba ya usajili: {adm}. {school}',
            'admitted_staff' => 'Mwanafunzi mpya: {student} ({adm}) amepokelewa {class} na {by}. Kidato cha Kwanza {year}: {admitted} kati ya {total} wamepokelewa.',
            'admitted_staff_short' => 'Mwanafunzi mpya: {student} ({adm}) amepokelewa {class}. Kidato cha Kwanza {year}: {admitted}/{total} wamepokelewa.',
            'admitted_staff_auto' => 'Mwanafunzi mpya: {student} ({adm}) amepokelewa {class} baada ya kulipa muhula wa kwanza. Kidato cha Kwanza {year}: {admitted}/{total}.',
            'receipt_cleared' => 'Tumepokea TZS {amount} kwa {student}. Ada ya muhula wa kwanza {year} imekamilika; anaruhusiwa kuripoti {class}. Risiti #{receipt}. {school}',
            'receipt_cleared_short' => 'Tumepokea TZS {amount} kwa {student}. Muhula wa kwanza {year} umelipwa; anaruhusiwa kuripoti. {school}',
            'balance'      => 'Mzazi, salio la ada ya {student} ({class}) ni TZS {balance}. {pay} {school}',
            'balance_short' => 'Mzazi, salio la ada ya {student} ni TZS {balance}. {pay} {school}',
        ],
        'en' => [
            'absence'      => 'Hello {guardian}, {student} ({class}) was absent from school today, {date}. Please contact the school. {school}',
            'results'      => 'Dear parent, {exam} results are out. Open the ShulePRO app to see your child\'s results. {school}',
            'receipt'      => 'Received TZS {amount} for {student}\'s {bill}. Balance: TZS {balance}. Receipt #{receipt}. Thank you. {school}',
            'receipt_form_one' => 'Received TZS {amount} for {student}. The Form One bill is fully paid: report to school in January {year}. Receipt #{receipt}. {school}',
            'receipt_form_one_short' => 'Received TZS {amount} for {student}. Form One bill fully paid: report in January {year}. {school}',
            'fee_reminder' => 'Dear parent, reminder: {student}\'s {bill} balance of TZS {balance} is due on {due}. {school}',
            'fee_due'      => 'Dear parent, today is the last day to pay {student}\'s {bill}. Balance: TZS {balance}. {school}',
            'not_accepted' => 'Dear parent, the payment of TZS {amount} for {student} (ref. {reference}) was not accepted. {reason} {school}',
            'reason'       => 'Reason: {note}.',
            'reason_call'  => 'Please call the accountant on {phone}.',
            'reason_none'  => 'Please contact the school accountant.',
            'accountant_alert' => 'New website payment: TZS {amount}, {student} ({adm}), {bank}, ref. {reference}. Please verify it in ShulePRO.',
            'admitted'     => 'Dear parent, {student} has been admitted to {class}. Admission number: {adm}. Welcome to {school}',
            'admitted_short' => 'Dear parent, {student} is admitted to {class}. Admission number: {adm}. {school}',
            'admitted_staff' => 'New student: {student} ({adm}) admitted to {class} by {by}. Form One {year}: {admitted} of {total} admitted.',
            'admitted_staff_short' => 'New student: {student} ({adm}) admitted to {class}. Form One {year}: {admitted}/{total} admitted.',
            'admitted_staff_auto' => 'New student: {student} ({adm}) admitted to {class} after paying the first term. Form One {year}: {admitted}/{total}.',
            'receipt_cleared' => 'Received TZS {amount} for {student}. First term {year} fees are paid: may report to {class}. Receipt #{receipt}. {school}',
            'receipt_cleared_short' => 'Received TZS {amount} for {student}. First term {year} paid: may report to school. {school}',
            'balance'      => 'Dear parent, the fee balance of {student} ({class}) is TZS {balance}. {pay} {school}',
            'balance_short' => 'Dear parent, the fee balance of {student} is TZS {balance}. {pay} {school}',
        ],
    ];

    public function __construct(private SmsService $sms) {}

    public static function settings(School $school): array
    {
        return array_merge(self::DEFAULTS, $school->sms_settings ?? []);
    }

    /** Whether a message is switched on for this school (default: the open school). */
    public static function enabled(string $key, ?School $school = null): bool
    {
        $school ??= app()->bound('currentSchool') ? app('currentSchool') : null;

        return $school && ! empty(self::settings($school)[$key]);
    }

    public static function render(string $template, array $vars): string
    {
        $text = strtr($template, collect($vars)->mapWithKeys(fn ($v, $k) => ['{' . $k . '}' => (string) $v])->all());

        // An empty part (no payment line, no reason) leaves two spaces.
        return trim(preg_replace('/ {2,}/', ' ', $text));
    }

    /**
     * Characters outside the GSM alphabet (curly quotes, long dashes) make
     * the whole text Unicode, where one SMS holds only 70 characters.
     */
    public static function clean(?string $text): string
    {
        return trim(strtr((string) $text, [
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"',
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{2026}" => '...', "\u{00A0}" => ' ',
        ]));
    }

    /** The first text that fits in one SMS, else the shortest one offered. */
    public static function fit(array $variants): string
    {
        foreach ($variants as $text) {
            if (mb_strlen($text) <= self::SMS_LENGTH) return $text;
        }

        return collect($variants)->sortBy(fn ($t) => mb_strlen($t))->first();
    }

    /** Sample messages for the settings page, using made-up names. */
    public static function previews(School $school, array $settings): array
    {
        $sig = self::signature($school, $settings);
        $t = self::TEMPLATES[$settings['language']] ?? self::TEMPLATES['sw'];
        $common = ['school' => $sig, 'guardian' => 'Amina', 'student' => 'Juma Hassan', 'class' => 'Form II A'];

        return [
            'absence'      => self::render($t['absence'], $common + ['date' => now()->format('d/m/Y')]),
            'results'      => self::render($t['results'], $common + ['exam' => 'Terminal Examination Term II']),
            'receipt'      => self::render($t['receipt'], $common + ['amount' => '380,000', 'bill' => 'School Fees - Term II', 'balance' => '0', 'receipt' => '00123']),
            'fee_reminder' => self::render($t['fee_reminder'], $common + ['bill' => 'School Fees - Term II', 'balance' => '150,000', 'due' => now()->addDays((int) $settings['reminder_days'])->format('d/m/Y')]),
            'fee_due'      => self::render($t['fee_due'], $common + ['bill' => 'School Fees - Term II', 'balance' => '150,000']),
            'not_accepted' => self::render($t['not_accepted'], $common + ['amount' => '500,000', 'reference' => 'NMB7781234',
                'reason' => self::render($t['reason'], ['note' => $settings['language'] === 'en' ? 'not found in the bank statement' : 'hayajaonekana benki'])]),
            'accountant_alert' => self::render($t['accountant_alert'], $common + ['amount' => '500,000', 'adm' => '0123', 'bank' => 'NMB Bank', 'reference' => 'NMB7781234']),
            'admitted'     => self::render($t['admitted'], ['class' => 'Form I A', 'adm' => 'KASS/2027/0001'] + $common),
            'admitted_staff' => self::render($t['admitted_staff'], ['class' => 'Form I A', 'adm' => 'KASS/2027/0001', 'by' => 'Neema Mushi', 'year' => now()->addYear()->year, 'admitted' => 57, 'total' => 300] + $common),
            'balance'      => self::render($t['balance'], $common + ['balance' => '1,185,000', 'pay' => self::clean($settings['pay_info'] ?? '')]),
        ];
    }

    /** "First Last", without middle names, to keep texts short. */
    private static function shortName($person): string
    {
        return trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? ''));
    }

    /** A staff member's phone: their account's, else their staff record's. */
    public static function staffPhone(?User $user): ?string
    {
        if (! $user) return null;

        return $user->phone ?: $user->staff()->value('phone');
    }

    /**
     * Calls from the website's API have no school opened: open this one while
     * the texts are sent, so the log rows belong to it.
     */
    private function asSchool(School $school, callable $send)
    {
        if (app()->bound('currentSchool')) return $send();

        app()->instance('currentSchool', $school);
        try {
            return $send();
        } finally {
            app()->forgetInstance('currentSchool');
        }
    }

    private static function signature(School $school, array $settings): string
    {
        return trim($settings['signature'] ?: $school->name);
    }

    private function school(): ?School
    {
        return app()->bound('currentSchool') ? app('currentSchool') : null;
    }

    private function alreadySent(string $key): bool
    {
        return SmsLog::where('dedupe_key', $key)->where('status', 'sent')->exists();
    }

    private static function money($amount): string
    {
        return number_format((float) $amount, 0);
    }

    private static function guardianName($guardian): string
    {
        return trim($guardian->first_name ?? '') ?: 'Mzazi';
    }

    /**
     * @param  Collection<int, Student>  $students  students just marked absent
     */
    public function absences(Collection $students, string $date, string $className): int
    {
        $school = $this->school();
        if (! $school) return 0;
        $s = self::settings($school);
        if (! $s['absence']) return 0;

        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $sent = 0;
        foreach ($students as $student) {
            $guardian = $student->loadMissing('guardian')->guardian;
            $key = "absence:{$student->id}:{$date}";
            if (! $guardian?->phone || $this->alreadySent($key)) continue;

            $msg = self::render($t['absence'], [
                'guardian' => self::guardianName($guardian),
                'student'  => trim("{$student->first_name} {$student->last_name}"),
                'class'    => $className,
                'date'     => Carbon::parse($date)->format('d/m/Y'),
                'school'   => self::signature($school, $s),
            ]);
            $r = $this->sms->sendSingle($guardian->phone, $msg, 'absence', trim("{$guardian->first_name} {$guardian->last_name}"), $key);
            $sent += $r['sent'];
        }
        return $sent;
    }

    /** One bulk message to the parents of every student who has marks in this exam. */
    public function resultsPublished(Exam $exam): int
    {
        $school = $this->school();
        if (! $school) return 0;
        $s = self::settings($school);
        $key = "results:{$exam->id}";
        if (! $s['results'] || $this->alreadySent($key)) return 0;

        $studentIds = Mark::where('exam_id', $exam->id)->distinct()->pluck('student_id');
        $recipients = Student::with('guardian')->whereIn('id', $studentIds)->get()
            ->pluck('guardian')->filter(fn ($g) => $g && $g->phone)
            ->unique('phone')
            ->map(fn ($g) => ['phone' => $g->phone, 'name' => trim("{$g->first_name} {$g->last_name}")])
            ->values()->all();
        if (! $recipients) return 0;

        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $msg = self::render($t['results'], ['exam' => $exam->name, 'school' => self::signature($school, $s)]);

        return $this->sms->sendBulk($recipients, $msg, 'results', $key)['sent'];
    }

    /**
     * @param  float|null  $amount  the whole amount when one payment was split over several bills
     */
    public function paymentReceipt(Payment $payment, ?float $amount = null): int
    {
        $school = $this->school();
        if (! $school) return 0;
        $s = self::settings($school);
        $key = "receipt:{$payment->id}";
        if (! $s['receipt'] || $this->alreadySent($key)) return 0;

        $payment->loadMissing('studentBill.bill', 'student.guardian');
        $guardian = $payment->student?->guardian;
        if (! $guardian?->phone) return 0;

        // Did this payment clear the first term (FirstTermClearance)? Checked
        // first, so the same one SMS can say the student may report.
        $clearance = FirstTermClearance::changedNow($payment->student);
        if ($clearance) {
            $payment->student->refresh()->load('class');
            if ($clearance === 'admitted' && $this->alreadySent("admitted:{$payment->student->id}")) {
                return 0;   // the admission SMS told the parent the class and admission number: one SMS is enough
            }
        }

        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $bill = $payment->studentBill?->bill?->title ?? 'ada';
        $balance = $payment->studentBill?->balance ?? 0;
        if ($payment->source === FeeAccount::SOURCE_WEBSITE) {
            // A website payment can be spread over several bills: the parent
            // paid "fees", so quote the whole amount and the student's whole balance.
            $bill = $s['language'] === 'en' ? 'fees' : 'ada';
            $balance = max(0, FeeAccount::summary($payment->student)['totals']['balance']);
        }
        // A Form One registration whose bill is now fully paid: tell the parent
        // the student may report, in the same one SMS.
        $formOne = $payment->student->isRegistration() && $payment->source === FeeAccount::SOURCE_WEBSITE && $balance <= 0;
        $vars = [
            'amount'  => self::money($amount ?? $payment->amount),
            'bill'    => $bill,
            'student' => trim("{$payment->student->first_name} {$payment->student->last_name}"),
            'balance' => self::money($balance),
            'receipt' => str_pad($payment->id, 5, '0', STR_PAD_LEFT),
            'year'    => $payment->student->registration['intake_year'] ?? now()->addYear()->year,
            'school'  => self::signature($school, $s),
        ];
        if ($clearance) {
            $vars['year'] = FirstTermClearance::status($payment->student)['year'] ?? $vars['year'];
            $vars['class'] = $payment->student->class?->name;
            $msg = self::fit(array_filter([
                $vars['class'] ? self::render($t['receipt_cleared'], $vars) : null,
                self::render($t['receipt_cleared_short'], $vars),
                self::render($t['receipt_cleared_short'], ['student' => trim($payment->student->first_name)] + $vars),
            ]));
        } else {
            $msg = $formOne
                ? self::fit([self::render($t['receipt_form_one'], $vars), self::render($t['receipt_form_one_short'], $vars)])
                : self::render($t['receipt'], $vars);
        }

        return $this->sms->sendSingle($guardian->phone, $msg, 'receipt', trim("{$guardian->first_name} {$guardian->last_name}"), $key)['sent'];
    }

    /**
     * A payment a parent recorded on the school website that the bank's
     * accountant did not accept (flagged): the parent is told, with the
     * accountant's reason when one was given.
     */
    public function paymentNotAccepted(Payment $payment, ?string $reason = null): int
    {
        $school = $this->school();
        if (! $school) return 0;
        $s = self::settings($school);
        $key = "not_accepted:{$payment->id}";
        if (! $s['not_accepted'] || $payment->source !== FeeAccount::SOURCE_WEBSITE || $payment->applied || $this->alreadySent($key)) return 0;

        $payment->loadMissing('student.guardian');
        $student = $payment->student;
        $guardian = $student?->guardian;
        // The number the parent gave on the website, else the guardian's.
        $phone = $payment->payer_phone ?: $guardian?->phone;
        if (! $student || ! $phone) return 0;

        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $vars = [
            'amount'    => self::money($payment->amount),
            'student'   => self::shortName($student),
            'reference' => Str::limit(self::clean($payment->reference), 20, ''),
            'school'    => self::signature($school, $s),
        ];
        $accountantPhone = self::staffPhone(User::find($payment->verified_by));
        $fallback = $accountantPhone
            ? self::render($t['reason_call'], ['phone' => $accountantPhone])
            : $t['reason_none'];

        $variants = [];
        $note = rtrim(self::clean($reason), " .!?");
        if ($note !== '') {
            $variants[] = self::render($t['not_accepted'], $vars + ['reason' => self::render($t['reason'], ['note' => $note])]);
            // A long reason is shortened to what one SMS can hold.
            $room = self::SMS_LENGTH - mb_strlen(self::render($t['not_accepted'], $vars + ['reason' => self::render($t['reason'], ['note' => ''])]));
            if ($room >= 15) {
                $variants[] = self::render($t['not_accepted'], $vars + ['reason' => self::render($t['reason'], ['note' => rtrim(mb_substr($note, 0, $room - 3)) . '..'])]);
            }
        }
        $variants[] = self::render($t['not_accepted'], $vars + ['reason' => $fallback]);
        $variants[] = self::render($t['not_accepted'], ['student' => trim($student->first_name)] + $vars + ['reason' => $t['reason_none']]);

        return $this->sms->sendSingle($phone, self::fit($variants), 'not_accepted', $guardian ? self::shortName($guardian) : $payment->payer_name, $key)['sent'];
    }

    /**
     * The accountant(s) of the bank a parent says they paid through, with a
     * phone on their account or staff record. When that bank has nobody with
     * a phone, one treasurer gets it.
     *
     * @return Collection<int, array{phone:string, name:string}>
     */
    public static function bankAccountants(?string $bank): Collection
    {
        $people = $bank
            ? User::where('fee_bank', $bank)->with('staff')->get()
            : collect();
        $withPhone = fn (Collection $users) => $users
            ->map(fn (User $u) => ['phone' => self::staffPhone($u), 'name' => trim($u->name ?: self::shortName($u))])
            ->filter(fn ($r) => app(SmsService::class)->normalizePhone($r['phone']))
            ->unique('phone')->values();

        $found = $withPhone($people);
        if ($found->isEmpty()) {
            $treasurers = User::whereHas('roles', fn ($q) => $q->whereIn('name', ['treasurer', 'chief-accountant']))->with('staff')->get();
            $found = $withPhone($treasurers)->take(1);
        }

        return $found;
    }

    /**
     * The school admitted a Form One registration (class and admission
     * number given): one SMS to the parent, and one to each person in the
     * staff roles chosen under SMS → Automatic SMS, except the person who
     * admitted the student. Each is sent once per student.
     *
     * @return array{parent:int, staff:int}
     */
    public function studentAdmitted(Student $student, ?User $by = null): array
    {
        $school = School::find($student->school_id);
        if (! $school) return ['parent' => 0, 'staff' => 0];
        $s = self::settings($school);

        return $this->asSchool($school, function () use ($s, $school, $student, $by) {
            $student->loadMissing('guardian', 'class');
            $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
            $vars = [
                'student' => self::shortName($student),
                'class'   => $student->class?->name,
                'adm'     => $student->admission_no,
                'school'  => self::signature($school, $s),
            ];
            $sent = ['parent' => 0, 'staff' => 0];

            $guardian = $student->guardian;
            $key = "admitted:{$student->id}";
            if ($s['admitted'] && $guardian?->phone && ! $this->alreadySent($key)) {
                $sent['parent'] = $this->sms->sendSingle($guardian->phone, self::fit([
                    self::render($t['admitted'], $vars),
                    self::render($t['admitted_short'], $vars),
                    self::render($t['admitted_short'], ['student' => trim($student->first_name)] + $vars),
                ]), 'admitted', self::shortName($guardian), $key)['sent'];
            }

            $key = "admitted_staff:{$student->id}";
            $recipients = $s['admitted_staff'] ? self::admissionStaff((array) $s['admitted_roles'], $by) : collect();
            if ($recipients->isNotEmpty() && ! $this->alreadySent($key)) {
                $year = $student->registration['intake_year'] ?? null;
                $intake = Student::withoutGlobalScope('admitted')->whereNotNull('form_one_reference')
                    ->when($year, fn ($q) => $q->where('registration->intake_year', $year));
                $staffVars = $vars + [
                    'by'       => $by ? trim($by->name ?: self::shortName($by)) : 'ShulePRO',
                    'year'     => $year ?? now()->year,
                    'admitted' => (clone $intake)->where('status', '!=', Student::STATUS_REGISTERED)->count(),
                    'total'    => (clone $intake)->count(),
                ];
                $sent['staff'] = $this->sms->sendBulk($recipients->all(), self::fit([
                    // Admitted by ShulePRO itself once the first term was paid (App\Services\FirstTermClearance).
                    ...($by ? [] : [self::render($t['admitted_staff_auto'], $staffVars)]),
                    self::render($t['admitted_staff'], $staffVars),
                    self::render($t['admitted_staff_short'], $staffVars),
                    self::render($t['admitted_staff_short'], ['student' => trim($student->first_name)] + $staffVars),
                ]), 'admitted_staff', $key)['sent'];
            }

            return $sent;
        });
    }

    /**
     * The staff told about admissions: everyone with one of these roles and
     * a phone, except the person who admitted the student.
     *
     * @return Collection<int, array{phone:string, name:string}>
     */
    public static function admissionStaff(array $roles, ?User $except = null): Collection
    {
        if ($roles === []) return collect();

        $school = app()->bound('currentSchool') ? app('currentSchool') : null;
        if (! $school) return collect();

        // The school's own staff only (the school scope also lets platform super admins through).
        return User::whereHas('roles', fn ($q) => $q->whereIn('name', $roles))
            ->where('users.school_id', $school->id)
            ->when($except, fn ($q) => $q->where('users.id', '!=', $except->id))
            ->with('staff')->get()
            ->map(fn (User $u) => ['phone' => self::staffPhone($u), 'name' => trim($u->name ?: self::shortName($u))])
            ->filter(fn ($r) => app(SmsService::class)->normalizePhone($r['phone']))
            ->unique('phone')->values();
    }

    /** A parent recorded a payment on the school website: tell the bank's accountant. */
    public function websitePaymentAlert(School $school, Payment $payment): int
    {
        $s = self::settings($school);
        if (! $s['accountant_alert']) return 0;

        return $this->asSchool($school, function () use ($s, $payment) {
            $key = "accountant_alert:{$payment->id}";
            if ($this->alreadySent($key)) return 0;

            $recipients = self::bankAccountants($payment->bank);
            if ($recipients->isEmpty()) return 0;

            $payment->loadMissing('student');
            $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
            $vars = [
                'amount'    => self::money($payment->amount),
                'student'   => self::shortName($payment->student),
                'adm'       => $payment->student?->number,
                'bank'      => FeeBanks::name($payment->bank) ?? Str::limit(self::clean($payment->payment_method), 20, ''),
                'reference' => Str::limit(self::clean($payment->reference), 20, ''),
            ];
            $msg = self::fit([
                self::render($t['accountant_alert'], $vars),
                self::render($t['accountant_alert'], ['student' => trim($payment->student?->first_name)] + $vars),
            ]);

            return $this->sms->sendBulk($recipients->all(), $msg, 'accountant_alert', $key)['sent'];
        });
    }

    /**
     * Each student's whole fee balance (every bill, credits and debts from
     * earlier years included), for students who owe and have a guardian
     * phone. Used by SMS → Fee Balances to count and to send.
     *
     * @return Collection<int, array{student:Student, phone:string, balance:float, message:string}>
     */
    public static function balanceMessages(School $school, Collection $students, ?string $payInfo = null): Collection
    {
        $s = self::settings($school);
        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $balances = StudentBill::withoutGlobalScope('school')
            ->whereIn('student_id', $students->pluck('id'))
            ->groupBy('student_id')
            ->selectRaw('student_id, SUM(balance) as balance')
            ->pluck('balance', 'student_id');
        $sms = app(SmsService::class);
        $pay = self::clean($payInfo ?? $s['pay_info']);

        return $students
            ->map(function (Student $student) use ($balances, $sms, $t, $pay, $school, $s) {
                $balance = (float) ($balances[$student->id] ?? 0);
                $phone = $student->guardian?->phone;
                if ($balance <= 0 || ! $sms->normalizePhone($phone)) return null;

                $vars = [
                    'student' => self::shortName($student),
                    'class'   => $student->class?->name ?? $student->schoolClass?->name,
                    'balance' => self::money($balance),
                    'pay'     => $pay,
                    'school'  => self::signature($school, $s),
                ];

                return [
                    'student' => $student,
                    'phone'   => $phone,
                    'balance' => $balance,
                    'message' => self::fit([
                        self::render($t['balance'], $vars),
                        self::render($t['balance_short'], $vars),
                        self::render($t['balance_short'], ['student' => trim($student->first_name)] + $vars),
                    ]),
                ];
            })
            ->filter()->values();
    }

    /**
     * Text each parent their child's fee balance, once a day at most: when a
     * run is cut short, sending again reaches only the parents not yet texted.
     *
     * @return array{sent:int, skipped:int}
     */
    public function balances(School $school, Collection $students, ?string $payInfo = null): array
    {
        if (function_exists('set_time_limit')) @set_time_limit(0);
        ignore_user_abort(true);

        return $this->asSchool($school, function () use ($school, $students, $payInfo) {
            $sent = $skipped = 0;
            foreach (self::balanceMessages($school, $students, $payInfo) as $row) {
                $key = 'balance:' . $row['student']->id . ':' . now()->toDateString();
                if ($this->alreadySent($key)) {
                    $skipped++;
                    continue;
                }
                $guardian = $row['student']->guardian;
                $sent += $this->sms->sendSingle($row['phone'], $row['message'], 'balance', $guardian ? self::shortName($guardian) : null, $key)['sent'];
            }

            return ['sent' => $sent, 'skipped' => $skipped];
        });
    }

    /**
     * Daily run (sms:fee-reminders): bills with a balance that fall due in
     * `reminder_days` days get a reminder; bills due today get a last-day notice.
     *
     * @return array{sent:int, checked:int}
     */
    public function feeReminders(School $school, ?Carbon $today = null): array
    {
        $s = self::settings($school);
        if (! $s['fee_reminder']) return ['sent' => 0, 'checked' => 0];

        $today = ($today ?? now())->copy()->startOfDay();
        $ahead = $today->copy()->addDays(max(1, (int) $s['reminder_days']));
        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $sent = 0;

        // Form One registrations are left out: the school pays per SMS, and
        // their parents follow the bill on the website until admission.
        $bills = StudentBill::with('bill', 'student.guardian')
            ->whereHas('student', fn ($q) => $q->where('students.status', '!=', Student::STATUS_REGISTERED))
            ->where('balance', '>', 0)
            ->whereIn('status', ['unpaid', 'partial'])
            ->where(function ($q) use ($today, $ahead) {
                $q->whereDate('due_date', $today)->orWhereDate('due_date', $ahead);
            })
            ->get();

        foreach ($bills as $sb) {
            $guardian = $sb->student?->guardian;
            if (! $guardian?->phone) continue;

            $dueToday = $sb->due_date->isSameDay($today);
            $key = 'fee:' . $sb->id . ':' . $sb->due_date->toDateString() . ':' . ($dueToday ? 'due' : 'ahead');
            if ($this->alreadySent($key)) continue;

            $msg = self::render($t[$dueToday ? 'fee_due' : 'fee_reminder'], [
                'bill'    => $sb->bill?->title ?? 'ada',
                'student' => trim("{$sb->student->first_name} {$sb->student->last_name}"),
                'balance' => self::money($sb->balance),
                'due'     => $sb->due_date->format('d/m/Y'),
                'school'  => self::signature($school, $s),
            ]);
            $sent += $this->sms->sendSingle($guardian->phone, $msg, 'fee_reminder', trim("{$guardian->first_name} {$guardian->last_name}"), $key)['sent'];
        }

        return ['sent' => $sent, 'checked' => $bills->count()];
    }

    /**
     * Run a notification after the response has been sent, so a slow SMS
     * gateway never delays saving a register or recording a payment.
     */
    public static function afterResponse(callable $send): void
    {
        app()->terminating(function () use ($send) {
            try {
                $send(app(self::class));
            } catch (\Throwable $e) {
                Log::error('Automatic parent SMS failed: ' . $e->getMessage(), ['exception' => $e]);
            }
        });
    }
}
