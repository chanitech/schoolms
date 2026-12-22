<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FirstTermClearance;
use App\Services\FormOneRegistrations;
use Illuminate\Http\Request;

/**
 * Cleared to report: which students have paid the year's first-term fees
 * (and any older debt), class by class (App\Services\FirstTermClearance).
 */
class ClearanceController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:view students');
        $this->middleware('permission:edit students')->only('check');
    }

    public function index(Request $request)
    {
        $school = app('currentSchool');
        $year = FirstTermClearance::year($school);
        $classes = SchoolClass::orderBy('name')->get();
        $classId = $request->integer('class_id') ?: null;
        $show = in_array($request->query('show'), ['cleared', 'not_cleared', 'no_fees'], true) ? $request->query('show') : null;

        $rows = $year ? FirstTermClearance::overview($school, $year, $classId) : collect();
        $byClass = $rows->groupBy(fn ($r) => $r['student']->class_id);
        $summary = $byClass->map(fn ($list, $id) => [
            'class' => $list->first()['student']->class,
            'students' => $list->count(),
            'cleared' => $list->where('status.cleared', true)->count(),
            'no_fees' => $list->where('status.has_fees', false)->count(),
        ])->sortBy(fn ($s) => $s['class']->name ?? '');

        $list = $rows->filter(fn ($r) => match ($show) {
            'cleared' => $r['status']['cleared'],
            'not_cleared' => $r['status']['has_fees'] && ! $r['status']['cleared'],
            'no_fees' => ! $r['status']['has_fees'],
            default => true,
        });

        // What counts: the year's class bills, with the term each one is.
        $bills = $year ? Bill::with('schoolClass', 'academicSession')
            ->whereHas('academicSession', fn ($q) => $q->where('name', 'like', '%'.$year.'%'))
            ->orderBy('class_id')->orderBy('title')->get()
            ->map(fn (Bill $b) => [
                'bill' => $b,
                'term' => $b->term ?? FormOneRegistrations::termFromTitle($b->title, $b->description),
            ]) : collect();

        $registrations = $year ? Student::withoutGlobalScope('admitted')
            ->where('status', Student::STATUS_REGISTERED)->whereNotNull('form_one_reference')
            ->where('registration->intake_year', $year)->count() : 0;

        return view('clearance.index', compact('year', 'classes', 'classId', 'show', 'summary', 'list', 'rows', 'bills', 'registrations'));
    }

    /** Check everyone now, as the nightly check does. */
    public function check()
    {
        $counts = FirstTermClearance::checkSchool(app('currentSchool'));

        $parts = array_filter([
            $counts['admitted'] ? $counts['admitted'].' Form One '.($counts['admitted'] === 1 ? 'student' : 'students').' admitted' : null,
            $counts['cleared'] ? $counts['cleared'].' newly cleared' : null,
            $counts['uncleared'] ? $counts['uncleared'].' no longer cleared (money moved back)' : null,
            $counts['waiting'] ? $counts['waiting'].' paid Form One '.($counts['waiting'] === 1 ? 'registration needs' : 'registrations need').' to be admitted by hand (see Form One registrations)' : null,
        ]);

        return back()->with('success', $parts ? 'Checked: '.implode(', ', $parts).'.' : 'Checked: nothing changed.');
    }
}
