<?php

namespace App\Http\Controllers;

use App\Models\Guardian;
use App\Models\Notice;
use App\Models\Student;
use App\Models\User;
use App\Models\Exam;
use App\Models\Grade;
use App\Models\Subject;
use App\Models\Mark;
use App\Models\StudentResult;
use App\Models\Department;
use App\Models\AcademicSession;
use App\Services\StudentResultService;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use App\Models\Payment;
use App\Models\SchoolInfo;


class GuardianController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:view guardians')->only(['index', 'show']);
        $this->middleware('permission:create guardians')->only(['create', 'store']);
        $this->middleware('permission:edit guardians')->only(['edit', 'update', 'resetPassword']);
        $this->middleware('permission:delete guardians')->only(['destroy']);
    }

    // ────────────────────────────
    //  ADMIN CRUD METHODS
    // ────────────────────────────

    /**
     * Guardian records, with a search by the guardian's name, phone (in any
     * form: 0754..., +255 754..., 754 123 456), email or national ID, or by
     * a child's name or admission number.
     */
    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));

        $guardians = Guardian::with('user', 'students')
            ->when($search !== '', fn ($query) => $this->search($query, $search))
            ->orderBy('first_name')->orderBy('last_name')
            ->paginate(10)
            ->withQueryString();

        return view('guardians.index', compact('guardians', 'search'));
    }

    private function search($query, string $search): void
    {
        $like = '%'.$search.'%';
        // Phones are kept as 0754..., sometimes with spaces or +255: compare
        // digits only, and the last 9 digits of a whole number.
        $digits = preg_replace('/\D+/', '', $search);
        $digits = strlen($digits) >= 9 ? substr($digits, -9) : $digits;

        $query->where(function ($q) use ($like, $digits) {
            $q->where('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)
                ->orWhereRaw("CONCAT(first_name, ' ', last_name) like ?", [$like])
                ->orWhere('email', 'like', $like)
                ->orWhere('national_id', 'like', $like)
                ->orWhereHas('students', fn ($s) => $s->withoutGlobalScope('admitted')->where(fn ($s) => $s
                    ->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhereRaw("CONCAT(first_name, ' ', last_name) like ?", [$like])
                    ->orWhere('admission_no', 'like', $like)));

            if (strlen($digits) >= 3) {
                $q->orWhereRaw("REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', '') like ?", ['%'.$digits.'%']);
            }
        });
    }

    public function create()
    {
        // Students without a guardian (or all active – you decide)
        $unlinkedStudents = Student::whereNull('guardian_id')->get();
        return view('guardians.create', compact('unlinkedStudents'));
    }

    public function store(Request $request)
    {
        $schoolId = app()->bound('currentSchool') ? app('currentSchool')->id : null;
        $this->normalPhone($request);

        $request->validate([
            'first_name'          => 'required|string|max:100',
            'last_name'           => 'required|string|max:100',
            'gender'              => 'nullable|in:male,female',
            'relation_to_student' => 'required|string|max:50',
            'phone'               => ['required', 'string', 'max:20', Rule::unique('guardians', 'phone')->where('school_id', $schoolId), $this->numberNotTaken(null)],
            'email'               => ['nullable', 'email', 'max:255', Rule::unique('users', 'email'), Rule::unique('guardians', 'email')->where('school_id', $schoolId)],
            'address'             => 'nullable|string|max:255',
            'occupation'          => 'nullable|string|max:100',
            'national_id'         => ['nullable', 'string', 'max:50', Rule::unique('guardians', 'national_id')->where('school_id', $schoolId)],
            'student_ids'         => 'nullable|array',
            'student_ids.*'       => 'exists:students,id',
        ]);

        // 1. Create user account — default password is the guardian's own
        // phone number (matches the existing convention used by the
        // guardian self-registration API), so it's something they already
        // know rather than a separate secret to hand over.
        $user = User::create([
            'first_name' => $request->first_name,
            'last_name'  => $request->last_name,
            'name'       => $request->first_name . ' ' . $request->last_name,
            // Parents sign in with their phone number; without an email the
            // account gets the same placeholder the website registration uses.
            'email'      => $request->email ?: $this->placeholderEmail($request->phone),
            'phone'      => $request->phone,
            'password'   => Hash::make($request->phone),
        ]);
        $user->assignRole('guardian');

        // 2. Create guardian record
        $guardian = Guardian::create([
            'first_name'          => $request->first_name,
            'last_name'           => $request->last_name,
            'gender'              => $request->gender,
            'relation_to_student' => $request->relation_to_student,
            'phone'               => $request->phone,
            'email'               => $request->email ?: null,
            'address'             => $request->address,
            'occupation'          => $request->occupation,
            'national_id'         => $request->national_id,
            'user_id'             => $user->id,
        ]);

        // 3. Link children
        if ($request->has('student_ids')) {
            Student::whereIn('id', $request->student_ids)
                ->update(['guardian_id' => $guardian->id]);
        }

        return redirect()->route('guardians.index')
            ->with('success', 'Guardian created successfully.')
            ->with('new_staff_credentials', [
                'name'        => $user->name,
                'email'       => $user->email,
                'phone'       => $user->phone,
                'password'    => $user->phone,
                'password_note' => 'their phone number',
                'school_code' => app()->bound('currentSchool') ? app('currentSchool')->slug : null,
            ]);
    }

    public function show(Guardian $guardian)
    {
        $guardian->load('students', 'user');
        return view('guardians.show', compact('guardian'));
    }

    public function edit(Guardian $guardian)
    {
        $guardian->load('students');
        // Get currently linked students IDs
        $linkedIds = $guardian->students->pluck('id')->toArray();

        // All students, but you could also filter out students who already have a different guardian
        $allStudents = Student::where(function ($q) use ($linkedIds) {
            $q->whereNull('guardian_id')
              ->orWhereIn('id', $linkedIds);
        })->get();

        return view('guardians.edit', compact('guardian', 'allStudents', 'linkedIds'));
    }

    public function update(Request $request, Guardian $guardian)
    {
        $schoolId = app()->bound('currentSchool') ? app('currentSchool')->id : null;
        $this->normalPhone($request, $guardian);

        $request->validate([
            'first_name'          => 'required|string|max:100',
            'last_name'           => 'required|string|max:100',
            'gender'              => 'nullable|in:male,female',
            'relation_to_student' => 'required|string|max:50',
            'phone'               => ['required', 'string', 'max:20', Rule::unique('guardians', 'phone')->ignore($guardian->id)->where('school_id', $schoolId), $this->numberNotTaken($guardian)],
            'email'               => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($guardian->user_id), Rule::unique('guardians', 'email')->ignore($guardian->id)->where('school_id', $schoolId)],
            'address'             => 'nullable|string|max:255',
            'occupation'          => 'nullable|string|max:100',
            'national_id'         => ['nullable', 'string', 'max:50', Rule::unique('guardians', 'national_id')->ignore($guardian->id)->where('school_id', $schoolId)],
            'student_ids'         => 'nullable|array',
            'student_ids.*'       => 'exists:students,id',
        ]);

        // Update user
        if ($guardian->user) {
            $guardian->user->update([
                'first_name' => $request->first_name,
                'last_name'  => $request->last_name,
                'name'       => $request->first_name . ' ' . $request->last_name,
                // A login needs an email: keep the current one when the field is left empty.
                'email'      => $request->email ?: $guardian->user->email,
                'phone'      => $request->phone,
            ]);
        }

        // Update guardian
        $guardian->update(array_merge($request->only([
            'first_name', 'last_name', 'gender', 'relation_to_student',
            'phone', 'address', 'occupation', 'national_id'
        ]), ['email' => $request->email ?: null]));

        // Sync children: unlink all, then re-link selected
        Student::where('guardian_id', $guardian->id)->update(['guardian_id' => null]);
        if ($request->has('student_ids')) {
            Student::whereIn('id', $request->student_ids)->update(['guardian_id' => $guardian->id]);
        }

        return redirect()->route('guardians.index')->with('success', 'Guardian updated successfully.');
    }

    /**
     * Staff set a parent's password back to their phone number, for a parent
     * who forgot it (there is no email reset for parents). The parent then
     * chooses a new one when they sign in.
     */
    public function resetPassword(Guardian $guardian)
    {
        $user = $guardian->user;
        if (! $user) {
            return back()->with('error', 'This guardian has no parent login yet. The parent registers on the school website with this phone number.');
        }

        $phone = PhoneNumber::local($guardian->phone) ?? $guardian->phone;
        $user->forceFill(['phone' => $phone, 'password' => Hash::make($phone)])->save();

        return back()->with('success', "The password is now the phone number {$phone}. The parent signs in with it and then chooses a new password.");
    }

    /** Phone numbers are saved in the school's normal form, 0713000000. */
    private function normalPhone(Request $request, ?Guardian $guardian = null): void
    {
        if (! $request->filled('phone')) {
            return;
        }
        $phone = PhoneNumber::local($request->input('phone')) ?? trim($request->input('phone'));

        // An older duplicate whose number another guardian already has in the
        // normal form keeps its own way of writing it, so it can still be renamed.
        if ($guardian && PhoneNumber::key($phone) === PhoneNumber::key($guardian->phone)
            && Guardian::query()->whereKeyNot($guardian->id)->where('phone', $phone)->exists()) {
            $phone = $guardian->phone;
        }

        $request->merge(['phone' => $phone]);
    }

    /**
     * One guardian per number: 0754…, 255754… and +255 754… are the same
     * number (last nine digits). On edit the check runs only when the number
     * changes, so a name can still be corrected on an older duplicate.
     */
    private function numberNotTaken(?Guardian $guardian): \Closure
    {
        return function (string $attribute, $value, \Closure $fail) use ($guardian) {
            $key = Student::phoneKey($value);
            if ($key === null || ($guardian && Student::phoneKey($guardian->phone) === $key)) {
                return;
            }
            $other = Guardian::query()
                ->when($guardian, fn ($q) => $q->whereKeyNot($guardian->id))
                ->get(['id', 'first_name', 'last_name', 'phone'])
                ->first(fn (Guardian $g) => Student::phoneKey($g->phone) === $key);
            if ($other) {
                $fail("Guardian {$other->first_name} {$other->last_name} already has this number ({$other->phone}). Link the students to that guardian instead.");
            }
        };
    }

    /** The placeholder email the website registration also uses, made unique. */
    private function placeholderEmail(string $phone): string
    {
        $slug = app()->bound('currentSchool') ? app('currentSchool')->slug : 'school';
        $digits = preg_replace('/\D+/', '', $phone);
        $email = "guardian.{$digits}@parents.{$slug}.local";
        for ($i = 2; User::withoutGlobalScopes()->where('email', $email)->exists(); $i++) {
            $email = "guardian.{$digits}.{$i}@parents.{$slug}.local";
        }

        return $email;
    }

    public function destroy(Guardian $guardian)
    {
        // Unlink children before deleting
        Student::where('guardian_id', $guardian->id)->update(['guardian_id' => null]);

        // Delete associated user
        if ($guardian->user) {
            $guardian->user->delete();
        }

        $guardian->delete();

        return redirect()->route('guardians.index')->with('success', 'Guardian deleted successfully.');
    }

    // ────────────────────────────
    //  GUARDIAN PORTAL METHODS
    // ────────────────────────────

    /**
     * Dashboard – list of the guardian’s children.
     */
   /**
 * Dashboard – list of the guardian’s children with financial summaries.
 */
