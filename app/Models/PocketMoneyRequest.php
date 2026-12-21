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

    protected $fillable = [
        'school_id', 'student_id', 'form_one_reference', 'student_name',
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
        return $this->belongsTo(Student::class)->withoutGlobalScope('school');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function transaction()
    {
        return $this->belongsTo(PocketTransaction::class, 'pocket_transaction_id')->withoutGlobalScope('school');
    }

    /** "NMB Bank" or "Cash to the cashier". */
    public function methodName(): string
    {
        return $this->method === self::CASH
            ? 'Cash to the cashier'
            : (\App\Support\FeeBanks::name($this->method) ?? $this->method);
    }
}
