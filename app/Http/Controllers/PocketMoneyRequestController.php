<?php

namespace App\Http\Controllers;

use App\Models\PocketMoneyRequest;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\PocketMoney;
use Illuminate\Http\Request;

/**
 * Pocket money parents told the school about on the school website. The
 * cashier checks the bank statement (or the cash in hand), then approves the
 * amount received, which is added to the student's pocket money, or rejects
 * the notice with a reason the parent sees. Form One notices arrive before
 * the student is in ShulePRO: the cashier picks the student when approving.
 */
class PocketMoneyRequestController extends Controller
{
    public function index(Request $request)
    {
        $status = in_array($request->query('status'), [PocketMoneyRequest::APPROVED, PocketMoneyRequest::REJECTED], true)
            ? $request->query('status')
            : PocketMoneyRequest::PENDING;

        $requests = PocketMoneyRequest::with(['student.schoolClass', 'reviewer'])
            ->where('status', $status)
            ->when($status === PocketMoneyRequest::PENDING, fn ($q) => $q->oldest('id'), fn ($q) => $q->latest('reviewed_at'))
            ->paginate(25)->withQueryString();

        $counts = PocketMoneyRequest::selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $classes = SchoolClass::orderBy('name')->get(['id', 'name']);
        $balances = $requests->pluck('student_id')->filter()->unique()
            ->mapWithKeys(fn ($id) => [$id => PocketMoney::balance($id)]);

        // Form One notices wait for the cashier to pick the student: offer the
        // active students by class, and suggest one whose name matches.
        $unlinked = $requests->whereNull('student_id');
        $students = collect();
        $suggested = [];
        if ($status === PocketMoneyRequest::PENDING && $unlinked->isNotEmpty()) {
            $students = Student::where('status', 'active')
                ->orderBy('first_name')->orderBy('last_name')
                ->get(['id', 'first_name', 'middle_name', 'last_name', 'admission_no', 'class_id']);
            foreach ($unlinked as $notice) {
                $words = array_filter(preg_split('/\s+/', mb_strtolower((string) $notice->student_name)));
                $matches = $students->filter(function ($s) use ($words) {
                    $name = mb_strtolower(trim("{$s->first_name} {$s->middle_name} {$s->last_name}"));
                    return $words && collect($words)->every(fn ($w) => str_contains($name, $w))
                        || mb_strtolower("{$s->first_name} {$s->last_name}") === implode(' ', [reset($words), end($words)]);
                });
                if ($matches->count() === 1) {
                    $suggested[$notice->id] = $matches->first();
                }
            }
        }
        $studentsByClass = $students->groupBy('class_id')->map(fn ($group) => $group->map(fn ($s) => [
            'id' => $s->id,
            'name' => trim("{$s->first_name} {$s->middle_name} {$s->last_name}") . ($s->admission_no ? " ({$s->admission_no})" : ''),
        ])->values());

        return view('finance.pocket.requests', compact('requests', 'status', 'counts', 'classes', 'balances', 'studentsByClass', 'suggested'));
    }

    public function approve(Request $request, PocketMoneyRequest $pocketRequest)
    {
        $data = $request->validate([
            'amount_received' => 'required|numeric|min:1|max:5000000',
            'student_id' => $pocketRequest->student_id ? 'nullable' : 'required|integer',
        ], [
            'student_id.required' => 'Choose the student this pocket money is for.',
        ]);

        // A Form One registration's notice is linked to the registered student.
        $student = Student::withoutGlobalScope('admitted')->find($pocketRequest->student_id ?: $data['student_id']);
        if (! $student) {
            return back()->withErrors(['student_id' => 'Choose the student this pocket money is for.']);
        }

        $transaction = PocketMoney::approve($pocketRequest, $student, (float) $data['amount_received'], $request->user());
        if (! $transaction) {
            return back()->with('error', 'This notice was already handled.');
        }

        return back()->with('success', sprintf(
            'TZS %s added to %s\'s pocket money. Balance: TZS %s.',
            number_format((float) $transaction->amount), $student->full_name, number_format((float) $transaction->balance_after)
        ));
    }

    public function reject(Request $request, PocketMoneyRequest $pocketRequest)
    {
        $data = $request->validate(['review_note' => 'nullable|string|max:300']);

        if (! PocketMoney::reject($pocketRequest, $data['review_note'] ?? null, $request->user())) {
            return back()->with('error', 'This notice was already handled.');
        }

        return back()->with('success', 'Notice rejected. The parent sees it as not accepted on the school website.');
    }
}
