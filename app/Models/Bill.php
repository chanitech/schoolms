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
        'for_new_students', // Form One fees for an intake year (App\Services\FormOneRegistrations)
        'term',             // 1 or 2 for Form One fees: parents may pay the first term only
    ];

    // Automatically cast attributes
    protected $casts = [
        'amount' => 'decimal:2',
        'due_date' => 'date',          // Carbon instance
        'for_new_students' => 'boolean',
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
        // Form One fees go to the intake year's registrations, never to the
        // students who are in the Form One class now.
        if ($this->for_new_students) {
            return \App\Services\FormOneRegistrations::lateStudents($this);
        }

        $current = AcademicSession::current();
        $session = $this->academicSession;
        if (! $session || ($current && $session->start_date && $current->start_date && $session->start_date->lt($current->start_date))) {
            return collect();
        }

        // Parents who chose the first term only get a second-term bill when they choose the whole year.
        return \App\Services\FeePlans::withoutSecondTerm($this, Student::where('class_id', $this->class_id)->where('status', 'active')
            ->whereDoesntHave('studentBills', fn ($q) => $q->where('bill_id', $this->id))
            ->orderBy('admission_no')
            ->get());
    }
}