public function dashboard()
{
    $user = Auth::user();
    $guardian = Guardian::where('user_id', $user->id)->first();

    if (!$guardian) {
        abort(404, 'Guardian profile not found.');
    }

    $schoolInfo = SchoolInfo::first();
    $lockEnabled = $schoolInfo->lock_results_for_guardians ?? true;
    $onlyOverdue = $schoolInfo->lock_results_only_overdue ?? false;

    $students = $guardian->students()
        ->with([
            'class',
            'studentBills',
            'pocketTransactions' => function ($q) {
                $q->latest()->limit(1);
            },
        ])
        ->get()
        ->map(function ($student) use ($lockEnabled, $onlyOverdue) {
            $totalBilled = $student->studentBills->sum('total_amount');
            $totalPaid   = $student->studentBills->sum('amount_paid');
            $outstanding = $totalBilled - $totalPaid;

            $lastPocket = $student->pocketTransactions->first();
            $pocketBalance = $lastPocket ? $lastPocket->balance_after : 0;

            $student->outstanding_fees = $outstanding;
            $student->total_paid       = $totalPaid;
            $student->pocket_balance   = $pocketBalance;
            $student->total_billed     = $totalBilled;

            // Determine lock status
            $locked = false;
            if ($lockEnabled) {
                if ($onlyOverdue) {
                    $locked = $student->studentBills->contains(function ($bill) {
                        return $bill->amount_paid < $bill->total_amount
                               && $bill->due_date
                               && $bill->due_date->isPast();
                    });
                } else {
                    $locked = $outstanding > 0;
                }
            }
            $student->results_locked = $locked;

            return $student;
        });

    $notices = Notice::visibleTo(['all', 'guardians']);

    return view('guardian.dashboard', compact('guardian', 'students', 'notices'));
}

