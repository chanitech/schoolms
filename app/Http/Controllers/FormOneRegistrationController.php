<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Services\FeeAccount;
use App\Services\FormOneRegistrations;
use App\Services\ParentSms;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Students Management → Form One registrations: the joining forms parents
 * filled on the school website (App\Services\FormOneRegistrations). The
 * school checks and corrects the details, sees the bill and payments, and
 * admits each student when they report, which gives the class and the
 * admission number.
 */
class FormOneRegistrationController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:view students');
        $this->middleware('permission:edit students')->only(['edit', 'update', 'admitForm', 'admit']);
        $this->middleware('permission:delete students')->only(['destroy']);
    }

    /**
     * Delete a registration made by mistake or for a test, with its bills and
     * payments. The reference must be typed to confirm. The website removes
     * its own copy the next time it asks about it.
     */
    public function destroy(Request $request, int $id)
    {
        $student = $this->registration($id);
        $request->validate([
            'confirm_reference' => ['required', 'string', Rule::in([$student->form_one_reference])],
        ], [
            'confirm_reference.in' => 'Type the reference exactly as shown to delete this registration.',
        ]);

        $name = $student->full_name ?? trim("{$student->first_name} {$student->last_name}");
        $result = FormOneRegistrations::delete($student, (string) ($request->user()?->name ?: 'ShulePRO'));
        \Illuminate\Support\Facades\Log::info('Form One registration deleted', [
            'reference' => $student->form_one_reference, 'student_id' => $student->id, 'by' => $request->user()?->id,
        ] + $result);

        $message = "Registration {$student->form_one_reference} ({$name}) deleted";
        if ($result['payments'] > 0) {
            $message .= " with its {$result['payments']} ".($result['payments'] === 1 ? 'payment' : 'payments');
        }

        return redirect()->route('form-one.registrations.index', ['year' => $student->registration['intake_year'] ?? null])
            ->with('success', $message.'. The school website removes its copy of the bill the next time it is opened.');
    }

    private function registration(int $id): Student
    {
        $student = Student::withoutGlobalScope('admitted')->whereNotNull('form_one_reference')->findOrFail($id);
        $student->load(['guardian', 'class', 'academicSession']);

        return $student;
    }

    public function index(Request $request)
    {
        $years = Student::withoutGlobalScope('admitted')->whereNotNull('form_one_reference')
            ->get(['registration'])->map(fn ($s) => (int) ($s->registration['intake_year'] ?? 0))
            ->filter()->unique()->sortDesc()->values();
        $year = (int) ($request->input('year') ?: ($years->first() ?? now()->year + 1));
        $status = in_array($request->input('status'), ['registered', 'admitted', 'all'], true) ? $request->input('status') : 'registered';

        $query = Student::withoutGlobalScope('admitted')
            ->whereNotNull('form_one_reference')
            ->where('registration->intake_year', $year)
            ->with(['guardian', 'class'])
            ->withSum(['studentBills as billed' => fn ($q) => $q->withoutGlobalScope('school')], 'total_amount')
            ->withSum(['studentBills as owing' => fn ($q) => $q->withoutGlobalScope('school')], 'balance')
            ->withCount(['payments as waiting' => fn ($q) => $q->withoutGlobalScope('school')->where('status', 'pending')->where('applied', false)]);

        match ($status) {
            'registered' => $query->where('status', Student::STATUS_REGISTERED),
            'admitted' => $query->where('status', '!=', Student::STATUS_REGISTERED),
            default => null,
        };
        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('middle_name', 'like', "%{$search}%")
                    ->orWhere('form_one_reference', 'like', "%{$search}%")
                    ->orWhere('admission_no', 'like', "%{$search}%")
                    ->orWhereHas('guardian', fn ($g) => $g->where('phone', 'like', '%'.substr(preg_replace('/\D+/', '', $search), -9).'%')->where('phone', '!=', ''));
            });
        }
        if ($request->input('paid') === 'full') {
            $query->whereHas('studentBills')->whereDoesntHave('studentBills', fn ($q) => $q->where('balance', '>', 0));
        } elseif ($request->input('paid') === 'waiting') {
            $query->whereHas('payments', fn ($q) => $q->where('status', 'pending')->where('applied', false));
        }

        $registrations = $query->orderBy('created_at', 'desc')->paginate(30)->withQueryString();

        $counts = Student::withoutGlobalScope('admitted')->whereNotNull('form_one_reference')
            ->where('registration->intake_year', $year)
            ->selectRaw("SUM(status = 'registered') as registered, SUM(status != 'registered') as admitted, COUNT(*) as total")
            ->first();

        // Without the year's Form One fees the website cannot send its registrations here.
        $fees = FormOneRegistrations::feeList(app('currentSchool'), $year);

        return view('form-one.index', compact('registrations', 'years', 'year', 'status', 'counts', 'fees'));
    }

    public function show(int $id)
    {
        $student = $this->registration($id);
        $summary = FormOneRegistrations::summary($student);
        $payments = Payment::withoutGlobalScope('school')->where('student_id', $student->id)
            ->with('verifiedBy')->orderByDesc('payment_date')->orderByDesc('id')->get();

        return view('form-one.show', compact('student', 'summary', 'payments'));
    }

    public function edit(int $id)
    {
        $student = $this->registration($id);

        return view('form-one.edit', compact('student'));
    }

    /** The school corrects the joining form's details; the website does not overwrite them afterwards. */
    public function update(Request $request, int $id)
    {
        $student = $this->registration($id);
        $data = $request->validate([
            'first_name' => 'required|string|max:80',
            'middle_name' => 'nullable|string|max:80',
            'last_name' => 'required|string|max:80',
            'gender' => 'required|in:male,female',
            'date_of_birth' => 'required|date|before:today',
            'birth_region' => 'nullable|string|max:80',
            'religion' => 'nullable|string|max:80',
            'father.name' => 'nullable|string|max:150',
            'father.phone' => 'nullable|string|max:30',
            'father.occupation' => 'nullable|string|max:120',
            'mother.name' => 'nullable|string|max:150',
            'mother.phone' => 'nullable|string|max:30',
            'mother.occupation' => 'nullable|string|max:120',
            'custodian.name' => 'required|string|max:150',
            'custodian.relationship' => 'nullable|string|max:60',
            'custodian.email' => 'nullable|email|max:150',
            'address.region' => 'nullable|string|max:80',
            'address.district' => 'nullable|string|max:80',
            'address.street' => 'nullable|string|max:150',
            'address.po_box' => 'nullable|string|max:60',
            'notes' => 'nullable|string|max:2000',
        ]);

        $registration = (array) $student->registration;
        foreach (['father', 'mother', 'address'] as $part) {
            $registration[$part] = array_filter((array) ($data[$part] ?? [])) ?: null;
        }
        // The custodian's phone finds the bill on the website, so it stays as registered.
        $registration['custodian'] = array_filter(array_merge((array) ($registration['custodian'] ?? []), (array) $data['custodian']));
        $registration['birth_region'] = $data['birth_region'] ?? null;
        $registration['religion'] = $data['religion'] ?? null;
        $registration['notes'] = $data['notes'] ?? null;
        $registration['edited_by'] = $request->user()->name;
        $registration['edited_at'] = now()->toDateTimeString();

        $student->forceFill([
            'first_name' => $data['first_name'],
            'middle_name' => $data['middle_name'] ?? null,
            'last_name' => $data['last_name'],
            'gender' => $data['gender'],
            'date_of_birth' => $data['date_of_birth'],
            'registration' => array_filter($registration, fn ($v) => $v !== null && $v !== ''),
        ])->save();

        return redirect()->route('form-one.registrations.show', $student->id)->with('success', 'Details saved. The school website keeps showing the parent their bill; these corrections stay even if the parent sends the form again.');
    }

    public function admitForm(int $id)
    {
        $student = $this->registration($id);
        abort_unless($student->isRegistration(), 404);
        $year = (int) ($student->registration['intake_year'] ?? 0);

        $classes = SchoolClass::orderBy('level')->orderBy('name')->get();
        $formOneClassId = FormOneRegistrations::formOneClassId($student)
            ?? $classes->first(fn ($c) => preg_match('/\b(form\s*(1|one|i)|kidato\s*cha\s*kwanza)\b/i', $c->name))?->id;
        $suggested = FormOneRegistrations::suggestAdmissionNo(app('currentSchool'), $year);
        $summary = FeeAccount::summary($student);

        return view('form-one.admit', compact('student', 'classes', 'formOneClassId', 'suggested', 'summary'));
    }

    public function admit(Request $request, int $id)
    {
        $student = $this->registration($id);
        abort_unless($student->isRegistration(), 404);
        $schoolId = app('currentSchool')->id;

        $data = $request->validate([
            'class_id' => ['required', Rule::exists('school_classes', 'id')->where('school_id', $schoolId)],
            'admission_no' => ['required', 'string', 'max:50', Rule::unique('students', 'admission_no')->where('school_id', $schoolId)],
            'admission_date' => 'required|date',
            // Registrations moved from the website's first bills may have none: every admitted student needs one.
            'date_of_birth' => [$student->date_of_birth ? 'nullable' : 'required', 'date', 'before:today'],
        ], [], ['admission_no' => 'admission number', 'class_id' => 'class', 'date_of_birth' => 'date of birth']);

        FormOneRegistrations::admit($student, SchoolClass::findOrFail($data['class_id']), $data['admission_no'], $data['admission_date'], $data['date_of_birth'] ?? null);
        // The parent and the chosen staff (SMS → Automatic SMS) are told, after the page is sent.
        $by = $request->user();
        ParentSms::afterResponse(fn (ParentSms $sms) => $sms->studentAdmitted($student->fresh(), $by));

        return redirect()->route('form-one.registrations.show', $student->id)
            ->with('success', $student->full_name.' admitted to '.$student->fresh('class')->class?->name.' with admission number '.$data['admission_no'].'. The student is now in the class lists; the bills and payments stay on the account.');
    }
}
