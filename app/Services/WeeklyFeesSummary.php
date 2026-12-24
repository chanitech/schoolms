<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Once a week (sms:weekly-summary, Monday 07:30) the treasurer and the
 * accountants get one SMS with the year's fees for every student: what is
 * billed, what is paid and the balance, the debt left from earlier years,
 * and the website payments still waiting for verification (an accountant
 * with a fees bank sees their own bank's). Switched on per school under
 * SMS -> Automatic SMS, with the roles to tell.
 */
class WeeklyFeesSummary
{
    public const TEMPLATES = [
        'sw' => [
            'summary'       => 'Ada {year} hadi {date} (TZS): wanafunzi {students}, bili {billed}, imelipwa {paid}, salio {balance}; madeni ya nyuma {earlier}. {waiting}',
            'summary_short' => 'Ada {year} hadi {date} (TZS): bili {billed}, imelipwa {paid}, salio {balance}; madeni ya nyuma {earlier}. {waiting}',
            'summary_tiny'  => 'Ada {year} (TZS): bili {billed}, imelipwa {paid}, salio {balance}. {waiting}',
            'waiting'       => 'Yanasubiri uhakiki: {count} ({amount}).',
            'waiting_bank'  => 'Yanasubiri uhakiki {bank}: {count} ({amount}).',
            'waiting_none'  => 'Hakuna malipo yanayosubiri uhakiki.',
        ],
        'en' => [
            'summary'       => 'Fees {year} to {date} (TZS): {students} students, billed {billed}, paid {paid}, balance {balance}; earlier debt {earlier}. {waiting}',
            'summary_short' => 'Fees {year} to {date} (TZS): billed {billed}, paid {paid}, balance {balance}; earlier debt {earlier}. {waiting}',
            'summary_tiny'  => 'Fees {year} (TZS): billed {billed}, paid {paid}, balance {balance}. {waiting}',
            'waiting'       => 'Waiting for verification: {count} ({amount}).',
            'waiting_bank'  => 'Waiting for verification at {bank}: {count} ({amount}).',
            'waiting_none'  => 'No payments waiting for verification.',
        ],
    ];

    /**
     * The school's figures: students in school and Form One registrations,
     * the year's bills (fees, bus, shop, pocket money), the balance left on
     * bills of earlier years (credits count against it) and the website
     * payments not verified yet, in total and per bank.
     *
     * @return array{year:int, students:int, billed:float, paid:float, balance:float, earlier:float, waiting:array{count:int, amount:float}, banks:array<string, array{count:int, amount:float}>}
     */
    public static function figures(School $school): array
    {
        $year = FirstTermClearance::year($school) ?? (int) now()->year;

        $students = Student::withoutGlobalScopes(['school', 'admitted'])
            ->where('school_id', $school->id)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('status', Student::STATUS_REGISTERED))
            ->pluck('id');

        $billed = $paid = $balance = $earlier = 0.0;
        StudentBill::withoutGlobalScope('school')
            ->with(['bill' => fn ($q) => $q->withoutGlobalScope('school'), 'bill.academicSession' => fn ($q) => $q->withoutGlobalScope('school')->withTrashed()])
            ->where('school_id', $school->id)
            ->whereIn('student_id', $students)
            ->chunkById(500, function ($bills) use ($year, &$billed, &$paid, &$balance, &$earlier) {
                foreach ($bills as $bill) {
                    $when = self::yearOf($bill);
                    if ($when === $year) {
                        $billed += (float) $bill->total_amount;
                        $paid += (float) $bill->amount_paid;
                        $balance += (float) $bill->balance;
                    } elseif ($when === null || $when < $year) {
                        $earlier += (float) $bill->balance;
                    }
                }
            });

        $waiting = Payment::withoutGlobalScope('school')
            ->where('school_id', $school->id)
            ->where('source', FeeAccount::SOURCE_WEBSITE)
            ->where('applied', false)
            ->where('status', 'pending')
            ->get(['amount', 'bank']);

        return [
            'year' => $year,
            'students' => $students->count(),
            'billed' => $billed,
            'paid' => $paid,
            'balance' => $balance,
            'earlier' => $earlier,
            'waiting' => ['count' => $waiting->count(), 'amount' => (float) $waiting->sum('amount')],
            'banks' => $waiting->groupBy(fn ($p) => (string) $p->bank)
                ->map(fn (Collection $rows) => ['count' => $rows->count(), 'amount' => (float) $rows->sum('amount')])
                ->all(),
        ];
    }

    /** The year a bill belongs to: bus, shop and pocket money by their own year; brought-forward balances to the year they came from. */
    private static function yearOf(StudentBill $bill): ?int
    {
        if ($bill->carried_from_year) {
            return (int) $bill->carried_from_year;
        }
        if ($bill->category && ! empty($bill->details['year'])) {
            return (int) $bill->details['year'];
        }

        return FirstTermClearance::billYear($bill);
    }

    /** The text for one person: an accountant with a fees bank sees that bank's waiting payments. */
    public static function message(array $figures, string $language, ?string $bank, ?Carbon $now = null): string
    {
        $t = self::TEMPLATES[$language] ?? self::TEMPLATES['sw'];
        $money = fn ($n) => number_format((float) $n, 0);

        $waiting = $bank !== null ? ($figures['banks'][$bank] ?? ['count' => 0, 'amount' => 0]) : $figures['waiting'];
        $waitingText = $waiting['count'] > 0
            ? ParentSms::render($t[$bank !== null ? 'waiting_bank' : 'waiting'], [
                'count' => $waiting['count'], 'amount' => $money($waiting['amount']), 'bank' => strtoupper($bank ?? ''),
            ])
            : $t['waiting_none'];

        $vars = [
            'year' => $figures['year'],
            'date' => ($now ?? now())->format('d/m'),
            'students' => number_format($figures['students']),
            'billed' => $money($figures['billed']),
            'paid' => $money($figures['paid']),
            'balance' => $money($figures['balance']),
            'earlier' => $money($figures['earlier']),
            'waiting' => $waitingText,
        ];

        return ParentSms::fit([
            ParentSms::render($t['summary'], $vars),
            ParentSms::render($t['summary_short'], $vars),
            ParentSms::render($t['summary_tiny'], $vars),
        ]);
    }

    /**
     * The people told: everyone in the roles chosen, with a phone, once each.
     *
     * @return Collection<int, array{user:User, phone:string, name:string}>
     */
    public static function recipients(School $school, array $roles): Collection
    {
        if ($roles === []) {
            return collect();
        }

        $sms = app(SmsService::class);

        return User::whereHas('roles', fn ($q) => $q->whereIn('name', $roles))
            ->where('users.school_id', $school->id)
            ->with('staff')->orderBy('users.id')->get()
            ->map(fn (User $u) => ['user' => $u, 'phone' => ParentSms::staffPhone($u), 'name' => trim((string) $u->name)])
            ->filter(fn ($r) => $sms->normalizePhone($r['phone']))
            ->unique(fn ($r) => $sms->normalizePhone($r['phone']))
            ->values();
    }

    /**
     * Send this week's summary, once per person per week (a second run in
     * the same week sends nothing).
     *
     * @return array{sent:int, people:int}
     */
    public static function send(School $school, ?Carbon $now = null): array
    {
        $s = ParentSms::settings($school);
        if (! $s['weekly_summary']) {
            return ['sent' => 0, 'people' => 0];
        }

        $now ??= now();
        $people = self::recipients($school, (array) $s['summary_roles']);
        if ($people->isEmpty()) {
            return ['sent' => 0, 'people' => 0];
        }

        $figures = self::figures($school);
        $sms = app(SmsService::class);
        $week = $now->format('o-\WW');
        $sent = 0;

        foreach ($people as $person) {
            $key = "weekly_summary:{$school->id}:{$week}:{$person['user']->id}";
            if (\App\Models\SmsLog::where('dedupe_key', $key)->where('status', 'sent')->exists()) {
                continue;
            }
            $bank = $person['user']->fee_bank ?: null;
            $sent += $sms->sendSingle($person['phone'], self::message($figures, $s['language'], $bank, $now), 'weekly_summary', $person['name'], $key)['sent'];
        }

        return ['sent' => $sent, 'people' => $people->count()];
    }
}
