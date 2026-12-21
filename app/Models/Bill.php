<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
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

    /**
     * Active students of the bill's class who don't have it: they joined the
     * class after the bill was made. Only for bills of the current or a later
     * academic year, so an old bill is never given to a class's new students.
     */
    public function lateStudents(): Collection
    {
        $current = AcademicSession::current();
        $session = $this->academicSession;
        if (! $session || ($current && $session->start_date && $current->start_date && $session->start_date->lt($current->start_date))) {
            return collect();
        }

        return Student::where('class_id', $this->class_id)->where('status', 'active')
            ->whereDoesntHave('studentBills', fn ($q) => $q->where('bill_id', $this->id))
            ->orderBy('admission_no')
            ->get();
    }
}
