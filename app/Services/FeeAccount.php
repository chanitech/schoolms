<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentBill;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One student's fees as the school website shows them to parents, and the
 * two money steps that come from outside ShulePRO:
 *
 * - the year-end balance brought forward (a StudentBill with
 *   carried_from_year; a debt is a positive total, a credit a negative one);
 * - payments that parents record on the website (source 'website'). They wait
 *   unapplied until an accountant verifies them on Payments → Review, and are
 *   then spread over the student's open bills, oldest first, one Payment row
 *   per bill as ShulePRO's own payments are.
 */
class FeeAccount
{
    public const SOURCE_WEBSITE = 'website';

    /** Every query here is made without the tenant scope: the API has no logged-in school. */
    private static function bills(Student $student): Collection
    {
        return StudentBill::withoutGlobalScope('school')
            ->with([
                'bill' => fn ($q) => $q->withoutGlobalScope('school'),
                'bill.academicSession' => fn ($q) => $q->withoutGlobalScope('school')->withTrashed(),
            ])
            ->where('student_id', $student->id)
            ->get()
            ->sortBy(fn (StudentBill $b) => [
                $b->carried_from_year ? 0 : 1,
                // The fees before the bus, shop and pocket money; an older year's
                // fees first, and a year's first term before its second, so a
                // credit or a payment pays the first term before the second.
                $b->category ? 1 : 0,
                $b->category ? 0 : self::termOrder($b),
                $b->due_date?->format('Y-m-d') ?? '9999-12-31',
                // Payments go to the fees first, then the bus, then the shop.
                FeeExtras::RANK[$b->category] ?? 0,
                $b->id,
            ])
            ->values();
    }

    /** Year and term of a fee bill (20271 for the first term of 2027, 20272 for its second), for the order above. */
    private static function termOrder(StudentBill $b): int
    {
        $year = ($b->bill ? FeePlans::yearOf($b->bill) : null) ?? ($b->due_date ? (int) $b->due_date->format('Y') : 9999);

        return $year * 10 + ($b->bill && FeePlans::isSecondTerm($b->bill) ? 2 : 1);
    }

    public static function label(StudentBill $bill): string
    {
        return $bill->bill->title ?? $bill->notes ?? 'Bill';
    }

    /** What the website needs: the student, each bill, the payments and the totals. */
    public static function summary(Student $student): array
    {
        $student->loadMissing(['class' => fn ($q) => $q->withoutGlobalScope('school')]);
        $bills = self::bills($student);

        $payments = Payment::withoutGlobalScope('school')
            ->where('student_id', $student->id)
            ->orderByDesc('payment_date')->orderByDesc('id')
            ->get();

        $awaiting = $payments->where('source', self::SOURCE_WEBSITE)
            ->where('applied', false)->where('status', 'pending')->sum('amount');

        return [
            'student' => [
                'admission_no' => $student->admission_no,
                'name' => trim(implode(' ', array_filter([$student->first_name, $student->middle_name, $student->last_name]))),
                'class' => $student->class->name ?? null,
                'account_code' => $student->account_code,
            ],
            'bills' => $bills->map(fn (StudentBill $b) => [
                'id' => $b->id,
                'title' => self::label($b),
                'carried_from_year' => $b->carried_from_year,
                // The class bill's academic year (its session's name), so the
                // website can tell this year's fees from older bills.
                'academic_year' => $b->bill?->academicSession?->name ?? (isset($b->details['year']) ? (string) $b->details['year'] : null),
                // null for fees; 'bus' or 'shop' with the route or the items.
                'category' => $b->category,
                'details' => $b->category ? $b->details : null,
                'total' => (float) $b->total_amount,
                'paid' => (float) $b->amount_paid,
                'balance' => (float) $b->balance,
                'status' => $b->status,
                'due_date' => $b->due_date?->format('Y-m-d'),
            ])->all(),
            'payments' => $payments->map(fn (Payment $p) => [
                'id' => $p->id,
                'date' => $p->payment_date?->format('Y-m-d'),
                'amount' => (float) $p->amount,
                'method' => $p->payment_method,
                'reference' => $p->reference,
                'source' => $p->source,
                // For parents: counted (verified or recorded by staff), waiting, or not accepted.
                'state' => match (true) {
                    $p->source === self::SOURCE_WEBSITE && $p->status === 'flagged' && ! $p->applied => 'not_accepted',
                    $p->source === self::SOURCE_WEBSITE && ! $p->applied => 'waiting',
                    default => 'counted',
                },
            ])->all(),
            // Cleared to report: the year's first-term fees and older debt paid (FirstTermClearance).
            'clearance' => FirstTermClearance::status($student, FirstTermClearance::yearFor($student), $bills) + [
                'cleared_at' => $student->cleared_at?->toIso8601String(),
            ],
            'totals' => [
                'billed' => (float) $bills->sum('total_amount'),
                'paid' => (float) $bills->sum('amount_paid'),
                'balance' => (float) $bills->sum('balance'),
                'awaiting_verification' => (float) $awaiting,
            ],
        ];
    }

