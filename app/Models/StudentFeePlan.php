<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** First term only or the whole year, chosen by a continuing student's parent (App\Services\FeePlans). */
class StudentFeePlan extends Model
{
    use BelongsToSchool;

    protected $fillable = ['school_id', 'student_id', 'year', 'plan'];

    protected $casts = ['year' => 'integer'];
}
