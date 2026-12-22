<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToSchool;

class StudentBill extends Model
{
    use BelongsToSchool;

    use HasFactory;

    protected $fillable = [
        'school_id',
        'student_id',
        'bill_id',
        'total_amount', // total bill amount
        'amount_paid',  // amount already paid
        'balance',      // remaining balance
        'status',       // 'unpaid', 'partial', 'paid', 'overpaid'
        'due_date',
        'notes',
        'carried_from_year', // year-end balance brought forward (see FeeAccount)
        'category',     // null (fees), 'bus', 'shop' or 'pocket' (see FeeExtras)
        'details',      // a bus or shop bill's route or items
    ];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'amount_paid'  => 'decimal:2',
        'balance'      => 'decimal:2',
        'due_date'     => 'date',
        'details'      => 'array',
    ];

    protected static function booted(): void
    {
        // Money put on a pocket money bill goes to the cashier
        // (Fees & Payments → Parents' Pocket Money), whichever way it came.
        static::saved(function (self $bill) {
            if ($bill->category === \App\Services\FeeExtras::POCKET && $bill->wasChanged('amount_paid')) {
                \App\Services\PocketMoney::billPaid($bill, (float) $bill->getOriginal('amount_paid'), (float) $bill->amount_paid);
            }
            // Paying the first term clears the student to report (a Form One registration is admitted).
            if ($bill->wasRecentlyCreated || $bill->wasChanged(['balance', 'total_amount', 'amount_paid'])) {
                \App\Services\FirstTermClearance::queue($bill->student_id);
            }
        });
        static::deleted(fn (self $bill) => \App\Services\FirstTermClearance::queue($bill->student_id));
    }

    // Relationships
    public function bill()
    {
        return $this->belongsTo(Bill::class);
    }

    public function student()
    {
        // Form One registrations have fees and payments before they are admitted.
        return $this->belongsTo(Student::class)->withoutGlobalScope('admitted');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Update balance and status whenever amount_paid changes
     */
    public function updateBalanceAndStatus()
    {
        $this->balance = $this->total_amount - $this->amount_paid;

        if ($this->amount_paid == 0) {
            $this->status = 'unpaid';
        } elseif ($this->amount_paid < $this->total_amount) {
            $this->status = 'partial';
        } elseif ($this->amount_paid == $this->total_amount) {
            $this->status = 'paid';
        } else { // overpaid
            $this->status = 'overpaid';
        }

        $this->save();
    }
}