    /**
     * Create or update the year-end balance brought forward for one student.
     * Payments already applied to the row are kept; its total is replaced.
     * A zero balance makes no row (and zeroes an existing one).
     */
    public static function setBroughtForward(Student $student, int $year, float $balance): ?StudentBill
    {
        $row = StudentBill::withoutGlobalScope('school')
            ->where('student_id', $student->id)
            ->where('carried_from_year', $year)
            ->first();

        if (! $row && abs($balance) < 0.005) {
            return null;
        }

        $row ??= new StudentBill([
            'school_id' => $student->school_id,
            'student_id' => $student->id,
            'bill_id' => null,
            'carried_from_year' => $year,
            'amount_paid' => 0,
        ]);

        $row->school_id = $student->school_id;
        $row->total_amount = round($balance, 2);
        $row->notes = $balance < 0
            ? "Credit brought forward from {$year} (paid in advance)"
            : "Balance brought forward from {$year}";

        self::refresh($row);

        return $row;
    }

    /**
     * StudentBill::updateBalanceAndStatus() calls a credit row (negative total,
     * nothing paid) "unpaid". A credit row stays "overpaid" while some of the
     * credit is left and is "paid" once it has all been used (see useCredit).
     */
    public static function refresh(StudentBill $row): void
    {
        if ((float) $row->total_amount < 0) {
            $row->balance = round((float) $row->total_amount - (float) $row->amount_paid, 2);
            $row->status = $row->balance < 0 ? 'overpaid' : 'paid';
            $row->save();

            return;
        }

        $row->updateBalanceAndStatus();
    }

    /**
     * Uses the student's credit (a credit brought forward, or money paid on a
     * bill beyond what it asked) to pay their open bills, oldest first. The
     * money was received already, so no payment is recorded: the open bill
     * counts it as paid and the credit as used (its paid amount goes down by
     * the same sum). The student's total balance does not change.
     *
     * @return float the amount of credit used
     */
    public static function useCredit(Student $student): float
    {
        return DB::transaction(function () use ($student) {
            $bills = self::bills($student);
            $credits = $bills->filter(fn (StudentBill $b) => (float) $b->balance < 0)->values();
            $open = $bills->filter(fn (StudentBill $b) => (float) $b->balance > 0)->values();
            $used = 0.0;

            foreach ($open as $bill) {
                $fromCredit = 0.0;
                foreach ($credits as $credit) {
                    $available = round(-(float) $credit->balance, 2);
                    $owing = round((float) $bill->balance - $fromCredit, 2);
                    if ($available <= 0 || $owing <= 0) {
                        continue;
                    }
                    $part = min($available, $owing);

                    $credit->amount_paid = round((float) $credit->amount_paid - $part, 2);
                    self::refresh($credit);
                    $fromCredit = round($fromCredit + $part, 2);
                }

                if ($fromCredit > 0) {
                    $bill->amount_paid = round((float) $bill->amount_paid + $fromCredit, 2);
                    if ($bill->bill_id) {
                        $bill->notes = trim(($bill->notes ? $bill->notes.' ' : '').'TZS '.number_format($fromCredit).' paid from credit.');
                    }
                    self::refresh($bill);
                    $used += $fromCredit;
                }
            }

            return round($used, 2);
        });
    }

    /**
     * Give back credit that paid a bill now taken off the account (a
     * second term the parent left off): it returns to the rows it came
     * from (the credit brought forward, or a bill paid beyond what it
     * asked), so useCredit() can use it again. Whatever finds no such row
     * becomes a "Paid in advance" row, so the total balance stays right.
     */
    public static function returnCredit(Student $student, float $amount): void
    {
        $left = round($amount, 2);
        if ($left <= 0) {
            return;
        }

        $sources = self::bills($student)->sortBy(fn (StudentBill $b) => [$b->carried_from_year ? 0 : 1, -$b->id]);
        foreach ($sources as $row) {
            // Money received on the row that it no longer counts as paid: lent to other bills.
            $received = (float) Payment::withoutGlobalScope('school')->where('student_bill_id', $row->id)
                ->where(fn ($q) => $q->where('source', '!=', self::SOURCE_WEBSITE)->orWhereNull('source')->orWhere('applied', true))
                ->sum('amount');
            $lent = round($received - (float) $row->amount_paid, 2);
            if ($lent <= 0) {
                continue;
            }
            $part = min($lent, $left);
            $row->amount_paid = round((float) $row->amount_paid + $part, 2);
            self::refresh($row);
            $left = round($left - $part, 2);
            if ($left <= 0) {
                return;
            }
        }

        $row = StudentBill::withoutGlobalScope('school')->create([
            'school_id' => $student->school_id,
            'student_id' => $student->id,
            'bill_id' => null,
            'total_amount' => 0,
            'amount_paid' => $left,
            'balance' => -$left,
            'status' => 'paid',
            'notes' => 'Paid in advance',
        ]);
        self::refresh($row);
    }