/**
 * Fees page – detailed financial breakdown per child.
 */
public function fees()
{
    $user = Auth::user();
    $guardian = Guardian::where('user_id', $user->id)->first();

    if (!$guardian) {
        abort(404, 'Guardian profile not found.');
    }

    $students = $guardian->students()
        ->with([
            'class',
            'studentBills.bill',               // eager load bill name
            'payments' => function ($q) {
                $q->latest()->limit(5);        // recent 5 payments
            },
            'pocketTransactions' => function ($q) {
                $q->latest()->limit(5);        // recent 5 pocket transactions
            },
        ])
        ->get()
        ->map(function ($student) {
            $totalBilled = $student->studentBills->sum('total_amount');
            $totalPaid   = $student->studentBills->sum('amount_paid');
            $outstanding = $totalBilled - $totalPaid;

            $lastPocket = $student->pocketTransactions->first();
            $pocketBalance = $lastPocket ? $lastPocket->balance_after : 0;

            $student->outstanding    = $outstanding;
            $student->total_paid     = $totalPaid;
            $student->pocket_balance = $pocketBalance;

            return $student;
        });

    return view('guardian.fees', compact('guardian', 'students'));
}



public function paymentReceipt(Payment $payment)
{
    $user = Auth::user();
    $guardian = Guardian::where('user_id', $user->id)->first();

    if (!$guardian) {
        abort(404, 'Guardian profile not found.');
    }

    $isChild = $guardian->students()->where('id', $payment->student_id)->exists();
    if (!$isChild) {
        abort(403, 'Unauthorized – this payment is not for your child.');
    }

    // Correct relationship name is 'user', not 'recordedBy'
    $payment->load([
        'student.schoolClass',
        'studentBill.bill',
        'user',   // <-- changed from 'recordedBy'
    ]);

    return view('guardian.payment_receipt', compact('payment'));
}

 /**
  * AI performance insight for one of the guardian's own children only.
  */
 public function aiInsight(Student $student, \App\Services\AIAnalysisService $ai)
 {
    $user = Auth::user();
    $guardian = Guardian::where('user_id', $user->id)->first();

    if (!$guardian || $student->guardian_id !== $guardian->id) {
        abort(403, 'Unauthorized – this is not your child.');
    }

    $student->load(['marks.subject', 'marks.grade', 'class']);

    try {
        $analysis = $ai->analyzeStudentPerformance($ai->buildStudentPayload($student));
    } catch (\Exception $e) {
        $analysis = "Error: " . $e->getMessage();
    }

    return response()->json(['analysis' => $analysis]);
 }

 public function showResult(Student $student, Request $request)
{
    $user = Auth::user();
    $guardian = Guardian::where('user_id', $user->id)->first();

    if (!$guardian || $student->guardian_id !== $guardian->id) {
        abort(403, 'Unauthorized – this is not your child.');
    }

    // Reuse the same logic as StudentResultController@show
    try {
        $grades      = Grade::all();
        $departments = Department::all();
        $sessions    = AcademicSession::all();

        $selectedSessionId    = $request->input('academic_session_id')
                             ?? $request->input('session_id');
        $selectedExam         = $request->filled('exam_id') ? Exam::find($request->exam_id) : null;
        $selectedDepartmentId = $request->input('department_id');
        $department           = $selectedDepartmentId ? Department::find($selectedDepartmentId) : null;

        $requires7 = $department ? ($department->rank_requires_7_subjects ?? true) : true;

        // Guardians can only select published exams
        if ($selectedExam && !$selectedExam->isPublished()) {
            $selectedExam = null;
        }

        // Exams scoped to session — guardians only see published ones
        $examsQuery = Exam::where('status', 'published');
        if ($selectedSessionId) {
            $examsQuery->where('academic_session_id', $selectedSessionId);
        }
        $exams = $examsQuery->orderBy('id')->get();

        // Subjects in department (for X/7 display)
        $deptSubjectsQuery = Subject::query();
        if ($selectedDepartmentId) {
            $deptSubjectsQuery->where('department_id', $selectedDepartmentId);
        }
        $totalDeptSubjects = $deptSubjectsQuery->count();

        $subjectsData        = collect();
        $result              = ['gpa' => null, 'division' => '-'];
        $totalPoints         = null;
        $rank                = '-';
        $isIncomplete        = false;
        $attemptedCount      = 0;
        $requiredCount       = $requires7 ? 7 : 1;
        $gpaTrend            = collect();
        $subjectTrend        = [];
        $bestSubjectsOverall = [];

        if ($selectedExam) {
            $rankingMethod = config('results.ranking_method', 'average');

            // Published results rarely change, so serve a cached copy for up to
            // 30 minutes. Re-publishing an exam bumps updated_at, which changes
            // the key and invalidates immediately.
            $cacheKey = sprintf(
                'guardian.result.%d.%d.%s.%s.%s.%s',
                $student->id,
                $selectedExam->id,
                $selectedDepartmentId ?: 'all',
                $selectedSessionId ?: 'all',
                $rankingMethod,
                optional($selectedExam->updated_at)->timestamp ?? 0
            );

            $computed = Cache::remember(
                $cacheKey,
                now()->addMinutes(30),
                fn () => $this->computeResultData(
                    $student, $selectedExam, $exams, $grades,
                    $selectedDepartmentId, $requires7, $rankingMethod
                )
            );

            if ($computed) {
                $subjectsData        = $computed['subjectsData'];
                $result              = $computed['result'];
                $totalPoints         = $computed['totalPoints'];
                $rank                = $computed['rank'];
                $isIncomplete        = $computed['isIncomplete'];
                $attemptedCount      = $computed['attemptedCount'];
                $gpaTrend            = $computed['gpaTrend'];
                $subjectTrend        = $computed['subjectTrend'];
                $bestSubjectsOverall = $computed['bestSubjectsOverall'];
            }
        }

        return view('guardian.result', [
            'student'                => $student,
            'exam'                   => $selectedExam,
            'exams'                  => $exams,
            'departments'            => $departments,
            'sessions'               => $sessions,
            'selected_exam_id'       => $selectedExam->id ?? null,
            'selected_department_id' => $selectedDepartmentId,
            'selected_session_id'    => $selectedSessionId,
            'subjectsData'           => $subjectsData,
            'result'                 => $result,
            'totalPoints'            => $totalPoints,
            'rank'                   => $rank,
            'isIncomplete'           => $isIncomplete,
            'attemptedCount'         => $attemptedCount,
            'requiredCount'          => $requiredCount,
            'gpaTrend'               => $gpaTrend,
            'subjectTrend'           => $subjectTrend,
            'bestSubjectsOverall'    => $bestSubjectsOverall,
        ]);
    } catch (\Throwable $e) {
        Log::error('Guardian showResult error: ' . $e->getMessage());
        return back()->with('error', 'Something went wrong while loading results.');
    }
}

