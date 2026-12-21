<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToSchool;

class Bill extends Model
{
    use BelongsToSchool;

    protected $fillable = [
        'school_id',
        'title',
        'description',
        'amount',
        'due_date',
        'class_id',
        'academic_session_id',
    ];

    // Automatically cast attributes
    protected $casts = [
        'amount' => 'decimal:2',
        'due_date' => 'date',          // Carbon instance
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    // Relationships
    public function schoolClass()
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /** The academic year the bill is for. */
    public function academicSession()
    {
        return $this->belongsTo(AcademicSession::class);
    }

    public function studentBills()
    {
        return $this->hasMany(StudentBill::class);
    }
}