    /**
     * Add a verified website payment to the student's bills. It pays the
     * oldest open bills first (the debt brought forward, then by due date);
     * when it covers more than one bill, the extra parts become their own
     * verified Payment rows with the same reference. Money left over after
     * every bill is paid stays on the last bill as an overpayment, so the
     * student's total balance is always right.
     *
     * @return Collection<int, Payment> the payment rows that now hold the money
     */
    public static function applyWebsitePayment(Payment $payment, ?int $verifiedBy): Collection
    {
        return DB::transaction(function () use ($payment, $verifiedBy) {
            $payment = Payment::withoutGlobalScope('school')->lockForUpdate()->findOrFail($payment->id);
            if ($payment->applied) {
                return collect([$payment]);
            }

            $student = Student::withoutGlobalScopes(['school', 'admitted'])->findOrFail($payment->student_id);
            $bills = self::bills($student);
            $open = $bills->filter(fn (StudentBill $b) => (float) $b->balance > 0)->values();
            if ($open->isEmpty()) {
                // Nothing owed yet (for example the new year's bills are not made):
                // keep it as credit on the newest bill, or on a new "paid in
                // advance" row when the student has no bill at all.
                $open = collect([$bills->last() ?? StudentBill::create([
                    'school_id' => $student->school_id,
                    'student_id' => $student->id,
                    'bill_id' => null,
                    'total_amount' => 0,
                    'amount_paid' => 0,
                    'balance' => 0,
                    'status' => 'paid',
                    'notes' => 'Paid in advance',
                ])]);
            }

            $left = round((float) $payment->amount, 2);
            $rows = collect();

            foreach ($open as $i => $bill) {
                if ($left <= 0) {
                    break;
                }
                $isLast = $i === $open->count() - 1;
                $part = $isLast ? $left : min($left, round((float) $bill->balance, 2));
                if ($part <= 0) {
                    continue;
                }

                $row = $rows->isEmpty() ? $payment : $payment->replicate(['id']);
                $row->forceFill([
                    'student_bill_id' => $bill->id,
                    'class_id' => $payment->class_id ?? $bill->bill->class_id ?? $student->class_id,
                    'amount' => $part,
                    'status' => 'verified',
                    'verified_by' => $verifiedBy,
                    'applied' => true,
                ]);
                if ($rows->isNotEmpty()) {
                    $row->note = trim(($payment->note ? $payment->note.' ' : '')."(Part of website payment #{$payment->id})");
                }
                $row->save();
                $rows->push($row);

                $bill->amount_paid = (float) $bill->amount_paid + $part;
                self::refresh($bill);
                $left = round($left - $part, 2);
            }

            return $rows;
        });
    }

    /** The website payment a row belongs to: itself, or the one named in "(Part of website payment #N)". */
    public static function originId(Payment $payment): int
    {
        return preg_match('/\(Part of website payment #(\d+)\)/', (string) $payment->note, $m) ? (int) $m[1] : $payment->id;
    }

    /**
     * Undo applyWebsitePayment(): take the money off every bill it was put on,
     * join the parts back into the original payment and make it pending
     * again, so an accountant can verify it against the bills as they are now.
     */
    public static function unapplyWebsitePayment(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment) {
            $originId = self::originId($payment);
            $rows = Payment::withoutGlobalScope('school')
                ->where('source', self::SOURCE_WEBSITE)
                ->where(fn ($q) => $q->where('id', $originId)->orWhere('note', 'like', "%(Part of website payment #{$originId})"))
                ->lockForUpdate()
                ->get();
            $origin = $rows->firstWhere('id', $originId);
            if (! $origin) {
                return $payment;
            }

            foreach ($rows->where('applied', true) as $row) {
                $bill = $row->student_bill_id
                    ? StudentBill::withoutGlobalScope('school')->lockForUpdate()->find($row->student_bill_id)
                    : null;
                if ($bill) {
                    $bill->amount_paid = (float) $bill->amount_paid - (float) $row->amount;
                    self::refresh($bill);
                }
            }

            $origin->forceFill([
                'amount' => round((float) $rows->sum('amount'), 2),
                'student_bill_id' => null,
                'applied' => false,
                'status' => 'pending',
                'verified_by' => null,
            ])->save();
            Payment::withoutGlobalScope('school')->whereIn('id', $rows->pluck('id')->reject(fn ($id) => $id === $originId))->delete();

            return $origin;
        });
    }
}