/**
 * Heavy result computation for one student+exam. Same output as the old
 * inline logic in showResult(), but built from three bulk queries instead
 * of one query per classmate, per subject, and per exam.
 * Returns null when the student has no marks for the exam.
 */
private function computeResultData(
    Student $student,
    Exam $selectedExam,
    $exams,
    $grades,
    $selectedDepartmentId,
    bool $requires7,
    string $rankingMethod
): ?array {
    $subjectIds = $selectedDepartmentId
        ? Subject::where('department_id', $selectedDepartmentId)->pluck('id')->toArray()
        : [];

    $gradeFor = fn ($mark) => $grades->firstWhere(fn ($g) => $mark >= $g->min_mark && $mark <= $g->max_mark);

    $marks = $student->marks()
        ->with('subject')
        ->where('exam_id', $selectedExam->id)
        ->when($selectedDepartmentId, fn ($q) => $q->whereIn('subject_id', $subjectIds))
        ->get();

    if ($marks->isEmpty()) {
        return null;
    }

    // Bulk query 1: every mark of this exam (school-wide, matching the old
    // per-subject position queries), with each subject's type joined in.
    $examMarks = Mark::query()
        ->join('subjects', 'subjects.id', '=', 'marks.subject_id')
        ->where('marks.exam_id', $selectedExam->id)
        ->when($selectedDepartmentId, fn ($q) => $q->whereIn('marks.subject_id', $subjectIds))
        ->get(['marks.student_id', 'marks.subject_id', 'marks.mark', 'subjects.type as subject_type']);

    // Per-subject positions, highest mark first
    $subjectPositions = $examMarks->groupBy('subject_id')->map(
        fn ($subjectMarks) => $subjectMarks->sortByDesc('mark')->pluck('student_id')->values()
    );

    $subjectsData = $marks->map(function ($mark) use ($gradeFor, $subjectPositions, $student) {
        $grade = $gradeFor($mark->mark);
        $pos   = $subjectPositions[$mark->subject_id]->search($student->id);

        return [
            'subject'          => $mark->subject->name ?? 'Unknown',
            'type'             => $mark->subject->type ?? 'core',
            'mark'             => $mark->mark,
            'grade'            => $grade->name        ?? '-',
            'point'            => $grade->point       ?? 0,
            'remark'           => $grade->description ?? '',
            'subject_position' => $pos !== false ? $pos + 1 : '-',
        ];
    });

    // Best 7 by points (NECTA)
    $coreSubjects = $subjectsData->where('type', 'core')->sortBy('point');
    $electives    = $subjectsData->where('type', 'elective')->sortBy('point');
    $bestSubjects = $coreSubjects->take(7)
        ->merge($electives->take(max(0, 7 - $coreSubjects->take(7)->count())));

    $attemptedCount = $bestSubjects->count();
    $eligible       = !($requires7 && $attemptedCount < 7);
    $isIncomplete   = !$eligible;

    $rawTotalPoints = $bestSubjects->sum('point');
    $rawGpa         = $attemptedCount ? round($rawTotalPoints / $attemptedCount, 2) : 0;

    if ($eligible) {
        $result      = StudentResultService::calculateFromPoints($rawTotalPoints, $attemptedCount);
        $totalPoints = $rawTotalPoints;
    } else {
        $result      = ['gpa' => null, 'division' => '-'];
        $totalPoints = null;
    }

    // Persist to DB (no-op write when values are unchanged)
    StudentResult::updateOrCreate(
        ['student_id' => $student->id, 'exam_id' => $selectedExam->id],
        [
            'gpa'           => $rawGpa,
            'total_points'  => $rawTotalPoints,
            'division'      => $eligible ? ($result['division'] ?? '-') : '-',
            'department_id' => $selectedDepartmentId,
        ]
    );

    // Rank among eligible classmates, from the bulk dataset
    $rank = '-';
    if ($eligible) {
        $classStudentIds = Student::where('class_id', $student->class_id)->pluck('id');
        $rankData        = [];

        $classMarks = $examMarks->whereIn('student_id', $classStudentIds->all())->groupBy('student_id');
        foreach ($classMarks as $sid => $sMarks) {
            $sData = $sMarks->map(fn ($m) => [
                'mark'  => $m->mark,
                'point' => ($g = $gradeFor($m->mark)) ? $g->point : 0,
                'type'  => $m->subject_type ?? 'core',
            ]);

            $sCore     = $sData->where('type', 'core')->sortBy('point');
            $sElective = $sData->where('type', 'elective')->sortBy('point');
            $sBest     = $sCore->take(7)->merge($sElective->take(max(0, 7 - $sCore->take(7)->count())));

            if ($requires7 && $sBest->count() < 7) continue;

            $sAvg = $sBest->count() ? round($sBest->sum('mark') / $sBest->count(), 2) : 0;
            $sPts = $sBest->sum('point');
            $rankData[$sid] = ['avg' => $sAvg, 'pts' => $sPts];
        }

        if ($rankingMethod === 'points') {
            uasort($rankData, fn($a, $b) =>
                $a['pts'] !== $b['pts'] ? $a['pts'] <=> $b['pts'] : $b['avg'] <=> $a['avg']
            );
        } else {
            uasort($rankData, fn($a, $b) =>
                $a['avg'] !== $b['avg'] ? $b['avg'] <=> $a['avg'] : $a['pts'] <=> $b['pts']
            );
        }

        $positions = [];
        $rankNum   = 0;
        $prevAvg   = null;
        $prevPts   = null;
        foreach ($rankData as $id => $data) {
            if ($prevAvg === null || $data['avg'] != $prevAvg || $data['pts'] != $prevPts) {
                $rankNum++;
            }
            $positions[$id] = $rankNum;
            $prevAvg = $data['avg'];
            $prevPts = $data['pts'];
        }

        $totalClassSize = $classStudentIds->count();
        $studentRank    = $positions[$student->id] ?? null;
        $rank = $studentRank ? $studentRank . '/' . $totalClassSize : '-';
    }

    // Bulk query 2: the student's marks across all session exams, reused for
    // the GPA trend, subject trend, and best-subjects sections below.
    $examIds      = $exams->pluck('id');
    $sessionMarks = Mark::with('subject')
        ->where('student_id', $student->id)
        ->whereIn('exam_id', $examIds)
        ->get();
    $marksByExam  = $sessionMarks->groupBy('exam_id');

    // GPA trend (session exams)
    $gpaTrend = $exams->map(function ($exam) use ($marksByExam, $gradeFor) {
        $examData = ($marksByExam->get($exam->id) ?? collect())->map(fn ($m) => [
            'mark'  => $m->mark,
            'point' => ($g = $gradeFor($m->mark)) ? $g->point : 0,
            'type'  => $m->subject->type ?? 'core',
        ]);
        if ($examData->isEmpty()) return null;
        $core      = $examData->where('type', 'core')->sortBy('point');
        $electives = $examData->where('type', 'elective')->sortBy('point');
        $best      = $core->take(7)->merge($electives->take(max(0, 7 - $core->take(7)->count())));
        $pts       = $best->sum('point');
        $res       = StudentResultService::calculateFromPoints($pts, $best->count());
        return ['exam' => $exam->name, 'gpa' => $res['gpa']];
    })->filter();

    // Subject trend + best subjects overall (session exams)
    $subjectTrend        = [];
    $bestSubjectsOverall = [];
    $marksBySubjectName  = $sessionMarks->groupBy(fn ($m) => $m->subject->name ?? 'Unknown');
    $sessionSubjects     = $subjectsData->pluck('subject')->unique()->values();

    foreach ($sessionSubjects as $subjectName) {
        $subjectMarks = $marksBySubjectName->get($subjectName);
        if (!$subjectMarks || $subjectMarks->isEmpty()) continue;

        $byExam    = $subjectMarks->keyBy('exam_id');
        $trendData = $exams->map(fn ($exam) => [
            'exam' => $exam->name,
            'mark' => optional($byExam->get($exam->id))->mark,
        ])->filter(fn ($e) => $e['mark'] !== null)->values();

        if ($trendData->isNotEmpty()) {
            $subjectTrend[$subjectName] = $trendData;
        }

        $plucked = $subjectMarks->pluck('mark');
        $bestSubjectsOverall[] = [
            'subject'    => $subjectName,
            'average'    => round($plucked->avg(), 2),
            'highest'    => $plucked->max(),
            'lowest'     => $plucked->min(),
            'exam_count' => $plucked->count(),
        ];
    }
    $bestSubjectsOverall = collect($bestSubjectsOverall)->sortByDesc('average')->values();

    return [
        'subjectsData'        => $subjectsData,
        'result'              => $result,
        'totalPoints'         => $totalPoints,
        'rank'                => $rank,
        'isIncomplete'        => $isIncomplete,
        'attemptedCount'      => $attemptedCount,
        'gpaTrend'            => $gpaTrend,
        'subjectTrend'        => $subjectTrend,
        'bestSubjectsOverall' => $bestSubjectsOverall,
    ];
}

}