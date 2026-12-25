<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PocketMoneyRequest;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentBill;
use App\Services\FeeAccount;
use App\Services\FeeExtras;
use App\Services\FormOneRegistrations;
use App\Services\ParentSms;
use App\Services\PocketMoney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Form One bills for the school's website (App\Services\FormOneRegistrations).
 * The website keeps the parent's side (the joining form, the private bill
 * link, "Find my bill"); ShulePRO keeps the student, the bills and the
 * payments, which the bank's accountants verify on Payments → Review.
 *
 * No tenant here: the school comes from the slug. The website identifies the
 * parent itself (private link or phone number), so these calls take the
 * website's bill reference. Answers: 200/201 with the bill, 404 not_found,
 * 422 with "code" duplicate_reference, already_paid or no_fees, or
 * validation errors.
 */
class FormOneController extends Controller
{
    /** The intake year's Form One fees, for the joining form's totals. */
    public function fees(Request $request, string $schoolSlug): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $year = (int) $request->validate(['year' => 'required|integer|min:2020|max:2100'])['year'];

        return response()->json(FormOneRegistrations::feeList($school, $year));
    }

    /**
     * Create or update a registration from the joining form. The website's
     * move of its existing bills sends "payments" too: each is copied once
     * (by the website's payment number) with the state it had there.
     */
    public function save(Request $request, string $schoolSlug): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $data = $request->validate([
            'reference' => 'required|string|max:40',
            'intake_year' => 'required|integer|min:2020|max:2100',
            'student' => 'required|array',
            'student.first_name' => 'nullable|string|max:80',
            'student.middle_name' => 'nullable|string|max:80',
            'student.last_name' => 'nullable|string|max:80',
            'student.full_name' => 'required_without:student.first_name|nullable|string|max:200',
            'student.gender' => 'required|string|max:20',
            // The website's first bills did not ask for it: the school adds it when admitting.
            'student.date_of_birth' => 'nullable|date',
            'student.birth_region' => 'nullable|string|max:80',
            'student.religion' => 'nullable|string|max:80',
            'father' => 'nullable|array',
            'father.name' => 'nullable|string|max:150',
            'father.phone' => 'nullable|string|max:30',
            'father.occupation' => 'nullable|string|max:120',
            'mother' => 'nullable|array',
            'mother.name' => 'nullable|string|max:150',
            'mother.phone' => 'nullable|string|max:30',
            'mother.occupation' => 'nullable|string|max:120',
            'custodian' => 'required|array',
            'custodian.name' => 'required|string|max:150',
            'custodian.relationship' => 'nullable|string|max:60',
            'custodian.phone' => 'required|string|max:30',
            'custodian.email' => 'nullable|string|max:150',
            'custodian.occupation' => 'nullable|string|max:120',
            'address' => 'nullable|array',
            'address.region' => 'nullable|string|max:80',
            'address.district' => 'nullable|string|max:80',
            'address.street' => 'nullable|string|max:150',
            'address.po_box' => 'nullable|string|max:60',
            // Details older bills had (primary school, health notes...), kept as they were.
            'previous' => 'nullable|array',
            'previous.*' => 'nullable|string|max:2000',
            'notes' => 'nullable|string|max:5000',
            'fee_plan' => 'nullable|in:term1,annual',
            'language' => 'nullable|in:en,sw',
            'submitted_at' => 'nullable|date',
            'bill_url' => 'nullable|url|max:500',
            'bus' => 'nullable|array',
            'bus.route' => 'required_with:bus|string|max:40',
            'bus.route_name' => 'required_with:bus|string|max:120',
            'bus.plan' => 'required_with:bus|string|max:30',
            'bus.plan_label' => 'required_with:bus|string|max:80',
            'bus.trips' => 'required_with:bus|integer|min:1|max:20',
            'bus.amount' => 'required_with:bus|integer|min:1|max:5000000',
            'bus.pickup' => 'nullable|string|max:120',
            'shop' => 'nullable|array|max:60',
            'shop.*.code' => 'required|string|max:40|distinct',
            'shop.*.name' => 'required|string|max:120',
            'shop.*.price' => 'required|integer|min:1|max:1000000',
            'shop.*.quantity' => 'required|integer|min:1|max:50',
            'pocket_amount' => 'nullable|integer|min:0|max:5000000',
            // Moving the website's existing bills: their payments and pocket money already sent.
            'payments' => 'nullable|array|max:200',
            'payments.*.external_id' => 'required|string|max:60',
            'payments.*.amount' => 'required|numeric|min:1|max:100000000',
            'payments.*.method' => 'required|string|max:50',
            'payments.*.bank' => 'nullable|string|max:20',
            'payments.*.reference' => 'required|string|max:100',
            'payments.*.payment_date' => 'required|date',
            'payments.*.status' => 'required|in:pending,verified,rejected',
            'payments.*.review_note' => 'nullable|string|max:500',
            'payments.*.reviewed_by' => 'nullable|string|max:120',
            'payments.*.reviewed_at' => 'nullable|date',
            'payments.*.slip_url' => 'nullable|url|max:500',
            'payments.*.payer_name' => 'nullable|string|max:120',
            'payments.*.payer_phone' => 'nullable|string|max:30',
            'pocket_sent' => 'nullable|integer|min:0|max:100000000',
            // A bill the parent has just made (not one moved or edited): text the
            // parent and the staff chosen under SMS → Automatic SMS, with the
            // website's "Find my bill" link.
            'notify' => 'nullable|boolean',
            'find_url' => 'nullable|url|max:300',
        ]);

        if (! $request->has('pocket_amount')) {
            unset($data['pocket_amount']);
        }

        // Deleted by the school: never made again from the website's copy.
        if (FormOneRegistrations::deleted($school, $data['reference'])) {
            return $this->missing($school, $data['reference']);
        }

        // A bill without the school's fees would be wrong (and a moved
        // payment would turn into credit), so the year's Form One fees come first.
        if (FormOneRegistrations::fees($school, (int) $data['intake_year'])->isEmpty()) {
            return response()->json([
                'code' => 'no_fees',
                'message' => 'ShulePRO has no Form One fees for '.$data['intake_year'].' yet: create the academic year '.$data['intake_year']
                    .' and its fees under Fees & Payments → Class Bills, ticking "Form One fee for new students".',
            ], 422);
        }

        $result = DB::transaction(function () use ($school, $data) {
            $result = FormOneRegistrations::save($school, $data);
            $student = $result['student'];

            // Notices the website sent to the cashier before the bill was here.
            PocketMoneyRequest::withoutGlobalScope('school')
                ->where('school_id', $school->id)
                ->where('form_one_reference', $data['reference'])
                ->whereNull('student_id')
                ->update(['student_id' => $student->id]);

            if (! empty($data['payments'])) {
                $result['moved'] = $this->movePayments($student, $data['payments'], (int) ($data['pocket_sent'] ?? 0));
            }

            return $result;
        });

        $student = $result['student'];
        if ($result['created'] && ! empty($data['notify']) && empty($data['payments'])) {
            ParentSms::afterResponse(fn (ParentSms $sms) => $sms->formOneRegistered($school, $student->fresh(), $data['find_url'] ?? null));
        }
        Log::info('Website Form One registration saved', [
            'school' => $schoolSlug,
            'reference' => $data['reference'],
            'student_id' => $student->id,
            'created' => $result['created'],
            'moved_payments' => $result['moved'] ?? 0,
        ]);

        return response()->json([
            'created' => $result['created'],
            'locked' => $result['locked'],
            'moved_payments' => $result['moved'] ?? 0,
        ] + FormOneRegistrations::summary($student), $result['created'] ? 201 : 200);
    }

    public function show(string $schoolSlug, string $reference): JsonResponse
    {
        $student = FormOneRegistrations::find(School::resolveBySlug($schoolSlug), $reference);

        return $student
            ? response()->json(FormOneRegistrations::summary($student))
            : $this->missing(School::resolveBySlug($schoolSlug), $reference);
    }

    /**
     * The school website deletes a bill made by mistake or for a test: the
     * registration goes with its bills and payments (FormOneRegistrations::delete).
     * Deleting one already deleted answers the same.
     */
    public function destroy(Request $request, string $schoolSlug, string $reference): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $by = $request->validate(['by' => 'nullable|string|max:120'])['by'] ?? null;

        $student = FormOneRegistrations::find($school, $reference);
        if (! $student) {
            return FormOneRegistrations::deleted($school, $reference)
                ? response()->json(['deleted' => true, 'payments' => 0, 'paid' => 0, 'bills' => 0])
                : $this->missing($school, $reference);
        }

        $result = FormOneRegistrations::delete($student, trim('School website '.($by ? "({$by})" : '')));
        Log::info('Website Form One registration deleted', ['school' => $schoolSlug, 'reference' => $reference, 'student_id' => $student->id, 'by' => $by] + $result);

        return response()->json(['deleted' => true] + $result);
    }

    /** 410 "deleted" for a registration the school deleted, else 404 "not_found". */
    private function missing(School $school, string $reference): JsonResponse
    {
        $deleted = FormOneRegistrations::deleted($school, $reference);

        return $deleted
            ? response()->json([
                'code' => 'deleted',
                'message' => 'The school deleted this Form One registration'.(! empty($deleted->registration['deleted_at']) ? ' on '.$deleted->registration['deleted_at'] : '').'.',
            ], 410)
            : response()->json(['code' => 'not_found', 'message' => 'No Form One registration with this reference.'], 404);
    }

    /** A bank payment the parent recorded on the bill page: it waits for the bank's accountant. */
    public function storePayment(Request $request, string $schoolSlug, string $reference): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $data = $request->validate([
            'amount' => 'required|numeric|min:1|max:100000000',
            'method' => 'required|string|max:50',
            'bank' => 'nullable|string|max:20',
            'reference' => 'required|string|max:100',
            'payment_date' => 'required|date|after:2020-01-01|before_or_equal:today',
            'payer_name' => 'nullable|string|max:120',
            'payer_phone' => 'nullable|string|max:30',
            'slip_url' => 'nullable|url|max:500',
            'external_id' => 'nullable|string|max:60',
        ]);

        $student = FormOneRegistrations::find($school, $reference);
        if (! $student) {
            return $this->missing($school, $reference);
        }
        if (FormOneRegistrations::duplicateReference($student, $data['reference'])) {
            return response()->json([
                'code' => 'duplicate_reference',
                'message' => 'A payment with this reference is already recorded for this student.',
            ], 422);
        }

        $payment = FormOneRegistrations::recordPayment($student, $data);

        if (ParentSms::enabled('accountant_alert', $school)) {
            ParentSms::afterResponse(fn (ParentSms $sms) => $sms->websitePaymentAlert($school, $payment));
        }

        Log::info('Website Form One payment recorded', ['school' => $schoolSlug, 'reference' => $reference, 'payment_id' => $payment->id, 'ip' => $request->ip()]);

        return response()->json(['payment_id' => $payment->id] + FormOneRegistrations::summary($student), 201);
    }

    /** First term only or whole year: the parent adds the second term, or the school changes the plan. */
    public function plan(Request $request, string $schoolSlug, string $reference): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $data = $request->validate([
            'fee_plan' => 'required|in:term1,annual',
            // The school changed it (not the parent): the parent is texted the new total.
            'notify' => 'nullable|boolean',
            'find_url' => 'nullable|url|max:300',
        ]);
        $plan = $data['fee_plan'];

        $student = FormOneRegistrations::find($school, $reference);
        if (! $student) {
            return $this->missing($school, $reference);
        }

        $year = (int) ($student->registration['intake_year'] ?? 0);
        $result = DB::transaction(function () use ($student, $year, $plan) {
            $result = FormOneRegistrations::applyFees($student, $year, $plan);
            if (! $result['locked']) {
                $student->forceFill(['registration' => array_merge((array) $student->registration, ['fee_plan' => $plan])])->save();
                FeeAccount::useCredit($student);
            }

            return $result;
        });

        if ($result['locked']) {
            return response()->json([
                'code' => 'already_paid',
                'locked' => $result['locked'],
                'message' => 'Money has been put on the second-term fees already: the school changes the plan.',
            ] + FormOneRegistrations::summary($student->fresh()), 422);
        }

        $changed = $result['added'] + $result['removed'] > 0;
        $sms = null;
        if ($changed && ! empty($data['notify'])) {
            $sms = ParentSms::formOneState($school, $student, 'form_one_changed');
            if ($sms === 'queued') {
                ParentSms::afterResponse(fn (ParentSms $texts) => $texts->formOneChanged($school, $student->fresh(), $data['find_url'] ?? null));
            }
        }

        return response()->json(['changed' => $changed, 'sms' => $sms] + FormOneRegistrations::summary($student->fresh()));
    }

    /**
     * Staff wrote a message to the parent on the website's bill page: the
     * parent gets it by SMS when "Message on a Form One bill" is switched on.
     * The answer says whether it goes out ("queued") or why not.
     */
    public function message(Request $request, string $schoolSlug, string $reference): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);
        $data = $request->validate([
            'message' => 'required|string|max:1000',
            'find_url' => 'nullable|url|max:300',
        ]);

        $student = FormOneRegistrations::find($school, $reference);
        if (! $student) {
            return $this->missing($school, $reference);
        }

        $sms = ParentSms::formOneState($school, $student, 'form_one_message');
        if ($sms === 'queued') {
            ParentSms::afterResponse(fn (ParentSms $texts) => $texts->formOneMessage($school, $student, $data['message'], $data['find_url'] ?? null));
        }

        return response()->json(['sms' => $sms]);
    }

    /**
     * Copy the website's payments of one bill: verified ones are added to the
     * bills at once (no SMS: the parent was told then), rejected ones are
     * kept as not accepted, the rest wait for the bank's accountant.
     */
    private function movePayments(Student $student, array $payments, int $pocketSent): int
    {
        $known = Payment::withoutGlobalScope('school')->where('student_id', $student->id)
            ->whereNotNull('external_id')->pluck('external_id')->flip();
        $moved = 0;
        $pocketBefore = $this->pocketPaid($student);

        PocketMoney::$billNotices = false;
        try {
            foreach (collect($payments)->sortBy(fn ($p) => [$p['payment_date'], $p['external_id']]) as $p) {
                if (isset($known[$p['external_id']])) {
                    continue;
                }
                $who = trim(($p['reviewed_by'] ?? '').(! empty($p['reviewed_at']) ? ' on '.substr($p['reviewed_at'], 0, 10) : ''));
                $payment = FormOneRegistrations::recordPayment($student, $p + [
                    'note' => 'Recorded by a parent on the school website (Form One); moved from the website'
                        .($p['status'] === 'verified' ? ', where it was verified'.($who ? ' by '.$who : '') : '')
                        .($p['status'] === 'rejected' ? ', where it was not accepted'.(! empty($p['review_note']) ? ': '.$p['review_note'] : '') : '')
                        .'.',
                ]);

                if ($p['status'] === 'verified') {
                    FeeAccount::applyWebsitePayment($payment, null);
                } elseif ($p['status'] === 'rejected') {
                    $payment->forceFill(['status' => 'flagged'])->save();
                }
                $moved++;
            }
        } finally {
            PocketMoney::$billNotices = true;
        }

        // Pocket money on the bill reaches the cashier once: what the website
        // had not sent yet becomes a notice now.
        $newOnBill = round($this->pocketPaid($student) - $pocketBefore, 2);
        $toSend = round($newOnBill - max(0, $pocketSent - $pocketBefore), 2);
        $bill = StudentBill::withoutGlobalScope('school')->where('student_id', $student->id)
            ->where('category', FeeExtras::POCKET)->orderByDesc('id')->first();
        if ($toSend > 0 && $bill) {
            PocketMoney::billPaid($bill, 0, $toSend);
        }

        return $moved;
    }

    private function pocketPaid(Student $student): float
    {
        return (float) StudentBill::withoutGlobalScope('school')->where('student_id', $student->id)
            ->where('category', FeeExtras::POCKET)->sum('amount_paid');
    }
}
