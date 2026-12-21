<?php

namespace App\Http\Controllers;

use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use Illuminate\Http\Request;

class StudentBillController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:view student bills')->only(['index', 'show']);
        $this->middleware('permission:create student bills')->only(['create', 'store']);
        $this->middleware('permission:edit student bills')->only(['edit', 'update']);
        $this->middleware('permission:delete student bills')->only('destroy');
    }

    /**
     * Every student bill, 50 a page, with search (name or admission number),
     * class and status filters and the totals of what is shown.
     */
    public function index(Request $request)
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:100',
            'class_id' => 'nullable|integer',
            'status' => 'nullable|in:unpaid,partial,paid,overpaid',
        ]);

        $query = StudentBill::query()
            ->when($filters['q'] ?? null, function ($q, $term) {
                // Every word must be in the admission number or one of the names: "asha mussa".
                $q->whereHas('student', function ($s) use ($term) {
                    foreach (preg_split('/\s+/', trim($term)) as $word) {
                        $s->where(fn ($w) => $w
                            ->where('admission_no', 'like', "%{$word}%")
                            ->orWhere('first_name', 'like', "%{$word}%")
                            ->orWhere('middle_name', 'like', "%{$word}%")
                            ->orWhere('last_name', 'like', "%{$word}%"));
                    }
                });
            })
            ->when($filters['class_id'] ?? null, fn ($q, $classId) => $q->whereHas('student', fn ($s) => $s->where('class_id', $classId)))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status));

        $totals = (clone $query)->selectRaw('COUNT(*) as bills, COALESCE(SUM(total_amount), 0) as billed, COALESCE(SUM(amount_paid), 0) as paid, COALESCE(SUM(balance), 0) as balance')->first();
        $studentBills = $query->with(['student.class', 'bill'])->latest()->orderByDesc('id')->paginate(50)->withQueryString();
        $classes = SchoolClass::orderBy('name')->get();

        return view('finance.student_bills.index', compact('studentBills', 'totals', 'classes', 'filters'));
    }

    public function create()
    {
        $students = Student::orderBy('first_name')->orderBy('last_name')->get();
        return view('finance.student_bills.create', compact('students'));
    }

    public function edit(StudentBill $studentBill)  // or your model name
{
    $students = \App\Models\Student::orderBy('first_name')->get();
    return view('finance.student_bills.edit', compact('studentBill', 'students'));
}

public function update(Request $request, StudentBill $studentBill)
{
    $validated = $request->validate([
        'student_id'  => 'required|exists:students,id',
        'bill_number' => 'nullable|string|max:255',
        'amount'      => 'required|numeric|min:0',
        'description' => 'nullable|string',
        'due_date'    => 'nullable|date',
        'status'      => 'required|in:pending,paid,overdue',
    ]);

    $studentBill->update($validated);

    return redirect()->route('finance.student-bills.show', $studentBill)
                     ->with('success', 'Bill updated successfully.');
}

    public function store(Request $request)
    {
        $validated = $request->validate([
            'student_id'  => 'required|exists:students,id',
            'description' => 'nullable|string|max:255',
            'amount'      => 'required|numeric|min:0',
        ]);

        StudentBill::create([
            'student_id'   => $validated['student_id'],
            'bill_id'      => null,                           // now allowed
            'status'       => 'unpaid',
            'total_amount' => $validated['amount'],
            'amount_paid'  => 0,
            'balance'      => $validated['amount'],
            'notes'        => $validated['description'] ?? 'Custom fee',
        ]);

        return redirect()->route('finance.student_bills.index')
                         ->with('success', 'Custom bill assigned successfully.');
    }

    public function show(StudentBill $studentBill)
    {
        $studentBill->load(['student', 'payments']);
        return view('finance.student_bills.show', compact('studentBill'));
    }

    public function destroy(StudentBill $studentBill)
    {
        if ($studentBill->payments()->exists()) {
            return back()->with('error', 'This bill has payments recorded against it and cannot be deleted.');
        }

        $studentBill->delete();

        return redirect()->route('finance.student-bills.index')->with('success', 'Student bill deleted.');
    }

    public function updateBalance(StudentBill $studentBill, $amountPaid)
    {
        $studentBill->amount_paid += $amountPaid;
        $studentBill->balance = $studentBill->total_amount - $studentBill->amount_paid;

        if ($studentBill->balance <= 0) {
            $studentBill->status = 'paid';
            $studentBill->balance = 0;
        } elseif ($studentBill->amount_paid > 0) {
            $studentBill->status = 'partial';
        } else {
            $studentBill->status = 'unpaid';
        }

        $studentBill->save();
    }
}