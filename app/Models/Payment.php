<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToSchool;

class Payment extends Model
{
    use BelongsToSchool;

    use HasFactory;

    protected $fillable = [
        'school_id',
        'student_id',
        'student_bill_id',
        'amount',
        'payment_date',
        'payment_method',
        'reference',
        'recorded_by',
        'received_by',
        'note',
        'class_id',
        'verified_by',
        'status',
        'source',      // null: recorded by staff; 'website': recorded by a parent on the school website
        'applied',     // false until a website payment is verified and added to the student's bills
        'payer_name',
        'payer_phone',
        'bank',        // the bank the money went through (App\Support\FeeBanks); its accountant verifies it
        'slip_url',    // the bank slip the parent uploaded on the school website (Form One)
        'external_id', // the website's own payment number (Form One bills moved from the website)
    ];

    // ✅ Cast payment_date to Carbon
    protected $casts = [
        'payment_date' => 'datetime',
        'applied' => 'boolean',
    ];

    // The column is `method`; the forms, controllers and views all say
    // payment_method. Writing that name directly raised "Unknown column".
    protected function paymentMethod(): Attribute
    {
        return Attribute::make(
            get: fn ($value, $attributes) => $attributes['method'] ?? null,
            set: fn ($value) => ['method' => $value],
        );
    }

    public function studentBill()
    {
        return $this->belongsTo(StudentBill::class);
    }

    public function student()
    {
        // Form One registrations have fees and payments before they are admitted.
        return $this->belongsTo(Student::class)->withoutGlobalScope('admitted');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function schoolClass()
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    public function verifiedBy()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
