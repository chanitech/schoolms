<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * Pocket money a parent told the school about on the school website, waiting
 * for the cashier (App\Services\PocketMoney).
 */
class PocketMoneyRequest extends Model
{
    use BelongsToSchool;

    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const CASH = 'cash';
    /** Paid together with the fees: on the student's account, or with the Form One bill on the website. */
    public const BILL = 'bill';

    protected $fillable = [
        'school_id', 'student_id', 'student_bill_id', 'form_one_reference', 'student_name',
        'amount', 'method', 'reference', 'paid_on', 'payer_name', 'payer_phone', 'note',
        'status', 'source', 'amount_received', 'reviewed_by', 'reviewed_at', 'review_note',
        'pocket_transaction_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'amount_received' => 'decimal:2',
        'paid_on' => 'date',
        'reviewed_at' => 'datetime',
    ];

    public function student()
    {
        // Form One registrations have fees and payments before they are admitted.
        return $this->belongsTo(Student::class)->withoutGlobalScopes(['school', 'admitted']);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function transaction()
    {
        return $this->belongsTo(PocketTransaction::class, 'pocket_transaction_id')->withoutGlobalScope('school');
    }

    public function studentBill()
    {
        return $this->belongsTo(StudentBill::class)->withoutGlobalScope('school');
    }

    /** "NMB Bank", "Cash to the cashier" or "Paid with the fees". */
    public function methodName(): string
    {
        return match ($this->method) {
            self::CASH => 'Cash to the cashier',
            self::BILL => $this->form_one_reference ? 'Paid with the Form One bill' : 'Paid with the fees',
            default => \App\Support\FeeBanks::name($this->method) ?? $this->method,
        };
    }
}
