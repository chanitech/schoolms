<?php

namespace App\Services;

use App\Models\PocketMoneyRequest;
use App\Models\PocketTransaction;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Support\FeeBanks;
use Illuminate\Support\Facades\DB;

/**
 * A student's pocket money: the deposits and issues the cashier records
 * (pocket_transactions, each row carrying the balance after it) and the
 * deposits parents tell the school about on the school website
 * (pocket_money_requests), which count only once the cashier approves them.
 */
class PocketMoney
{
    /** Notices a parent may have waiting at once, per student or Form One bill. */
    public const MAX_PENDING = 5;

    public static function methods(): array
    {
        return array_merge(FeeBanks::codes(), [PocketMoneyRequest::CASH]);
    }

    public static function balance(int $studentId): float
    {
        return (float) (PocketTransaction::withoutGlobalScope('school')
            ->where('student_id', $studentId)
            ->orderByDesc('id')
            ->value('balance_after') ?? 0);
    }

    /** What the website shows a parent: the balance, recent deposits and issues, and their notices. */
    public static function summary(Student $student): array
    {
        $requests = PocketMoneyRequest::withoutGlobalScope('school')
            ->where('student_id', $student->id)
            ->latest('id')->limit(10)->get();

        return [
            'balance' => self::balance($student->id),
            'movements' => self::movements($student->id),
            'requests' => $requests->map(fn ($r) => self::requestRow($r))->values()->all(),
            // Pocket money can be put on the student's account (the bus and shop answer takes uses_pocket).
            'on_account' => true,
        ];
    }

    /** A Form One bill's notices and, once the cashier linked the student, the student's pocket money. */
    /** Off while Form One bills are moved from the website: their pocket money was already sent to the cashier there. */
    public static bool $billNotices = true;

    public static function formOneSummary(School $school, string $reference): array
    {
        $requests = PocketMoneyRequest::withoutGlobalScope('school')
            ->where('school_id', $school->id)
            ->where('form_one_reference', $reference)
            ->latest('id')->limit(20)->get();
        $studentId = FormOneRegistrations::find($school, $reference)?->id
            ?? $requests->whereNotNull('student_id')->first()?->student_id;

        return [
            'linked' => (bool) $studentId,
            'balance' => $studentId ? self::balance($studentId) : null,
            'movements' => $studentId ? self::movements($studentId) : [],
            'requests' => $requests->map(fn ($r) => self::requestRow($r))->values()->all(),
        ];
    }

    private static function movements(int $studentId): array
    {
        return PocketTransaction::withoutGlobalScope('school')
            ->where('student_id', $studentId)
            ->orderByDesc('id')->limit(10)->get()
            ->map(fn ($t) => [
                'date' => $t->created_at?->toDateString(),
                'type' => $t->type,                       // deposit or withdrawal (given to the student)
                'amount' => (float) $t->amount,
                'balance_after' => (float) $t->balance_after,
            ])->values()->all();
    }

    private static function requestRow(PocketMoneyRequest $r): array
    {
        return [
            'id' => $r->id,
            'sent_on' => $r->created_at?->toDateString(),
            'amount' => (float) $r->amount,
            'amount_received' => $r->amount_received !== null ? (float) $r->amount_received : null,
            'method' => $r->method,
            'reference' => $r->reference,
            'paid_on' => $r->paid_on?->toDateString(),
            'status' => $r->status,
            'review_note' => $r->status === PocketMoneyRequest::REJECTED ? $r->review_note : null,
        ];
    }

