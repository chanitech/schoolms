<?php

namespace App\Http\Controllers;

use App\Services\FeeAccount;
use App\Services\ParentSms;
use App\Support\FeeBanks;

use App\Models\Payment;
use App\Models\StudentBill;
use App\Models\Student;
use App\Models\AcademicSession;
use App\Models\SchoolClass;
use App\Models\Bill;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PaymentController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:record payments')->only(['create', 'store', 'createIndividual', 'storeIndividual']);
        $this->middleware('permission:view payments')->only(['index', 'show', 'receipt']);
        $this->middleware('permission:verify payments')->only(['pendingReview', 'verify']);
        $this->middleware('permission:flag payments')->only(['flag']);
    }

    /**
     * Step 1: Show filter page (Session → Class → Bill)
     */
    public function create()
    {
        $sessions = AcademicSession::all();
        $classes = SchoolClass::all();
        $bills = Bill::all();

        return view('finance.payments.create', compact('sessions', 'classes', 'bills'));
    }

    /**
     * Step 2: AJAX: Get students based on class & session
     */
    public function getStudents(Request $request)
    {
        $students = Student::query()
            ->when($request->class_id, fn($q) => $q->where('class_id', $request->class_id))
            ->when($request->session_id, fn($q) => $q->where('academic_session_id', $request->session_id))
            ->where('status', 'active')
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'admission_no']);

        return response()->json($students);
    }

    /**
     * Step 3: AJAX: Get all bills for a selected student
     */
    public function getStudentBills(Request $request)
    {
        $studentBills = StudentBill::with('bill')
            ->where('student_id', $request->student_id)
            ->get()
            ->map(function ($sb) {
                return [
                    'id' => $sb->id,
                    'bill_name' => $sb->bill->title ?? 'Unnamed Bill',
                    'total_amount' => $sb->total_amount,
                    'amount_paid' => $sb->amount_paid,
                    'balance' => $sb->balance,
                    'status' => ucfirst($sb->status),
                ];
            });

        return response()->json($studentBills);
    }

    /**
     * Step 4: Show individual payment form for a selected student bill
     */
    public function createIndividual(StudentBill $studentBill)
    {
        $studentBill->load('student', 'bill');
        $banks = FeeBanks::all();
        $myBank = FeeBanks::of(Auth::user());

        return view('finance.payments.create_individual', compact('studentBill', 'banks', 'myBank'));
    }

    /**
     * Step 5: Store individual payment
     */
    public function storeIndividual(Request $request)
    {
        $validated = $request->validate([
            'student_bill_id' => 'required|exists:student_bills,id',
            'amount' => 'required|numeric|min:0.01',
            'payment_method' => 'nullable|string|max:255',
            'bank' => ['nullable', \Illuminate\Validation\Rule::in(FeeBanks::codes())],
            'reference' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:500',
        ]);

        // An accountant records payments of their own bank.
        $bank = FeeBanks::of(Auth::user()) ?? ($validated['bank'] ?? null) ?? FeeBanks::fromText($validated['payment_method'] ?? null);

        $studentBill = StudentBill::with('student', 'bill')->findOrFail($validated['student_bill_id']);

        if ($validated['amount'] > $studentBill->balance) {
            return back()->withErrors([
                'amount' => 'Payment exceeds remaining balance of ' . number_format($studentBill->balance, 2)
            ])->withInput();
        }

        // Record payment
        $payment = Payment::create([
            'student_id' => $studentBill->student_id,
            'student_bill_id' => $studentBill->id,
            'class_id' => $studentBill->bill->class_id ?? null,
            'amount' => $validated['amount'],
            'payment_method' => $validated['payment_method'] ?? null,
            'bank' => $bank,
            'reference' => $validated['reference'] ?? null,
            'payment_date' => now(),
            'recorded_by' => Auth::id(),
            'note' => $validated['note'] ?? null,
            'status' => 'pending',
        ]);

        // Update StudentBill balance and status
        $studentBill->amount_paid += $validated['amount'];
        $studentBill->updateBalanceAndStatus();

        ParentSms::afterResponse(fn (ParentSms $sms) => $sms->paymentReceipt($payment));

        return redirect()
            ->route('finance.payments.receipt', $payment->id)
            ->with('success', 'Payment recorded successfully.');
    }

    /**
     * Step 6: List all payments
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $myBank = FeeBanks::of($user);

        $query = Payment::with(['studentBill.student', 'studentBill.bill', 'student', 'user']);
        FeeBanks::limit($query, $user);
        if (! $myBank && $request->filled('bank')) {
            $request->input('bank') === 'none' ? $query->whereNull('bank') : $query->where('bank', $request->input('bank'));
        }

        $payments = $query->latest()->paginate(15)->withQueryString();
        $banks = FeeBanks::all();

        return view('finance.payments.index', compact('payments', 'banks', 'myBank'));
    }

    /**
     * Step 7: Show payment receipt
     */
    public function receipt($id)
    {
        $payment = Payment::with(['studentBill.student', 'studentBill.bill', 'student'])->findOrFail($id);
        abort_unless(FeeBanks::allows(Auth::user(), $payment), 403, 'This payment was made through another bank.');

        return view('finance.payments.receipt', compact('payment'));
    }

    /**
     * Optional: Show single payment details
     */
    public function show(Payment $payment)
    {
        abort_unless(FeeBanks::allows(Auth::user(), $payment), 403, 'This payment was made through another bank.');
        $payment->load('studentBill.student', 'studentBill.bill');

        return view('finance.payments.show', compact('payment'));
    }

    /**
     * Who handles which payments: an accountant given a bank (Staff → Edit →
     * Fees bank) sees only that bank's; otherwise class accountants see their
     * assigned classes', and the treasurer's office ('view finance dashboard')
     * sees every payment.
     */
    private function handles($user, Payment $payment): bool
    {
        if (FeeBanks::of($user)) {
            return FeeBanks::allows($user, $payment);
        }
        if ($user->can('view finance dashboard')) {
            return true;
        }

        return \App\Models\AccountantClassAssignment::where('user_id', $user->id)
            ->where('class_id', $payment->class_id)
            ->exists();
    }

    public function pendingReview(Request $request)
    {
        $user = Auth::user();
        $myBank = FeeBanks::of($user);

        $query = Payment::with(['studentBill.student', 'studentBill.bill', 'student', 'schoolClass'])
            ->whereIn('status', ['pending', 'flagged']);

        if ($myBank) {
            $query->where('bank', $myBank);
        } elseif (! $user->can('view finance dashboard')) {
            $classIds = \App\Models\AccountantClassAssignment::where('user_id', $user->id)->pluck('class_id');
            $query->whereIn('class_id', $classIds);
        } elseif ($request->filled('bank')) {
            $request->input('bank') === 'none' ? $query->whereNull('bank') : $query->where('bank', $request->input('bank'));
        }

        $payments = $query->latest()->paginate(20)->withQueryString();
        $banks = FeeBanks::all();

        return view('finance.payments.review', compact('payments', 'banks', 'myBank'));
    }

    public function verify(Payment $payment)
    {
        $user = Auth::user();

        if (! $this->handles($user, $payment)) {
            abort(403, FeeBanks::of($user)
                ? 'This payment was made through another bank: its own accountant verifies it.'
                : 'You are not the assigned accountant for this class.');
        }

        // A payment a parent recorded on the school website is not in any
        // bill yet: verifying it adds it to the student's bills, oldest first.
        if ($payment->source === FeeAccount::SOURCE_WEBSITE && ! $payment->applied) {
            $amount = (float) $payment->amount;
            $first = FeeAccount::applyWebsitePayment($payment, $user->id)->first();

            if ($first) {
                ParentSms::afterResponse(fn (ParentSms $sms) => $sms->paymentReceipt($first, $amount));
            }

            return back()->with('success', 'Website payment verified and added to the student\'s bills.');
        }

        $payment->update([
            'status' => 'verified',
            'verified_by' => $user->id,
        ]);

        return back()->with('success', 'Payment verified.');
    }

    /**
     * Correct what a parent typed on the website (amount, bank, reference,
     * date) to match the bank statement, before verifying it. Only for
     * website payments not yet added to the bills.
     */
    public function correct(Request $request, Payment $payment)
    {
        abort_unless($this->handles(Auth::user(), $payment), 403, 'This payment is handled by another accountant.');
        abort_unless($payment->source === FeeAccount::SOURCE_WEBSITE && ! $payment->applied, 422, 'Only a website payment that is not verified yet can be corrected.');

        $validated = $request->validate([
            'amount' => 'required|numeric|min:1|max:100000000',
            'bank' => ['nullable', \Illuminate\Validation\Rule::in(FeeBanks::codes())],
            'reference' => 'required|string|max:100',
            'payment_date' => 'required|date|before_or_equal:today',
        ]);

        $before = sprintf('%s, %s, %s, %s', number_format((float) $payment->amount), FeeBanks::name($payment->bank) ?? '-', $payment->reference, $payment->payment_date?->format('Y-m-d'));
        $payment->forceFill([
            'amount' => round((float) $validated['amount'], 2),
            // An accountant of one bank keeps the payment on that bank.
            'bank' => FeeBanks::of(Auth::user()) ?? ($validated['bank'] ?? $payment->bank),
            'reference' => trim($validated['reference']),
            'payment_date' => $validated['payment_date'],
            'note' => trim(($payment->note ? $payment->note.' ' : '').'Corrected by '.Auth::user()->name.' on '.now()->format('Y-m-d').' (parent entered: '.$before.').'),
        ])->save();

        return back()->with('success', 'Payment corrected. Verify it when it matches the bank statement.');
    }

    public function flag(Request $request, Payment $payment)
    {
        abort_unless($this->handles(Auth::user(), $payment), 403, 'This payment is handled by another accountant.');

        $validated = $request->validate([
            'note' => 'nullable|string|max:500',
        ]);

        $wasFlagged = $payment->status === 'flagged';
        $payment->update([
            'status' => 'flagged',
            'verified_by' => Auth::id(),
            'note' => $validated['note'] ?? $payment->note,
        ]);

        // A parent's website payment that is not accepted: the parent is told
        // (SMS → Automatic SMS → "Payment not accepted"), once.
        if (! $wasFlagged && $payment->source === FeeAccount::SOURCE_WEBSITE && ! $payment->applied && ParentSms::enabled('not_accepted')) {
            $reason = $validated['note'] ?? null;
            ParentSms::afterResponse(fn (ParentSms $sms) => $sms->paymentNotAccepted($payment, $reason));
        }

        return back()->with('success', 'Payment flagged for Treasurer review.');
    }
}
