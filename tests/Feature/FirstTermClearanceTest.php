<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Bill;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\FeeAccount;
use App\Services\FirstTermClearance;
use App\Services\FormOneRegistrations;
use App\Services\ParentSms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Cleared to report: once a student's first-term fees of the year and any
 * older debt are paid, a Form One registration is admitted and everyone
 * else is marked cleared, in every class.
 */
class FirstTermClearanceTest extends TestCase
{
    use RefreshDatabase;

    private string $apiKey = 'test-public-key';
    private School $school;
    private SchoolClass $form1a;
    private SchoolClass $form1b;
    private SchoolClass $form2;
    private AcademicSession $y2026;
    private AcademicSession $y2027;
    private User $treasurer;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config([
            'services.public_api.key' => $this->apiKey,
            'services.beem.api_key' => 'test-key',
            'services.beem.secret_key' => 'test-secret',
            'services.beem.sender_id' => 'KASS',
        ]);
        Http::fake(['apisms.beem.africa/*' => Http::response(['successful' => true, 'request_id' => 77, 'code' => 100, 'message' => 'Message Submitted Successfully'])]);

        $this->school = School::create(['name' => 'Kitungwa Adventist Secondary School', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);

        $this->form1a = $this->schoolClass('Form 1 A', '1');
        $this->form1b = $this->schoolClass('Form 1 B', '1');
        $this->form2 = $this->schoolClass('Form 2', '2');
        $this->y2026 = AcademicSession::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => '2026', 'start_date' => '2026-01-05', 'end_date' => '2026-12-04', 'is_current' => true]);
        $this->y2027 = AcademicSession::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => '2027', 'start_date' => '2027-01-11', 'end_date' => '2027-12-03', 'is_current' => false]);

        // The NMB accountant verifies NMB payments.
        $role = Role::findOrCreate('accountant', 'web');
        foreach (['view payments', 'record payments', 'verify payments', 'flag payments', 'view students', 'edit students', 'send sms'] as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->treasurer = User::factory()->create(['school_id' => $this->school->id, 'name' => 'Suzana Mollel', 'fee_bank' => 'nmb']);
        $this->treasurer->assignRole($role);
    }

    private function schoolClass(string $name, string $level): SchoolClass
    {
        return SchoolClass::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => $name, 'level' => $level, 'section' => substr($name, -1), 'capacity' => 100]);
    }

    private function classBill(SchoolClass $class, AcademicSession $session, string $title, float $amount, array $extra = []): Bill
    {
        return Bill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'title' => $title, 'amount' => $amount, 'class_id' => $class->id,
            'academic_session_id' => $session->id, 'due_date' => $session->start_date,
        ] + $extra);
    }

    private function student(string $adm, string $first, string $last, SchoolClass $class, string $phone = '0754123456'): Student
    {
        $guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => $phone, 'first_name' => 'Mama', 'last_name' => $last]);

        return Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => $adm, 'class_id' => $class->id,
            'first_name' => $first, 'middle_name' => null, 'last_name' => $last,
            'academic_session_id' => null, 'guardian_id' => $guardian->id, 'phone' => null, 'status' => 'active',
        ]);
    }

    private function give(Student $student, ?Bill $bill, float $amount, array $extra = []): StudentBill
    {
        return StudentBill::withoutGlobalScope('school')->create($extra + [
            'school_id' => $this->school->id, 'student_id' => $student->id, 'bill_id' => $bill?->id,
            'total_amount' => $amount, 'amount_paid' => 0, 'balance' => $amount, 'status' => 'unpaid', 'due_date' => $bill?->due_date,
        ]);
    }

    private function websitePayment(Student $student, float $amount, string $reference): Payment
    {
        return Payment::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'student_id' => $student->id, 'student_bill_id' => null,
            'class_id' => $student->class_id, 'amount' => $amount, 'payment_method' => 'NMB Bank', 'bank' => 'nmb',
            'reference' => $reference, 'payment_date' => now(), 'status' => 'pending',
            'source' => FeeAccount::SOURCE_WEBSITE, 'applied' => false,
        ]);
    }

    private function verify(Payment $payment): void
    {
        $this->actingAs($this->treasurer)->post(route('finance.payments.verify', $payment))->assertRedirect();
    }

    private function texts(): array
    {
        return Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send'))->map(fn ($pair) => [
            'to' => collect($pair[0]['recipients'])->pluck('dest_addr')->implode(','),
            'message' => $pair[0]['message'],
        ])->values()->all();
    }

    private function register(array $student = []): Student
    {
        $this->postJson('/api/public/form-one/kitungwa/registrations', [
            'reference' => 'F1-2027-AB12CD',
            'intake_year' => 2027,
            'student' => $student + ['first_name' => 'Neema', 'last_name' => 'Mwakalinga', 'gender' => 'female', 'date_of_birth' => '2013-04-02', 'birth_region' => 'Mbeya', 'religion' => 'SDA'],
            'custodian' => ['name' => 'Rehema Mwakalinga', 'relationship' => 'Mother', 'phone' => '+255 754 123 456'],
            'address' => ['region' => 'Mbeya'],
            'fee_plan' => 'annual',
            'language' => 'sw',
            'shop' => [['code' => 'viatu', 'name' => 'Viatu', 'price' => 40000, 'quantity' => 1]],
        ], ['X-API-Key' => $this->apiKey])->assertCreated();

        return FormOneRegistrations::find($this->school, 'F1-2027-AB12CD');
    }

    public function test_a_form_one_registration_that_pays_the_first_term_is_admitted_with_the_next_number(): void
    {
        $this->school->update(['sms_settings' => ['receipt' => true, 'admitted' => true, 'admitted_staff' => true, 'admitted_roles' => ['Second Master'], 'language' => 'sw', 'signature' => 'Kitungwa Sec']]);
        Role::findOrCreate('Second Master', 'web');
        User::factory()->create(['school_id' => $this->school->id, 'phone' => '0713 000 111', 'name' => 'Daudi Mollel'])->assignRole('Second Master');

        $this->classBill($this->form1a, $this->y2027, 'School Fees Term 1', 1380000, ['for_new_students' => true, 'term' => 1]);
        $this->classBill($this->form1a, $this->y2027, 'School Fees Term 2', 1200000, ['for_new_students' => true, 'term' => 2]);
        // The school's series: the next number is KASS/2027/0002. Form 1 A already has a student, so 1 B is chosen.
        $this->student('KASS/2027/0001', 'Juma', 'Hassan', $this->form1a, '0713999888');

        $student = $this->register();
        $this->assertTrue($student->isRegistration());

        // Part of the first term: still a registration.
        $this->verify($this->websitePayment($student, 1000000, 'NMB-1'));
        $this->assertTrue($student->fresh()->isRegistration());
        $this->assertSame(380000.0, FirstTermClearance::status($student->fresh())['remaining']);

        // The rest of the first term (the second term and the shop still unpaid): admitted.
        Http::fake(['apisms.beem.africa/*' => Http::response(['successful' => true, 'request_id' => 78, 'code' => 100, 'message' => 'Message Submitted Successfully'])]);
        $this->verify($this->websitePayment($student, 380000, 'NMB-2'));

        $student = Student::withoutGlobalScopes()->find($student->id);
        $this->assertFalse($student->isRegistration());
        $this->assertSame('KASS/2027/0002', $student->admission_no);
        $this->assertSame($this->form1b->id, $student->class_id);
        $this->assertSame(2027, (int) $student->cleared_for_year);
        $enrollment = Enrollment::withoutGlobalScope('school')->where('student_id', $student->id)->sole();
        $this->assertSame($this->y2027->id, $enrollment->academic_session_id);
        $this->assertSame($this->form1b->id, $enrollment->class_id);

        // One SMS to the parent (the admission, in place of the receipt) and one to the second master.
        $texts = collect($this->texts());
        $this->assertSame(['255754123456', '255713000111'], $texts->pluck('to')->all());
        $this->assertSame('Mpendwa mzazi, hongera! Neema Mwakalinga amepokelewa rasmi Form 1 B, namba ya usajili KASS/2027/0002. Karibu sana Kitungwa Sec!', $texts[0]['message']);
        $this->assertSame('Mwanafunzi mpya: Neema Mwakalinga (KASS/2027/0002) amepokelewa Form 1 B baada ya kulipa muhula wa kwanza. Kidato cha Kwanza 2027: 1/1.', $texts[1]['message']);

        // The admission SMS told the parent: no "cleared to report" SMS on top of it.
        $this->school->update(['sms_settings' => $this->school->fresh()->sms_settings + ['cleared_parent' => true]]);
        $this->travel(11)->minutes();
        $this->assertSame(0, ParentSms::tellClearedIfDue($this->school->fresh()));
        $this->assertCount(2, $this->texts());
        $this->travelBack();

        // The website sees it.
        $this->getJson('/api/public/form-one/kitungwa/registrations/F1-2027-AB12CD', ['X-API-Key' => $this->apiKey])->assertOk()
            ->assertJsonPath('registration.status', 'admitted')
            ->assertJsonPath('registration.admission_no', 'KASS/2027/0002')
            ->assertJsonPath('registration.class', 'Form 1 B')
            ->assertJsonPath('registration.first_term_remaining', 0);
    }

    public function test_a_paid_registration_without_a_birth_date_waits_for_the_office(): void
    {
        $this->classBill($this->form1a, $this->y2027, 'School Fees Term 1', 1380000, ['for_new_students' => true, 'term' => 1]);
        $this->student('KASS/2027/0001', 'Juma', 'Hassan', $this->form1a);
        $student = $this->register(['date_of_birth' => null]);

        $this->verify($this->websitePayment($student, 1380000, 'NMB-1'));
        $this->assertTrue($student->fresh()->isRegistration());

        $this->actingAs($this->treasurer)->post(route('clearance.check'))
            ->assertSessionHas('success', 'Checked: 1 paid Form One registration needs to be admitted by hand (see Form One registrations).');
    }

    public function test_a_continuing_student_is_cleared_once_the_old_debt_and_the_first_term_are_paid(): void
    {
        $this->school->update(['sms_settings' => ['receipt' => true, 'language' => 'sw', 'signature' => 'Kitungwa Sec']]);
        $student = $this->student('KASS/2025/0040', 'Asha', 'Mussa', $this->form2);
        $this->give($student, null, 100000, ['carried_from_year' => 2026, 'notes' => 'Balance brought forward from 2026']);
        // No term set: the titles say which term.
        $this->give($student, $this->classBill($this->form2, $this->y2027, 'School Fees Term 1', 900000), 900000);
        $this->give($student, $this->classBill($this->form2, $this->y2027, 'School Fees Term 2', 800000), 800000);
        $this->give($student, null, 120000, ['category' => 'bus', 'notes' => 'School bus 2027']);

        $this->assertSame(['year' => 2027, 'has_fees' => true, 'first_term' => 900000.0, 'debt' => 100000.0, 'required' => 1000000.0, 'remaining' => 1000000.0, 'cleared' => false], FirstTermClearance::status($student));

        // 900,000 pays the debt first, then 800,000 of the first term: not yet.
        $this->verify($this->websitePayment($student, 900000, 'NMB-1'));
        $this->assertNull($student->fresh()->cleared_for_year);
        $this->assertStringNotContainsString('kuripoti', $this->texts()[0]['message']);

        // The last 100,000: cleared, and the receipt says so (the second term and the bus do not count).
        Http::fake(['apisms.beem.africa/*' => Http::response(['successful' => true, 'request_id' => 78, 'code' => 100, 'message' => 'Message Submitted Successfully'])]);
        $payment = $this->websitePayment($student, 100000, 'NMB-2');
        $this->verify($payment);
        $this->assertSame(2027, (int) $student->fresh()->cleared_for_year);
        $texts = $this->texts();
        $this->assertCount(1, $texts);
        $this->assertSame('Mpendwa mzazi, tumepokea TZS 100,000 kwa Asha Mussa. Ada ya muhula wa kwanza 2027 imekamilika; anakaribishwa kuripoti Form 2. Risiti #'.str_pad($payment->fresh()->id, 5, '0', STR_PAD_LEFT).'. Kitungwa Sec', $texts[0]['message']);
        $this->assertLessThanOrEqual(160, mb_strlen($texts[0]['message']));

        // The website's fees lookup carries it.
        $this->postJson('/api/public/student-fees/kitungwa/lookup', ['admission_no' => 'KASS/2025/0040', 'phone' => '0754123456'], ['X-API-Key' => $this->apiKey])
            ->assertOk()->assertJsonPath('clearance.cleared', true)->assertJsonPath('clearance.year', 2027);
    }

    public function test_the_parent_is_told_once_a_year_that_the_student_may_report(): void
    {
        $this->school->update(['sms_settings' => ['cleared_parent' => true, 'language' => 'sw', 'signature' => 'Kitungwa Sec']]);
        $student = $this->student('KASS/2025/0040', 'Asha', 'Mussa', $this->form2);
        $this->give($student, $this->classBill($this->form2, $this->y2027, 'School Fees Term 1', 900000), 900000);

        // Paid with the receipt SMS off: cleared, nobody told yet.
        $this->verify($this->websitePayment($student, 900000, 'NMB-1'));
        $this->assertSame(2027, (int) $student->fresh()->cleared_for_year);
        $this->assertSame([], $this->texts());   // the look after that page leaves the receipt 10 minutes to say it

        // Ten minutes on: one SMS to the parent.
        $this->travel(11)->minutes();
        $this->assertSame(1, ParentSms::tellClearedIfDue($this->school->fresh()));
        $texts = $this->texts();
        $this->assertCount(1, $texts);
        $this->assertSame('255754123456', $texts[0]['to']);
        $this->assertSame('Mpendwa mzazi, ada ya muhula wa kwanza 2027 ya Asha Mussa imekamilika. Anakaribishwa kuripoti Form 2. Asante sana. Kitungwa Sec', $texts[0]['message']);
        $this->assertSame(2027, (int) $student->fresh()->cleared_told_for_year);

        $this->travel(11)->minutes();
        $this->assertSame(0, ParentSms::tellClearedIfDue($this->school->fresh()));

        // A new first-term bill un-clears the student and paying it clears them again: the parent was already told this year.
        $this->give($student, $this->classBill($this->form2, $this->y2027, 'Uniform Term 1', 50000, ['term' => 1]), 50000);
        $this->assertSame('uncleared', FirstTermClearance::check($student->fresh()));
        $this->verify($this->websitePayment($student, 50000, 'NMB-2'));
        $this->assertSame(2027, (int) $student->fresh()->cleared_for_year);
        $this->travel(11)->minutes();
        $this->assertSame(0, ParentSms::tellClearedIfDue($this->school->fresh()));
        $this->assertCount(1, $this->texts());
    }

    public function test_a_receipt_that_says_the_student_may_report_is_the_only_sms(): void
    {
        $this->school->update(['sms_settings' => ['receipt' => true, 'cleared_parent' => true, 'language' => 'en', 'signature' => 'Kitungwa Sec']]);
        $student = $this->student('KASS/2025/0040', 'Asha', 'Mussa', $this->form2);
        $this->give($student, $this->classBill($this->form2, $this->y2027, 'School Fees Term 1', 900000), 900000);

        $this->verify($payment = $this->websitePayment($student, 900000, 'NMB-1'));
        $texts = $this->texts();
        $this->assertCount(1, $texts);
        $this->assertSame('Received TZS 900,000 for Asha Mussa. First term 2027 fees are complete: welcome to report to Form 2. Receipt #'.str_pad($payment->id, 5, '0', STR_PAD_LEFT).'. Kitungwa Sec', $texts[0]['message']);
        $this->assertSame(2027, (int) $student->fresh()->cleared_told_for_year);

        $this->travel(11)->minutes();
        $this->assertSame(0, ParentSms::tellClearedIfDue($this->school->fresh()));
        $this->assertCount(1, $this->texts());
    }

    public function test_a_credit_from_last_year_counts_and_a_student_with_no_bills_of_the_year_is_not_cleared(): void
    {
        $student = $this->student('KASS/2025/0041', 'Baraka', 'John', $this->form2);
        $this->give($student, null, -200000, ['carried_from_year' => 2026, 'notes' => 'Credit brought forward from 2026']);
        $this->assertFalse(FirstTermClearance::status($student)['cleared']);      // nothing of 2027 yet: not cleared
        $this->assertFalse(FirstTermClearance::status($student)['has_fees']);

        $bill = $this->give($student, $this->classBill($this->form2, $this->y2027, 'Ada ya muhula wa kwanza', 900000, ['term' => 1]), 900000);
        $this->assertSame(700000.0, FirstTermClearance::status($student)['remaining']);

        $bill->update(['amount_paid' => 700000, 'balance' => 200000, 'status' => 'partial']);
        $this->assertTrue(FirstTermClearance::status($student)['cleared']);
    }

    public function test_the_clearance_page_and_the_nightly_check(): void
    {
        FirstTermClearance::$enabled = false;   // bills made directly: let the nightly check find them
        try {
            $asha = $this->student('KASS/2025/0040', 'Asha', 'Mussa', $this->form2);
            $baraka = $this->student('KASS/2025/0041', 'Baraka', 'John', $this->form2, '0713111222');
            $term1 = $this->classBill($this->form2, $this->y2027, 'School Fees Term 1', 900000);
            $this->give($asha, $term1, 900000, ['amount_paid' => 900000, 'balance' => 0, 'status' => 'paid']);
            $this->give($baraka, $term1, 900000);
        } finally {
            FirstTermClearance::$enabled = true;
        }

        $this->artisan('fees:clearance')->expectsOutputToContain('1 cleared')->assertSuccessful();
        $this->assertSame(2027, (int) $asha->fresh()->cleared_for_year);
        $this->assertNull($baraka->fresh()->cleared_for_year);

        $this->actingAs($this->treasurer)->get(route('clearance.index'))->assertOk()
            ->assertSee('Cleared to report 2027')
            ->assertSee('School Fees Term 1')->assertSee('First term')
            ->assertSee('Asha Mussa')->assertSee('Baraka John');
        $this->actingAs($this->treasurer)->get(route('clearance.index', ['show' => 'cleared']))->assertOk()
            ->assertSee('Asha Mussa')->assertDontSee('Baraka John');

        $this->actingAs($this->treasurer)->post(route('clearance.check'))->assertSessionHas('success', 'Checked: nothing changed.');
    }

    public function test_class_bills_keep_the_term_chosen_or_given_by_the_title(): void
    {
        foreach (['create student bills', 'view bills', 'create bills', 'edit bills'] as $name) {
            Role::findOrCreate('accountant', 'web')->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->student('KASS/2025/0040', 'Asha', 'Mussa', $this->form2);

        $this->actingAs($this->treasurer)->post(route('finance.bills.store'), [
            'title' => 'School Fees Term 2', 'amount' => 800000, 'class_id' => $this->form2->id, 'academic_session_id' => $this->y2027->id,
        ])->assertRedirect();
        $this->actingAs($this->treasurer)->post(route('finance.bills.store'), [
            'title' => 'Tuition 2027', 'amount' => 900000, 'class_id' => $this->form2->id, 'academic_session_id' => $this->y2027->id, 'term' => '1',
        ])->assertRedirect();

        $this->assertSame([2, 1], Bill::withoutGlobalScope('school')->orderBy('id')->pluck('term')->map(fn ($t) => (int) $t)->all());
    }
}