    /**
     * Money came onto (or went off) a pocket money bill on the student's
     * account: a fees payment the accountant verified, an office payment, or
     * credit. What came on waits for the cashier like a parent's notice;
     * what went off (a payment undone) cancels notices still waiting.
     */
    public static function billPaid(StudentBill $bill, float $before, float $after): void
    {
        if (! self::$billNotices) {
            return;
        }
        $change = round($after - $before, 2);
        if ($change > 0) {
            PocketMoneyRequest::withoutGlobalScope('school')->create([
                'school_id' => $bill->school_id,
                'student_id' => $bill->student_id,
                'student_bill_id' => $bill->id,
                'student_name' => Student::withoutGlobalScopes(['school', 'admitted'])->find($bill->student_id)?->full_name,
                'amount' => $change,
                'method' => PocketMoneyRequest::BILL,
                'reference' => $bill->notes,
                'paid_on' => now()->toDateString(),
                'status' => PocketMoneyRequest::PENDING,
                'source' => 'bill',
                'note' => 'Paid on the student\'s account together with the fees.',
            ]);

            return;
        }
        if ($change < 0) {
            $left = -$change;
            $waiting = PocketMoneyRequest::withoutGlobalScope('school')
                ->where('student_bill_id', $bill->id)
                ->where('status', PocketMoneyRequest::PENDING)
                ->orderByDesc('id')->get();
            foreach ($waiting as $notice) {
                if ($left <= 0) break;
                $notice->update([
                    'status' => PocketMoneyRequest::REJECTED,
                    'review_note' => 'The payment on the account was undone.',
                    'reviewed_at' => now(),
                ]);
                $left -= (float) $notice->amount;
            }
            if ($left > 0.009) {
                \Illuminate\Support\Facades\Log::warning('Pocket money bill lost money already approved by the cashier', ['student_bill_id' => $bill->id, 'amount' => $left]);
            }
        }
    }

    /** True when a bank reference was already sent (and not rejected) for this school. */
    public static function duplicate(int $schoolId, string $method, ?string $reference): bool
    {
        if ($method === PocketMoneyRequest::CASH || trim((string) $reference) === '') {
            return false;
        }

        return PocketMoneyRequest::withoutGlobalScope('school')
            ->where('school_id', $schoolId)
            ->where('method', $method)
            ->whereRaw('LOWER(reference) = ?', [mb_strtolower(trim($reference))])
            ->where('status', '!=', PocketMoneyRequest::REJECTED)
            ->exists();
    }

    /**
     * The cashier approves a notice: the amount she received becomes a
     * deposit on the student's pocket money. Returns null when it was
     * already handled (two cashiers at once).
     */
    public static function approve(PocketMoneyRequest $request, Student $student, float $amount, User $by): ?PocketTransaction
    {
        return DB::transaction(function () use ($request, $student, $amount, $by) {
            $fresh = PocketMoneyRequest::withoutGlobalScope('school')->lockForUpdate()->find($request->id);
            if (! $fresh || $fresh->status !== PocketMoneyRequest::PENDING) {
                return null;
            }
            // One deposit at a time per student keeps balance_after right.
            Student::withoutGlobalScopes(['school', 'admitted'])->whereKey($student->id)->lockForUpdate()->first();

            $balance = self::balance($student->id) + $amount;
            $what = $fresh->method === PocketMoneyRequest::CASH
                ? 'cash'
                : (FeeBanks::name($fresh->method) ?? $fresh->method) . ($fresh->reference ? ' ref ' . $fresh->reference : '');

            $transaction = PocketTransaction::create([
                'school_id' => $fresh->school_id ?? $student->school_id,
                'student_id' => $student->id,
                'type' => 'deposit',
                'amount' => round($amount, 2),
                'balance_after' => round($balance, 2),
                'performed_by' => $by->id,
                'note' => "From the parent (school website, #{$fresh->id}): {$what}",
            ]);

            $fresh->update([
                'student_id' => $student->id,
                'status' => PocketMoneyRequest::APPROVED,
                'amount_received' => round($amount, 2),
                'reviewed_by' => $by->id,
                'reviewed_at' => now(),
                'pocket_transaction_id' => $transaction->id,
            ]);

            return $transaction;
        });
    }

    public static function reject(PocketMoneyRequest $request, ?string $reason, User $by): bool
    {
        return (bool) PocketMoneyRequest::withoutGlobalScope('school')
            ->whereKey($request->id)
            ->where('status', PocketMoneyRequest::PENDING)
            ->update([
                'status' => PocketMoneyRequest::REJECTED,
                'review_note' => $reason ? mb_substr(trim($reason), 0, 300) : null,
                'reviewed_by' => $by->id,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
