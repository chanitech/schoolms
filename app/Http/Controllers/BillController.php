<?php

namespace App\Http\Controllers;

use App\Services\FeeAccount;
use App\Models\Bill;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\SchoolClass;
use App\Models\AcademicSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BillController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:view bills')->only('index', 'show');
        $this->middleware('permission:create bills')->only(['create', 'store']);
        $this->middleware('permission:edit bills')->only(['edit', 'update']);
        $this->middleware('permission:delete bills')->only('destroy');
    }

    /**
     * List all bills with optional filters
     */
    public function index(Request $request)
    {
        $classes = SchoolClass::all();
        $sessions = AcademicSession::orderByDesc('start_date')->get();

        $query = Bill::query()->with(['schoolClass', 'academicSession'])->withCount('studentBills');

        if ($request->filled('class_id')) {
            $query->where('class_id', $request->class_id);
        }

        if ($request->filled('academic_session_id')) {
            $query->where('academic_session_id', $request->academic_session_id);
        }

        $bills = $query->latest()->paginate(20)->withQueryString();

        return view('finance.bills.index', compact('bills', 'classes', 'sessions'));
    }

    /**
     * Show form to create a new bill
     */
    public function create()
    {
        $classes = SchoolClass::all();
        $sessions = AcademicSession::orderByDesc('start_date')->get();

        // The newest session: next year's, once the school has added it.
        $defaultSessionId = $sessions->first()?->id;

        return view('finance.bills.create', compact('classes', 'sessions', 'defaultSessionId'));
    }

    /** Rules shared by create and edit; sessions and classes of this school only. */
    private function rules(): array
    {
        $schoolId = app()->bound('currentSchool') ? app('currentSchool')->id : null;

        return [
            'title'               => 'required|string|max:255',
            'description'         => 'nullable|string',
            'amount'              => 'required|numeric|min:0',
            'due_date'            => 'nullable|date',
            'class_id'            => ['required', Rule::exists('school_classes', 'id')->where('school_id', $schoolId)],
            'academic_session_id' => ['required', Rule::exists('academic_sessions', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
        ];
    }

    /**
     * Store new bill and assign to students
     */
    public function store(Request $request)
    {
        $validated = $request->validate($this->rules(), [], ['academic_session_id' => 'academic year', 'class_id' => 'class']);

        // A bill reaches the students in the class when it is made, and no one
        // added later; a class with no students would get a bill nobody owes.
        $students = Student::where('class_id', $validated['class_id'])->where('status', 'active')->get();
        if ($students->isEmpty()) {
            $class = SchoolClass::find($validated['class_id']);

            return back()->withInput()->withErrors([
                'class_id' => ($class->name ?? 'This class').' has no students yet. Add its students first, then create the bill: a bill only reaches the students who are in the class when it is made.',
            ]);
        }

        $bill = Bill::create([
            'title'               => $validated['title'],
            'description'         => $validated['description'] ?? null,
            'amount'              => $validated['amount'],
            'due_date'            => $validated['due_date'] ?? null,
            'class_id'            => $validated['class_id'],
            'academic_session_id' => $validated['academic_session_id'],
        ]);

        // Prepare student bills for batch insert. insert() is a raw bulk
        // query — it doesn't fire Eloquent's `creating` event, so
        // BelongsToSchool's auto-fill never runs; school_id must be set
        // explicitly here or every row is created invisible to every
        // tenant-scoped query (e.g. the Record Payment student-bill lookup).
        $studentBills = $students->map(function ($student) use ($bill) {
            return [
                'school_id'    => $bill->school_id,
                'bill_id'      => $bill->id,
                'student_id'   => $student->id,
                'total_amount' => $bill->amount,
                'amount_paid'  => 0.00,
                'balance'      => $bill->amount,
                'status'       => 'unpaid',
                'due_date'     => $bill->due_date,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        })->toArray();

        // Insert all at once
        StudentBill::insert($studentBills);

        // A student with credit (paid in advance, or a credit brought forward
        // from last year) has it used for this bill straight away.
        $withCredit = StudentBill::whereIn('student_id', $students->pluck('id'))->where('balance', '<', 0)
            ->distinct()->pluck('student_id');
        $creditUsed = 0.0;
        foreach ($students->whereIn('id', $withCredit) as $student) {
            $creditUsed += FeeAccount::useCredit($student);
        }

        $message = 'Bill for '.($bill->academicSession->name ?? 'the year').' created and assigned to '.$students->count().' students.';
        if ($creditUsed > 0) {
            $message .= ' '.$withCredit->count().' of them had credit: TZS '.number_format($creditUsed).' of it now pays this bill.';
        }

        return redirect()->route('finance.bills.index')->with('success', $message);
    }

    /**
     * Show details of a single bill
     */
    public function show(Bill $bill)
    {
        $bill->load(['schoolClass', 'academicSession', 'studentBills.student' => fn ($q) => $q->withTrashed()]);

        return view('finance.bills.show', compact('bill'));
    }

    /**
     * Show form to edit a bill
     */
    public function edit(Bill $bill)
    {
        $classes = SchoolClass::all();
        $sessions = AcademicSession::orderByDesc('start_date')->get();
        $billed = $bill->studentBills()->count();

        return view('finance.bills.edit', compact('bill', 'classes', 'sessions', 'billed'));
    }

    /**
     * Update a bill
     */
    public function update(Request $request, Bill $bill)
    {
        $validated = $request->validate($this->rules(), [], ['academic_session_id' => 'academic year', 'class_id' => 'class']);

        // The students were billed when the bill was made; moving it to another
        // class would leave them owing a bill of a class they are not in.
        if ((int) $validated['class_id'] !== (int) $bill->class_id && $bill->studentBills()->exists()) {
            return back()->withInput()->withErrors([
                'class_id' => 'This bill was already given to the students of '.($bill->schoolClass->name ?? 'its class').'. To bill another class, create a new bill for it.',
            ]);
        }

        $changed = 0;
        DB::transaction(function () use ($bill, $validated, &$changed) {
            $bill->update([
                'title'               => $validated['title'],
                'description'         => $validated['description'] ?? null,
                'amount'              => $validated['amount'],
                'due_date'            => $validated['due_date'] ?? null,
                'class_id'            => $validated['class_id'],
                'academic_session_id' => $validated['academic_session_id'],
            ]);

            // Each student's bill follows the new amount and due date; what
            // they paid is kept, so their balance moves by the difference.
            foreach ($bill->studentBills()->get() as $studentBill) {
                $studentBill->total_amount = $bill->amount;
                $studentBill->due_date = $bill->due_date;
                if ($studentBill->isDirty()) {
                    $changed++;
                }
                FeeAccount::refresh($studentBill);
            }
        });

        $message = 'Bill updated successfully.';
        if ($changed > 0) {
            $message .= ' '.$changed.' students\' bills now show the new amount or due date.';
        }

        return redirect()->route('finance.bills.index')->with('success', $message);
    }

    /**
     * Delete a bill and its assigned student bills
     */
    public function destroy(Bill $bill)
    {
        $bill->studentBills()->delete();
        $bill->delete();

        return redirect()->route('finance.bills.index')
            ->with('success', 'Bill deleted successfully.');
    }
}
