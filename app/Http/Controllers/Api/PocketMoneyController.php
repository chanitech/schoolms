<?php

namespace App\Http\Controllers\Api;

use App\Models\PocketMoneyRequest;
use App\Models\School;
use App\Services\PocketMoney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Pocket money parents tell the school about on the school website: paid
 * into a school bank account, or cash they will hand to the cashier. Each
 * notice waits for the cashier (Fees & Payments → Parents' Pocket Money),
 * who approves the amount received or rejects it (App\Services\PocketMoney).
 *
 * Continuing students are found like their fees (admission number and a
 * phone ShulePRO has for them). Form One students are not in ShulePRO yet:
 * their notices carry the website's bill reference, and the cashier links
 * the student when approving. Answers 422 with "code" duplicate_reference
 * or too_many_pending besides the fees answers.
 */
class PocketMoneyController extends StudentFeesController
{
    private function details(Request $request, bool $formOne = false): array
    {
        if ($formOne && $request->boolean('paid_with_bill')) {
            // Pocket money on a Form One bill, paid with it: the bank's
            // accountant verified the payment on the website.
            return $request->validate([
                'amount' => 'required|integer|min:1|max:5000000',
                'reference' => 'nullable|string|max:100',
                'paid_on' => 'required|date|after:2020-01-01|before_or_equal:today',
                'payer_name' => 'nullable|string|max:120',
            ]) + ['method' => PocketMoneyRequest::BILL, 'note' => 'Paid with the Form One bill; the payment was verified on the school website.'];
        }

        $data = $request->validate([
            'amount' => 'required|integer|min:1000|max:5000000',
            'method' => ['required', 'string', Rule::in(PocketMoney::methods())],
            'reference' => 'nullable|string|max:100',
            'paid_on' => 'required|date|after:2020-01-01|before:+1 year',
            'payer_name' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:300',
        ]);
        if ($data['method'] !== PocketMoneyRequest::CASH) {
            $request->validate([
                'reference' => 'required|string|max:100',
                'paid_on' => 'before_or_equal:today',
            ]);
        }
        $data['reference'] = isset($data['reference']) ? (trim($data['reference']) ?: null) : null;

        return $data;
    }

    private function refuse(int $schoolId, array $data, $pending): ?JsonResponse
    {
        if ($data['method'] === PocketMoneyRequest::BILL) {
            return null;
        }
        if (PocketMoney::duplicate($schoolId, $data['method'], $data['reference'])) {
            return response()->json([
                'code' => 'duplicate_reference',
                'message' => 'This bank reference has already been sent.',
            ], 422);
        }
        if ($pending >= PocketMoney::MAX_PENDING) {
            return response()->json([
                'code' => 'too_many_pending',
                'message' => 'Several notices are waiting for the cashier already.',
            ], 422);
        }

        return null;
    }

    /** A continuing student's parent. */
    public function store(Request $request, string $schoolSlug): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $who = $request->validate([
            'admission_no' => 'required|string|max:50',
            'phone' => 'required|string|max:30',
        ]);
        $data = $this->details($request);

        $student = $this->student($school, $who['admission_no']);
        if (! $student) {
            return response()->json(['code' => 'not_found', 'message' => 'No active student with this admission number.'], 404);
        }
        if ($problem = $this->phoneProblem($student, $who['phone'])) {
            return $problem;
        }
        $pending = PocketMoneyRequest::withoutGlobalScope('school')
            ->where('student_id', $student->id)->where('status', PocketMoneyRequest::PENDING)->count();
        if ($problem = $this->refuse($school->id, $data, $pending)) {
            return $problem;
        }

        $notice = PocketMoneyRequest::create($data + [
            'school_id' => $school->id,
            'student_id' => $student->id,
            'student_name' => $student->full_name,
            'payer_phone' => $who['phone'],
            'status' => PocketMoneyRequest::PENDING,
            'source' => 'website',
        ]);
        Log::info('Website pocket money notice', ['school' => $schoolSlug, 'admission_no' => $student->admission_no, 'id' => $notice->id]);

        return response()->json(['request_id' => $notice->id, 'pocket' => PocketMoney::summary($student)], 201);
    }

    /** A Form One parent: the student is known by the website's bill reference. */
    public function storeFormOne(Request $request, string $schoolSlug): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $who = $request->validate([
            'form_one_reference' => 'required|string|max:40',
            'student_name' => 'required|string|max:150',
            'phone' => 'required|string|max:30',
        ]);
        $data = $this->details($request, true);

        if (\App\Services\FormOneRegistrations::deleted($school, $who['form_one_reference'])) {
            return response()->json(['code' => 'deleted', 'message' => 'The school deleted this Form One registration.'], 410);
        }

        $pending = PocketMoneyRequest::withoutGlobalScope('school')->where('school_id', $school->id)
            ->where('form_one_reference', $who['form_one_reference'])->where('status', PocketMoneyRequest::PENDING)->count();
        if ($problem = $this->refuse($school->id, $data, $pending)) {
            return $problem;
        }

        $notice = PocketMoneyRequest::create($data + [
            'school_id' => $school->id,
            // The registered Form One student when the bill is in ShulePRO;
            // otherwise the cashier links the student when approving.
            'student_id' => \App\Services\FormOneRegistrations::find($school, $who['form_one_reference'])?->id,
            'form_one_reference' => $who['form_one_reference'],
            'student_name' => $who['student_name'],
            'payer_phone' => $who['phone'],
            'status' => PocketMoneyRequest::PENDING,
            'source' => $data['method'] === PocketMoneyRequest::BILL ? 'form_one_bill' : 'website',
        ]);
        Log::info('Website Form One pocket money notice', ['school' => $schoolSlug, 'reference' => $who['form_one_reference'], 'id' => $notice->id]);

        return response()->json(['request_id' => $notice->id, 'pocket' => PocketMoney::formOneSummary($school, $who['form_one_reference'])], 201);
    }

    public function formOneStatus(Request $request, string $schoolSlug): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $data = $request->validate(['form_one_reference' => 'required|string|max:40']);

        return response()->json(['pocket' => PocketMoney::formOneSummary($school, $data['form_one_reference'])]);
    }
}
