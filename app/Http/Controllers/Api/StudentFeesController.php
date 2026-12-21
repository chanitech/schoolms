<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\School;
use App\Models\Student;
use App\Services\FeeAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Fees for the school's own website (continuing students). The website shows
 * parents their child's bills and lets them record bank payments; ShulePRO
 * keeps the record and its accountants verify each payment.
 *
 * routes/api.php has no tenant, so the school comes from the slug and every
 * query is scoped by hand. Both calls need the parent's phone: it must match
 * a number ShulePRO has for the student (FeeAccount / Student::feePhoneKeys).
 * Answers: 200/201 with the account, 404 unknown student, 422 with "code"
 * phone_mismatch, no_phone_on_record, duplicate_reference or validation.
 */
class StudentFeesController extends Controller
{
    private function student(School $school, string $admissionNo): ?Student
    {
        return Student::withoutGlobalScope('school')
            ->where('school_id', $school->id)
            ->where('admission_no', $admissionNo)
            ->where('status', 'active')
            ->first();
    }

    private function phoneProblem(Student $student, string $phone): ?JsonResponse
    {
        if ($student->feePhoneKeys() === []) {
            return response()->json([
                'code' => 'no_phone_on_record',
                'message' => 'The school has no phone number for this student yet.',
            ], 422);
        }

        if (! $student->matchesFeePhone($phone)) {
            return response()->json([
                'code' => 'phone_mismatch',
                'message' => 'This phone number is not registered for this student.',
            ], 422);
        }

        return null;
    }

    public function lookup(Request $request, string $schoolSlug): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $data = $request->validate([
            'admission_no' => 'required|string|max:50',
            'phone' => 'required|string|max:30',
        ]);

        $student = $this->student($school, $data['admission_no']);
        if (! $student) {
            return response()->json(['code' => 'not_found', 'message' => 'No active student with this admission number.'], 404);
        }

        return $this->phoneProblem($student, $data['phone'])
            ?? response()->json(FeeAccount::summary($student));
    }

    public function storePayment(Request $request, string $schoolSlug): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $data = $request->validate([
            'admission_no' => 'required|string|max:50',
            'phone' => 'required|string|max:30',
            'amount' => 'required|numeric|min:1|max:100000000',
            'method' => 'required|string|max:50',
            'bank' => 'nullable|string|max:20',   // a bank code (config/fees.php); else read from the method
            'reference' => 'required|string|max:100',
            'payment_date' => 'required|date|after:2020-01-01|before_or_equal:today',
            'payer_name' => 'nullable|string|max:120',
        ]);

        $student = $this->student($school, $data['admission_no']);
        if (! $student) {
            return response()->json(['code' => 'not_found', 'message' => 'No active student with this admission number.'], 404);
        }
        if ($problem = $this->phoneProblem($student, $data['phone'])) {
            return $problem;
        }

        $reference = trim($data['reference']);
        $duplicate = Payment::withoutGlobalScope('school')
            ->where('student_id', $student->id)
            ->whereRaw('LOWER(reference) = ?', [mb_strtolower($reference)])
            ->where('status', '!=', 'flagged')
            ->exists();
        if ($duplicate) {
            return response()->json([
                'code' => 'duplicate_reference',
                'message' => 'A payment with this reference is already recorded for this student.',
            ], 422);
        }

        $payment = Payment::create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'student_bill_id' => null,          // chosen when an accountant verifies it
            'class_id' => $student->class_id,
            'amount' => round((float) $data['amount'], 2),
            'payment_method' => $data['method'],
            // The bank's accountant verifies it (App\Support\FeeBanks).
            'bank' => \App\Support\FeeBanks::fromText($data['bank'] ?? null) ?? \App\Support\FeeBanks::fromText($data['method']),
            'reference' => $reference,
            'payment_date' => $data['payment_date'],
            'recorded_by' => null,
            'note' => 'Recorded by a parent on the school website.',
            'status' => 'pending',
            'source' => FeeAccount::SOURCE_WEBSITE,
            'applied' => false,
            'payer_name' => $data['payer_name'] ?? null,
            'payer_phone' => $data['phone'],
        ]);

        // The bank's accountant gets an SMS to verify it (SMS → Automatic SMS).
        if (\App\Services\ParentSms::enabled('accountant_alert', $school)) {
            \App\Services\ParentSms::afterResponse(fn (\App\Services\ParentSms $sms) => $sms->websitePaymentAlert($school, $payment));
        }

        Log::info('Website fee payment recorded', [
            'school' => $schoolSlug,
            'admission_no' => $student->admission_no,
            'payment_id' => $payment->id,
            'ip' => $request->ip(),
        ]);

        return response()->json(['payment_id' => $payment->id] + FeeAccount::summary($student), 201);
    }
}
