<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\School;
use App\Models\Student;
use App\Services\FeeAccount;
use App\Services\FeeExtras;
use App\Services\FeePlans;
use App\Services\ParentSms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Fees for the school's own website (continuing students). The website shows
 * parents their child's bills and lets them record bank payments; ShulePRO
 * keeps the record and its accountants verify each payment.
 *
 * routes/api.php has no tenant, so the school comes from the slug and every
 * query is scoped by hand. Both calls need the parent's phone: it must match
 * a number ShulePRO has for the student (FeeAccount / Student::feePhoneKeys).
 * Answers: 200/201 with the account, 404 unknown student, 422 with "code"
 * phone_mismatch, no_phone_on_record, duplicate_reference, already_paid or
 * validation, 429 with "code" too_many_attempts.
 */
class StudentFeesController extends Controller
{
    /**
     * Wrong phone numbers ShulePRO accepts for one student per day. The
     * website stops each student at 8 itself; this only matters if the API
     * key were ever used by someone else, now that the per-minute limits in
     * routes/api.php are high enough for every parent at once.
     */
    public const MAX_WRONG_PHONES_PER_STUDENT = 20;

    protected function student(School $school, string $admissionNo): ?Student
    {
        return Student::withoutGlobalScope('school')
            ->where('school_id', $school->id)
            ->where('admission_no', $admissionNo)
            ->where('status', 'active')
            ->first();
    }

    protected function phoneProblem(Student $student, string $phone): ?JsonResponse
    {
        if ($student->feePhoneKeys() === []) {
            return response()->json([
                'code' => 'no_phone_on_record',
                'message' => 'The school has no phone number for this student yet.',
            ], 422);
        }

        $limit = 'api-wrong-phone:'.$student->id;
        if (RateLimiter::tooManyAttempts($limit, self::MAX_WRONG_PHONES_PER_STUDENT)) {
            return response()->json([
                'code' => 'too_many_attempts',
                'message' => 'Too many wrong phone numbers for this student today.',
            ], 429);
        }

        if (! $student->matchesFeePhone($phone)) {
            RateLimiter::hit($limit, 86400);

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
            // The year of the website's fees pages: the answer then carries the fee plan.
            'year' => 'nullable|integer|min:2020|max:2100',
        ]);

        $student = $this->student($school, $data['admission_no']);
        if (! $student) {
            return response()->json(['code' => 'not_found', 'message' => 'No active student with this admission number.'], 404);
        }

        return $this->phoneProblem($student, $data['phone'])
            ?? response()->json(FeeAccount::summary($student) + ['pocket' => \App\Services\PocketMoney::summary($student)]
                + (isset($data['year']) ? ['fee_plan' => FeePlans::summary($student, (int) $data['year'])] : []));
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

    /**
     * The school bus and school shop a parent chose on the website for the
     * year (App\Services\FeeExtras). The website prices them from its own
     * lists and always sends both: uses_bus/uses_shop false removes one.
     */
    public function extras(Request $request, string $schoolSlug): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $data = $request->validate([
            'admission_no' => 'required|string|max:50',
            'phone' => 'required|string|max:30',
            'year' => 'required|integer|min:2020|max:2100',
            'uses_bus' => 'required|boolean',
            'uses_shop' => 'required|boolean',
            // Pocket money on the account; left out by older websites (nothing changes).
            'uses_pocket' => 'nullable|boolean',
            'pocket_amount' => 'nullable|required_if:uses_pocket,true,1|integer|min:1000|max:5000000',
            // The website's fees page, for the parent's SMS (left out by older websites).
            'view_url' => 'nullable|url|max:200',
            // First term only or the whole year (FeePlans); left out by older websites.
            'fee_plan' => 'nullable|in:term1,annual',
            // The school's fee notice, for the SMS while the year has no class bills yet.
            'notice_fees' => 'nullable|array',
            'notice_fees.term1' => 'nullable|integer|min:0|max:100000000',
            'notice_fees.term2' => 'nullable|integer|min:0|max:100000000',
        ]);
        $bus = $request->boolean('uses_bus') ? $request->validate([
            'bus' => 'required|array',
            'bus.route' => 'required|string|max:40',
            'bus.route_name' => 'required|string|max:120',
            'bus.plan' => 'required|string|max:30',
            'bus.plan_label' => 'required|string|max:80',
            'bus.trips' => 'required|integer|min:1|max:20',
            'bus.amount' => 'required|integer|min:1|max:5000000',
            'bus.pickup' => 'nullable|string|max:120',
        ])['bus'] : null;
        $items = $request->boolean('uses_shop') ? $request->validate([
            'shop' => 'required|array|min:1|max:60',
            'shop.*.code' => 'required|string|max:40|distinct',
            'shop.*.name' => 'required|string|max:120',
            'shop.*.price' => 'required|integer|min:1|max:1000000',
            'shop.*.quantity' => 'required|integer|min:1|max:50',
        ])['shop'] : null;

        $student = $this->student($school, $data['admission_no']);
        if (! $student) {
            return response()->json(['code' => 'not_found', 'message' => 'No active student with this admission number.'], 404);
        }
        if ($problem = $this->phoneProblem($student, $data['phone'])) {
            return $problem;
        }

        $year = (int) $data['year'];
        $plan = $data['fee_plan'] ?? null;
        if ($plan === FeePlans::TERM1 && ! FeePlans::canChooseTerm1($student, $year)) {
            return response()->json([
                'code' => 'already_paid',
                'locked' => ['second_term'],
                'message' => 'Money has been put on the second term\'s fees already: the school changes it.',
            ], 422);
        }
        $result = FeeExtras::set($student, $year, [
            'bus' => FeeExtras::busBill($year, $bus),
            'shop' => FeeExtras::shopBill($year, $items),
        ]);
        if ($result['ok'] && array_key_exists('uses_pocket', $data) && $data['uses_pocket'] !== null) {
            $result['changes']['pocket'] = FeeExtras::setPocket($student, $year, $request->boolean('uses_pocket') ? (int) $data['pocket_amount'] : null);
        }
        if ($result['ok'] && $plan) {
            $result['changes']['fee_plan'] = FeePlans::set($student, $year, $plan)['change'];
        }
        if (! $result['ok']) {
            return response()->json([
                'code' => 'already_paid',
                'locked' => $result['locked'],
                'message' => 'Money has been put on this bill already: the school changes it.',
            ], 422);
        }

        Log::info('Website bus/shop choice saved', [
            'school' => $schoolSlug,
            'admission_no' => $student->admission_no,
            'changes' => $result['changes'],
        ]);
        // The parent and the people told of new Form One bills hear of it (SMS → Automatic SMS).
        $changes = $result['changes'];
        $notice = array_map('intval', array_filter((array) ($data['notice_fees'] ?? []), fn ($v) => $v !== null));
        ParentSms::afterResponse(fn (ParentSms $sms) => $sms->extrasChosen($school, $student, $year, $changes, $data['phone'], $data['view_url'] ?? null, $notice));

        return response()->json(['changes' => $result['changes']] + FeeAccount::summary($student)
            + ['pocket' => \App\Services\PocketMoney::summary($student), 'fee_plan' => FeePlans::summary($student, $year)]);
    }
}
