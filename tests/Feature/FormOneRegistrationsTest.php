<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Bill;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\PocketMoneyRequest;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\SmsLog;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\FeeAccount;
use App\Services\FormOneRegistrations;
use App\Services\ParentSms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Form One registrations from the school website: kept in ShulePRO as
 * registered students (no admission number or class until admitted) with
 * their bills, verified by the bank's accountants like every website payment.
 */
class FormOneRegistrationsTest extends TestCase
{
    use RefreshDatabase;

    private string $apiKey = 'test-public-key';
    private School $school;
    private SchoolClass $form1;
    private AcademicSession $y2027;
    private Bill $term1;
    private Bill $term2;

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

        $this->form1 = SchoolClass::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Form 1', 'level' => '1', 'section' => 'A', 'capacity' => 200]);
        AcademicSession::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => '2026', 'start_date' => '2026-01-05', 'end_date' => '2026-12-04', 'is_current' => true]);
        $this->y2027 = AcademicSession::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => '2027', 'start_date' => '2027-01-11', 'end_date' => '2027-12-03', 'is_current' => false]);

        $this->term1 = $this->fee('School Fees Term 1', 1380000, 1);
        $this->term2 = $this->fee('School Fees Term 2', 1200000, 2);
    }

    private function fee(string $title, float $amount, ?int $term): Bill
    {
        return Bill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'title' => $title, 'amount' => $amount, 'class_id' => $this->form1->id,
            'academic_session_id' => $this->y2027->id, 'for_new_students' => true, 'term' => $term, 'due_date' => $term === 2 ? '2027-07-01' : '2027-01-11',
        ]);
    }

    private function form(array $extra = []): array
    {
        return array_replace_recursive([
            'reference' => 'F1-2027-AB12CD',
            'intake_year' => 2027,
            'student' => ['first_name' => 'Neema', 'middle_name' => 'Joseph', 'last_name' => 'Mwakalinga', 'gender' => 'female', 'date_of_birth' => '2013-04-02', 'birth_region' => 'Mbeya', 'religion' => 'SDA'],
            'father' => ['name' => 'Joseph Mwakalinga', 'phone' => '0713 222 333', 'occupation' => 'Farmer'],
            'custodian' => ['name' => 'Rehema Mwakalinga', 'relationship' => 'Mother', 'phone' => '+255 754 123 456', 'email' => 'rehema@example.com'],
            'address' => ['region' => 'Mbeya', 'district' => 'Rungwe', 'street' => 'Tukuyu'],
            'fee_plan' => 'term1',
            'language' => 'sw',
            'bill_url' => 'https://kass.ac.tz/form-one/bill/secret-token',
            'bus' => ['route' => 'mbeya', 'route_name' => 'Mbeya / Tunduma', 'plan' => 'full_year', 'plan_label' => 'Full year', 'trips' => 4, 'amount' => 120000],
            'shop' => [['code' => 'viatu', 'name' => 'Viatu', 'price' => 40000, 'quantity' => 1]],
            'pocket_amount' => 50000,
        ], $extra);
    }

    private function send(array $data)
    {
        return $this->postJson('/api/public/form-one/kitungwa/registrations', $data, ['X-API-Key' => $this->apiKey]);
    }

    private function registration(string $reference = 'F1-2027-AB12CD'): ?Student
    {
        return FormOneRegistrations::find($this->school, $reference);
    }

    private function staff(string $role, array $permissions, array $extra = []): User
    {
        $r = Role::findOrCreate($role, 'web');
        foreach ($permissions as $name) {
            $r->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $user = User::factory()->create(['school_id' => $this->school->id] + $extra);
        $user->assignRole($r);

        return $user;
    }

    public function test_the_joining_form_becomes_a_registered_student_with_the_bill_the_parent_chose(): void
    {
        $this->send($this->form())->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('registration.status', 'registered')
            ->assertJsonPath('registration.fee_plan', 'term1')
            ->assertJsonPath('registration.can_add_second_term', true)
            ->assertJsonPath('registration.plan_totals.annual', 2580000)
            // First term only: no second-term fee; plus bus, shop and pocket money.
            ->assertJsonPath('totals.balance', 1380000 + 120000 + 40000 + 50000);

        $student = $this->registration();
        $this->assertNull($student->admission_no);
        $this->assertNull($student->class_id);
        $this->assertSame('Neema Joseph Mwakalinga', $student->full_name);
        $this->assertSame($this->y2027->id, $student->academic_session_id);
        $this->assertSame('Mbeya', $student->registration['birth_region']);
        $this->assertSame(['0754123456', '0713222333'], $student->billing_phones);
        $this->assertSame('0754123456', $student->guardian->phone);
        $this->assertSame('Rehema', $student->guardian->first_name);

        // Kept out of every student list until admitted.
        $this->assertSame(0, Student::withoutGlobalScope('school')->count());
        $this->assertSame(1, Student::registrations()->withoutGlobalScope('school')->count());
        $this->assertEqualsCanonicalizing(
            ['School Fees Term 1', 'School bus 2027: Mbeya / Tunduma, Full year (4 trips)', 'School shop 2027: 1 item', 'Pocket money 2027'],
            collect(FeeAccount::summary($student)['bills'])->pluck('title')->all()
        );
    }

    public function test_sending_the_form_again_updates_it_and_reuses_the_guardian_by_phone(): void
    {
        $guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => '0754123456', 'first_name' => 'Rehema', 'last_name' => 'M']);

        $this->send($this->form())->assertCreated();
        $this->send($this->form(['fee_plan' => 'annual', 'bus' => null, 'pocket_amount' => null]))->assertOk()
            ->assertJsonPath('created', false)
            ->assertJsonPath('totals.balance', 1380000 + 1200000 + 40000);

        $this->assertSame(1, Student::registrations()->withoutGlobalScope('school')->count());
        $this->assertSame($guardian->id, $this->registration()->guardian_id);
        $this->assertSame(1, Guardian::withoutGlobalScope('school')->count());
    }

    public function test_no_registration_before_the_years_form_one_fees_exist(): void
    {
        $this->send($this->form(['intake_year' => 2028]))->assertStatus(422)->assertJsonPath('code', 'no_fees');
        $this->assertNull($this->registration());
    }

    public function test_a_parents_payment_waits_for_the_banks_accountant_who_can_correct_and_verify_it(): void
    {
        $this->school->update(['sms_settings' => ['receipt' => true, 'language' => 'sw']]);
        $this->send($this->form(['bus' => null, 'shop' => null, 'pocket_amount' => null]))->assertCreated();

        $this->postJson('/api/public/form-one/kitungwa/registrations/F1-2027-AB12CD/payments', [
            'amount' => 1300000, 'method' => 'NMB Bank', 'bank' => 'nmb', 'reference' => 'NMB-555', 'payment_date' => now()->toDateString(),
            'slip_url' => 'https://kass.ac.tz/form-one/slips/1?signature=abc',
        ], ['X-API-Key' => $this->apiKey])->assertCreated()
            ->assertJsonPath('totals.awaiting_verification', 1300000)
            ->assertJsonPath('totals.balance', 1380000);

        $this->postJson('/api/public/form-one/kitungwa/registrations/F1-2027-AB12CD/payments', [
            'amount' => 1300000, 'method' => 'NMB Bank', 'reference' => 'nmb-555', 'payment_date' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertStatus(422)->assertJsonPath('code', 'duplicate_reference');

        $payment = Payment::withoutGlobalScope('school')->sole();
        $this->assertSame($this->form1->id, $payment->class_id);
        $this->assertSame('nmb', $payment->bank);

        $accountant = $this->staff('accountant', ['view payments', 'verify payments', 'flag payments'], ['fee_bank' => 'nmb']);
        $this->actingAs($accountant)->get(route('finance.payments.review'))->assertOk()
            ->assertSee('F1-2027-AB12CD')->assertSee('Bank slip')->assertSee('Form One 2027');

        // The bank statement says 1,380,000: the accountant corrects it, then verifies.
        $this->actingAs($accountant)->put(route('finance.payments.correct', $payment), [
            'amount' => 1380000, 'reference' => 'NMB-555', 'payment_date' => now()->toDateString(),
        ])->assertRedirect();
        $this->assertEquals(1380000, $payment->fresh()->amount);
        $this->assertStringContainsString('parent entered: 1,300,000', $payment->fresh()->note);

        $this->actingAs($accountant)->post(route('finance.payments.verify', $payment))->assertRedirect();
        $this->assertSame(0.0, FeeAccount::summary($this->registration())['totals']['balance']);
        $this->getJson('/api/public/form-one/kitungwa/registrations/F1-2027-AB12CD', ['X-API-Key' => $this->apiKey])->assertOk()
            ->assertJsonCount(1, 'form_one_payments')
            ->assertJsonPath('form_one_payments.0.state', 'verified')
            ->assertJsonPath('form_one_payments.0.amount', 1380000)
            ->assertJsonPath('form_one_payments.0.bank', 'nmb');

        // Fully paid: one SMS that also says the student may report.
        $sent = Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send'))->map(fn ($pair) => $pair[0]['message'])->values()->all();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Ada ya Kidato cha Kwanza imekamilika; karibu shuleni Januari 2027', $sent[0]);
        $this->assertLessThanOrEqual(160, mb_strlen($sent[0]));
    }

    public function test_the_parent_adds_the_second_term_and_a_paid_one_stays(): void
    {
        $this->send($this->form(['bus' => null, 'shop' => null, 'pocket_amount' => null]))->assertCreated();

        $this->postJson('/api/public/form-one/kitungwa/registrations/F1-2027-AB12CD/plan', ['fee_plan' => 'annual'], ['X-API-Key' => $this->apiKey])
            ->assertOk()->assertJsonPath('changed', true)->assertJsonPath('totals.balance', 2580000)
            ->assertJsonPath('registration.fee_plan', 'annual');

        $row = StudentBill::withoutGlobalScope('school')->where('bill_id', $this->term2->id)->sole();
        $row->amount_paid = 1000;
        FeeAccount::refresh($row);

        $this->postJson('/api/public/form-one/kitungwa/registrations/F1-2027-AB12CD/plan', ['fee_plan' => 'term1'], ['X-API-Key' => $this->apiKey])
            ->assertStatus(422)->assertJsonPath('code', 'already_paid')->assertJsonPath('registration.fee_plan', 'annual');
    }

    public function test_moving_a_website_bill_copies_its_payments_once_with_their_state(): void
    {
        $payments = [
            ['external_id' => 'w-1', 'amount' => 1000000, 'method' => 'CRDB Bank', 'bank' => 'crdb', 'reference' => 'CR-1', 'payment_date' => '2026-12-01', 'status' => 'verified', 'reviewed_by' => 'Suzana', 'reviewed_at' => '2026-12-02 10:00:00'],
            ['external_id' => 'w-2', 'amount' => 600000, 'method' => 'NMB Bank', 'bank' => 'nmb', 'reference' => 'NM-2', 'payment_date' => '2026-12-05', 'status' => 'pending'],
            ['external_id' => 'w-3', 'amount' => 90000, 'method' => 'NBC Bank', 'bank' => 'nbc', 'reference' => 'NB-3', 'payment_date' => '2026-12-06', 'status' => 'rejected', 'review_note' => 'Not on the statement'],
        ];
        PocketMoneyRequest::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'form_one_reference' => 'F1-2027-AB12CD', 'student_name' => 'Neema Mwakalinga',
            'amount' => 20000, 'method' => 'cash', 'paid_on' => '2026-12-10', 'status' => 'pending', 'source' => 'website',
        ]);

        $this->send($this->form(['payments' => $payments]))->assertCreated()
            ->assertJsonPath('moved_payments', 3)
            ->assertJsonPath('totals.paid', 1000000)
            ->assertJsonPath('totals.awaiting_verification', 600000);
        // Sent again (a retry): nothing is copied twice.
        $this->send($this->form(['payments' => $payments]))->assertOk()->assertJsonPath('moved_payments', 0)->assertJsonPath('totals.paid', 1000000);

        $student = $this->registration();
        $list = collect(FormOneRegistrations::summary($student)['form_one_payments'])->keyBy('external_id');
        $this->assertSame(['verified', 'waiting', 'not_accepted'], [$list['w-1']['state'], $list['w-2']['state'], $list['w-3']['state']]);
        $this->assertEquals(1000000, $list['w-1']['amount']);
        $rows = Payment::withoutGlobalScope('school')->where('student_id', $student->id)->get();
        $this->assertSame(['flagged', 'pending', 'verified'], $rows->pluck('status')->unique()->sort()->values()->all());
        $this->assertStringContainsString('verified by Suzana on 2026-12-02', $rows->firstWhere('external_id', 'w-1')->note);
        // The fees are paid first, so no pocket money notice is made by the move.
        $this->assertSame(1, PocketMoneyRequest::withoutGlobalScope('school')->count());
        $this->assertSame($student->id, PocketMoneyRequest::withoutGlobalScope('school')->sole()->student_id);
    }

    public function test_pocket_money_the_website_already_sent_is_not_sent_again(): void
    {
        $form = $this->form(['bus' => null, 'shop' => null, 'pocket_amount' => 50000, 'payments' => [
            ['external_id' => 'w-1', 'amount' => 1430000, 'method' => 'NMB Bank', 'bank' => 'nmb', 'reference' => 'NM-1', 'payment_date' => '2026-12-01', 'status' => 'verified'],
        ]]);

        $this->send($form + ['pocket_sent' => 50000])->assertCreated()->assertJsonPath('totals.balance', 0);
        $this->assertSame(0, PocketMoneyRequest::withoutGlobalScope('school')->count());

        $this->send(array_replace($form, ['reference' => 'F1-2027-ZZ99', 'custodian' => ['phone' => '0765000111'] + $form['custodian']]))->assertCreated();
        $this->assertEquals(50000, PocketMoneyRequest::withoutGlobalScope('school')->sole()->amount);
    }

    public function test_a_new_form_one_fee_reaches_the_registrations_not_the_students_in_form_one_now(): void
    {
        $current = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => '2026/001', 'class_id' => $this->form1->id,
            'academic_session_id' => null, 'phone' => null, 'status' => 'active',
        ]);
        $this->send($this->form(['bus' => null, 'shop' => null, 'pocket_amount' => null]))->assertCreated();
        $this->send($this->form(['reference' => 'F1-2027-ANNUAL', 'fee_plan' => 'annual', 'custodian' => ['phone' => '0765000111'], 'bus' => null, 'shop' => null, 'pocket_amount' => null]))->assertCreated();

        $treasurer = $this->staff('treasurer', ['view bills', 'create bills', 'edit bills']);
        $this->actingAs($treasurer)->post(route('finance.bills.store'), [
            'title' => 'Uniform and Pathfinder Term 2', 'amount' => 95000, 'class_id' => $this->form1->id,
            'academic_session_id' => $this->y2027->id, 'for_new_students' => 1,
        ])->assertRedirect(route('finance.bills.index'))->assertSessionHas('success', fn ($m) => str_contains($m, 'added to 1 Form One registrations'));

        $bill = Bill::withoutGlobalScope('school')->where('title', 'Uniform and Pathfinder Term 2')->sole();
        $this->assertTrue($bill->for_new_students);
        $this->assertSame(2, $bill->term);
        $this->assertSame([$this->registration('F1-2027-ANNUAL')->id], StudentBill::withoutGlobalScope('school')->where('bill_id', $bill->id)->pluck('student_id')->all());
        $this->assertSame(0, StudentBill::withoutGlobalScope('school')->where('student_id', $current->id)->count());

        $this->actingAs($treasurer)->get(route('finance.bills.index'))->assertOk()->assertSee('New Form One · term 2');
    }

    public function test_the_list_says_when_the_year_has_no_form_one_fees(): void
    {
        Bill::withoutGlobalScope('school')->where('for_new_students', true)->delete();
        $office = $this->staff('registrar', ['view students', 'edit students']);

        $this->actingAs($office)->get(route('form-one.registrations.index', ['year' => 2027]))->assertOk()
            ->assertSee('No Form One fees for 2027 yet')
            ->assertSee('Form One fee for new students of this academic year');
    }

    public function test_the_school_sees_corrects_and_admits_a_registration(): void
    {
        Student::factory()->create(['school_id' => $this->school->id, 'admission_no' => 'KASS/2026/0141', 'class_id' => $this->form1->id, 'academic_session_id' => null, 'phone' => null, 'status' => 'active']);
        Student::factory()->create(['school_id' => $this->school->id, 'admission_no' => 'KASS/2026/0142', 'class_id' => $this->form1->id, 'academic_session_id' => null, 'phone' => null, 'status' => 'active']);
        $this->send($this->form())->assertCreated();
        $student = $this->registration();
        $office = $this->staff('registrar', ['view students', 'edit students']);

        $this->actingAs($office)->get(route('form-one.registrations.index'))->assertOk()
            ->assertSee('F1-2027-AB12CD')->assertSee('Neema Joseph Mwakalinga')->assertSee('Rehema Mwakalinga')
            ->assertDontSee('No Form One fees for 2027');
        $this->actingAs($office)->get(route('form-one.registrations.show', $student->id))->assertOk()
            ->assertSee('School Fees Term 1')->assertSee('Mbeya / Tunduma')->assertSee('Joseph Mwakalinga');
        $this->actingAs($office)->get(route('students.index'))->assertOk()->assertDontSee('Mwakalinga');

        $this->actingAs($office)->put(route('form-one.registrations.update', $student->id), [
            'first_name' => 'Neema', 'middle_name' => 'Josephine', 'last_name' => 'Mwakalinga', 'gender' => 'female',
            'date_of_birth' => '2013-04-03', 'custodian' => ['name' => 'Rehema J. Mwakalinga'],
        ])->assertRedirect(route('form-one.registrations.show', $student->id));
        // The parent sending the form again does not undo the school's corrections.
        $this->send($this->form())->assertOk();
        $this->assertSame('Josephine', $this->registration()->middle_name);
        $this->assertSame('Rehema J. Mwakalinga', $this->registration()->registration['custodian']['name']);

        $this->actingAs($office)->get(route('form-one.registrations.admit', $student->id))->assertOk()
            ->assertSee('KASS/2026/0143');
        $this->actingAs($office)->post(route('form-one.registrations.admit.store', $student->id), [
            'class_id' => $this->form1->id, 'admission_no' => 'KASS/2026/0142', 'admission_date' => '2027-01-11',
        ])->assertSessionHasErrors('admission_no');
        $this->actingAs($office)->post(route('form-one.registrations.admit.store', $student->id), [
            'class_id' => $this->form1->id, 'admission_no' => 'KASS/2026/0143', 'admission_date' => '2027-01-11',
        ])->assertRedirect(route('form-one.registrations.show', $student->id));

        $admitted = Student::withoutGlobalScope('school')->where('admission_no', 'KASS/2026/0143')->sole();
        $this->assertSame('active', $admitted->status);
        $this->assertSame($this->form1->id, $admitted->class_id);
        $this->assertNotEmpty(FeeAccount::summary($admitted)['bills']);
        $this->send($this->form())->assertOk()->assertJsonPath('registration.status', 'admitted')->assertJsonPath('registration.admission_no', 'KASS/2026/0143');
    }

    public function test_a_first_website_bill_without_a_birth_date_moves_and_the_date_is_asked_when_admitting(): void
    {
        $form = $this->form(['reference' => 'KASS-F1-2027-0001']);
        unset($form['student']['date_of_birth']);
        $this->send($form)->assertCreated();
        $student = $this->registration('KASS-F1-2027-0001');
        $this->assertNull($student->date_of_birth);
        $office = $this->staff('registrar', ['view students', 'edit students']);

        $this->actingAs($office)->get(route('form-one.registrations.show', $student->id))->assertOk()->assertSee('Not given (asked when admitting)');
        $this->actingAs($office)->get(route('form-one.registrations.admit', $student->id))->assertOk()->assertSee('name="date_of_birth"', false);
        $this->actingAs($office)->post(route('form-one.registrations.admit.store', $student->id), [
            'class_id' => $this->form1->id, 'admission_no' => 'KASS/2027/0001', 'admission_date' => '2027-01-11',
        ])->assertSessionHasErrors('date_of_birth');
        $this->assertTrue($student->fresh()->isRegistration());

        // The website sending the bill again without a date does not clear one the school entered.
        $this->actingAs($office)->post(route('form-one.registrations.admit.store', $student->id), [
            'class_id' => $this->form1->id, 'admission_no' => 'KASS/2027/0001', 'admission_date' => '2027-01-11', 'date_of_birth' => '2013-08-09',
        ])->assertRedirect(route('form-one.registrations.show', $student->id));
        $this->send($form)->assertOk();
        $admitted = Student::withoutGlobalScope('school')->where('admission_no', 'KASS/2027/0001')->sole();
        $this->assertSame('2013-08-09', \Carbon\Carbon::parse($admitted->date_of_birth)->toDateString());
        $this->assertSame('active', $admitted->status);
    }

    private function texts(): array
    {
        return Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send'))->map(fn ($pair) => [
            'to' => collect($pair[0]['recipients'])->pluck('dest_addr')->implode(','),
            'message' => $pair[0]['message'],
        ])->values()->all();
    }

    public function test_the_parent_and_the_chosen_staff_are_texted_when_a_student_is_admitted(): void
    {
        $this->school->update(['sms_settings' => ['admitted' => true, 'admitted_staff' => true, 'admitted_roles' => ['Second Master', 'Registrar'], 'language' => 'sw', 'signature' => 'Kitungwa Sec']]);
        $this->send($this->form())->assertCreated();
        $this->send($this->form(['reference' => 'F1-2027-ZZ99', 'custodian' => ['phone' => '0688 000 111']]))->assertCreated();
        $student = $this->registration();

        $secondMaster = $this->staff('Second Master', [], ['phone' => '0713 000 111', 'name' => 'Daudi Mollel']);
        $this->staff('Second Master', [], ['phone' => null]);                                 // no phone: not texted
        $registrar = $this->staff('Registrar', ['view students', 'edit students', 'send sms'], ['phone' => '0713 000 222', 'name' => 'Grace Mushi']);
        $other = School::create(['name' => 'Other School', 'slug' => 'other', 'subscription_status' => 'active', 'plan' => 'pro']);
        $outsider = User::factory()->create(['school_id' => $other->id, 'phone' => '0713 000 333']);
        $outsider->assignRole('Second Master');                                               // another school: not texted
        $owner = User::factory()->create(['school_id' => null, 'is_super_admin' => true, 'phone' => '0713 000 444']);
        $owner->assignRole('Second Master');                                                  // platform owner: not texted

        $this->actingAs($registrar)->get(route('sms.automatic'))->assertOk()
            ->assertSee('Form One student admitted')->assertSee('Told now: Daudi Mollel (0713 000 111), Grace Mushi (0713 000 222).');

        // The registrar admits: the parent and the second master are told, not the registrar.
        $this->actingAs($registrar)->post(route('form-one.registrations.admit.store', $student->id), [
            'class_id' => $this->form1->id, 'admission_no' => 'KASS/2027/0001', 'admission_date' => '2027-01-11',
        ])->assertRedirect();

        $texts = $this->texts();
        $this->assertCount(2, $texts);
        $this->assertSame('255754123456', $texts[0]['to']);
        $this->assertSame('Mpendwa mzazi, hongera! Neema Mwakalinga amepokelewa rasmi Form 1, namba ya usajili KASS/2027/0001. Karibu sana Kitungwa Sec!', $texts[0]['message']);
        $this->assertSame('255713000111', $texts[1]['to']);
        $this->assertSame('Mwanafunzi mpya: Neema Mwakalinga (KASS/2027/0001) amepokelewa Form 1 na Grace Mushi. Kidato cha Kwanza 2027: 1 kati ya 2 wamepokelewa.', $texts[1]['message']);
        foreach ($texts as $text) {
            $this->assertLessThanOrEqual(160, mb_strlen($text['message']));
        }
        $this->assertSame(1, SmsLog::withoutGlobalScope('school')->where('category', 'admitted')->count());
        $this->assertSame(1, SmsLog::withoutGlobalScope('school')->where('category', 'admitted_staff')->count());
    }

    public function test_admission_texts_stay_off_until_switched_on_and_roles_are_saved(): void
    {
        $this->send($this->form())->assertCreated();
        $student = $this->registration();
        $this->staff('Second Master', [], ['phone' => '0713 000 111']);
        $office = $this->staff('Admin', ['view students', 'edit students', 'send sms']);

        $this->actingAs($office)->post(route('form-one.registrations.admit.store', $student->id), [
            'class_id' => $this->form1->id, 'admission_no' => 'KASS/2027/0001', 'admission_date' => '2027-01-11',
        ])->assertRedirect();
        $this->assertSame([], $this->texts());

        $this->actingAs($office)->post(route('sms.automatic.save'), [
            'language' => 'sw', 'reminder_days' => 3, 'admitted' => '1', 'admitted_staff' => '1', 'admitted_roles' => ['Second Master'],
        ])->assertRedirect(route('sms.automatic'));
        $settings = \App\Services\ParentSms::settings($this->school->fresh());
        $this->assertTrue($settings['admitted']);
        $this->assertSame(['Second Master'], $settings['admitted_roles']);
        $this->actingAs($office)->post(route('sms.automatic.save'), [
            'language' => 'sw', 'reminder_days' => 3, 'admitted_roles' => ['No Such Role'],
        ])->assertSessionHasErrors('admitted_roles.0');
    }

    private function formOneSms(array $extra = []): void
    {
        $this->school->update(['sms_settings' => $extra + [
            'form_one_registered' => true, 'form_one_staff' => true, 'form_one_changed' => true, 'form_one_message' => true,
            'form_one_roles' => ['treasurer'], 'form_one_numbers' => [['phone' => '0764 001 303', 'name' => 'Head of school']],
            'language' => 'sw', 'signature' => 'Kitungwa Adventist',
        ]]);
    }

    public function test_a_new_website_bill_texts_the_parent_and_the_staff_chosen_once(): void
    {
        $this->formOneSms();
        $this->staff('treasurer', [], ['phone' => '0755 000 002', 'name' => 'Treasurer One']);
        $this->staff('treasurer', [], ['phone' => null]);                                   // no phone: not texted
        $this->staff('Admin', [], ['phone' => '0754 000 001']);                              // role not ticked: not texted
        $this->staff('treasurer', [], ['phone' => '+255 764 001 303', 'name' => 'Head']);    // also in the list: texted once

        $find = 'https://kass.ac.tz/form-one/find';
        $this->send($this->form(['notify' => true, 'find_url' => $find]))->assertCreated();

        $texts = $this->texts();
        $this->assertCount(2, $texts);
        $this->assertSame('255754123456', $texts[0]['to']);
        $this->assertSame('Mpendwa mzazi, bili ya Kidato cha Kwanza ya Neema Mwakalinga iko tayari. Jumla TZS 1,590,000. Tazama: https://kass.ac.tz/form-one/find Kitungwa Adventist', $texts[0]['message']);
        $this->assertSame('255755000002,255764001303', $texts[1]['to']);
        $this->assertSame('Usajili mpya wa Kidato cha Kwanza: Neema Mwakalinga (F1-2027-AB12CD), bili TZS 1,590,000. Kidato cha Kwanza 2027: 1 wamesajiliwa.', $texts[1]['message']);
        foreach ($texts as $text) {
            $this->assertLessThanOrEqual(160, mb_strlen($text['message']));
        }

        // Sent again (the parent edits the bill): nothing more.
        $this->send($this->form(['notify' => true, 'find_url' => $find, 'pocket_amount' => 0]))->assertOk();
        $this->assertCount(2, $this->texts());

        // A bill moved from the website's old records (no "notify"): nothing.
        $this->send($this->form(['reference' => 'F1-2027-OLD1', 'custodian' => ['phone' => '0688 000 111']]))->assertCreated();
        $this->assertCount(2, $this->texts());

        // Switched off: nothing, and nobody listed is told.
        $this->formOneSms(['form_one_registered' => false, 'form_one_staff' => false]);
        $this->send($this->form(['reference' => 'F1-2027-NEW2', 'notify' => true, 'custodian' => ['phone' => '0688 000 222']]))->assertCreated();
        $this->assertCount(2, $this->texts());

        $this->assertSame(1, SmsLog::withoutGlobalScope('school')->where('category', 'form_one_registered')->count());
        $this->assertSame(2, SmsLog::withoutGlobalScope('school')->where('category', 'form_one_staff')->count());
    }

    public function test_a_plan_changed_by_the_school_and_a_message_text_the_parent(): void
    {
        $this->formOneSms();
        $this->send($this->form(['bus' => null, 'shop' => null, 'pocket_amount' => null]))->assertCreated();
        $plan = fn (array $data) => $this->postJson('/api/public/form-one/kitungwa/registrations/F1-2027-AB12CD/plan', $data, ['X-API-Key' => $this->apiKey]);
        $message = fn (array $data, string $ref = 'F1-2027-AB12CD') => $this->postJson("/api/public/form-one/kitungwa/registrations/{$ref}/message", $data, ['X-API-Key' => $this->apiKey]);

        // The parent adds the second term: no SMS.
        $plan(['fee_plan' => 'annual'])->assertOk()->assertJsonPath('changed', true)->assertJsonPath('sms', null);
        $this->assertSame([], $this->texts());

        // The school changes it back: the parent gets the new total and balance.
        $plan(['fee_plan' => 'term1', 'notify' => true, 'find_url' => 'https://kass.ac.tz/form-one/find'])
            ->assertOk()->assertJsonPath('sms', 'queued');
        $this->assertSame('Mpendwa mzazi, bili ya Neema Mwakalinga imebadilishwa. Jumla mpya TZS 1,380,000, salio TZS 1,380,000. Tazama: kass.ac.tz/form-one/find Kitungwa Adventist', collect($this->texts())->last()['message']);
        // Nothing changed: nothing sent.
        $plan(['fee_plan' => 'term1', 'notify' => true])->assertOk()->assertJsonPath('changed', false)->assertJsonPath('sms', null);
        $this->assertCount(1, $this->texts());

        // A short message is texted as it is.
        $message(['message' => 'Tafadhali leta cheti cha kuzaliwa siku ya kuripoti.', 'find_url' => 'https://kass.ac.tz/form-one/find'])
            ->assertOk()->assertJsonPath('sms', 'queued');
        $this->assertSame('Tafadhali leta cheti cha kuzaliwa siku ya kuripoti. Bili: https://kass.ac.tz/form-one/find Kitungwa Adventist', collect($this->texts())->last()['message']);

        // A long one is not cut: the parent is told to read it.
        $message(['message' => str_repeat('Tafadhali soma maelezo haya yote kwa makini. ', 6), 'find_url' => 'https://kass.ac.tz/form-one/find'])->assertOk();
        $this->assertSame('Mpendwa mzazi, tumekutumia ujumbe kuhusu bili ya Kidato cha Kwanza ya Neema Mwakalinga. Tafadhali usome: https://kass.ac.tz/form-one/find Kitungwa Adventist', collect($this->texts())->last()['message']);
        $this->assertCount(3, $this->texts());

        // Switched off: the website is told so, and nothing is sent.
        $this->formOneSms(['form_one_changed' => false, 'form_one_message' => false]);
        $plan(['fee_plan' => 'annual', 'notify' => true])->assertOk()->assertJsonPath('sms', 'off');
        $message(['message' => 'Habari'])->assertOk()->assertJsonPath('sms', 'off');
        $this->assertCount(3, $this->texts());

        $message(['message' => 'Habari'], 'F1-2027-NONE')->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->postJson('/api/public/form-one/kitungwa/registrations/F1-2027-AB12CD/message', ['message' => 'Habari'])->assertUnauthorized();
    }

    public function test_the_school_chooses_who_is_told_of_new_form_one_bills(): void
    {
        $office = $this->staff('Admin', ['view students', 'send sms']);
        $this->staff('treasurer', [], ['phone' => '0755 000 002', 'name' => 'Treasurer One']);
        $save = fn (array $data) => $this->actingAs($office)->post(route('sms.automatic.save'), $data + ['language' => 'sw', 'reminder_days' => 3]);

        $save(['form_one_registered' => '1', 'form_one_staff' => '1', 'extras_staff' => '1', 'extras_parent' => '1', 'form_one_roles' => ['treasurer'],
            'form_one_numbers' => "0764 001 303 Brown Bukuku (Head of school)\r\n\r\n+255 713 000 999, Second master"])
            ->assertRedirect(route('sms.automatic'));
        $settings = ParentSms::settings($this->school->fresh());
        $this->assertTrue($settings['form_one_registered']);
        $this->assertTrue($settings['extras_staff']);
        $this->assertTrue($settings['extras_parent']);
        $this->assertSame(['treasurer'], $settings['form_one_roles']);
        $this->assertSame([
            ['phone' => '0764 001 303', 'name' => 'Brown Bukuku (Head of school)'],
            ['phone' => '+255 713 000 999', 'name' => 'Second master'],
        ], $settings['form_one_numbers']);

        $this->actingAs($office)->get(route('sms.automatic'))->assertOk()
            ->assertSee('New Form One bill → staff')
            ->assertSee('New bill from the school website (Form Two and up) → staff')
            ->assertSee('New bill from the school website (Form Two and up) → parent')
            ->assertSee('Mpendwa mzazi, bili ya 2027 ya Neema Kisaka iko tayari. Jumla TZS 1,401,000. Asante. Kitungwa Adventist Secondary School')   // one SMS
            ->assertSee('Bili mpya kutoka tovuti: Neema Kisaka (0231, Form 2): ada muhula wa kwanza TZS 1,190,000, basi TZS 136,000, duka TZS 75,000. Jumla TZS 1,401,000.')
            ->assertSee('Told now: Treasurer One (0755 000 002), Brown Bukuku (Head of school) (0764 001 303), Second master (0713 000 999).', false)
            ->assertSee("0764 001 303 Brown Bukuku (Head of school)\n+255 713 000 999 Second master", false);

        $save(['form_one_numbers' => "Head of school 0764 001 303"])->assertSessionHasErrors('form_one_numbers');
        $save(['form_one_numbers' => "12345 Someone"])->assertSessionHasErrors('form_one_numbers');
        $save(['form_one_roles' => ['No Such Role']])->assertSessionHasErrors('form_one_roles.0');
        $this->assertSame(['treasurer'], ParentSms::settings($this->school->fresh())['form_one_roles']);
    }

    public function test_form_two_and_up_bills_have_their_own_roles_and_people_to_tell(): void
    {
        $office = $this->staff('Admin', ['view students', 'send sms']);
        $this->staff('treasurer', [], ['phone' => '0755 000 002', 'name' => 'Treasurer One']);
        $this->staff('Principal', [], ['phone' => '0764 001 303', 'name' => 'Brown Bukuku']);
        $save = fn (array $data) => $this->actingAs($office)->post(route('sms.automatic.save'), $data + ['language' => 'sw', 'reminder_days' => 3]);

        // Never saved: the same people as for Form One, ticked on the page.
        $this->school->update(['sms_settings' => ['form_one_roles' => ['treasurer'], 'form_one_numbers' => [['phone' => '0713 000 999', 'name' => 'Second master']]]]);
        $this->assertEquals(ParentSms::formOneStaff($this->school->fresh()), ParentSms::extrasStaff($this->school->fresh()));
        $this->actingAs($office)->get(route('sms.automatic'))->assertOk()
            ->assertSee('name="extras_roles[]" value="treasurer"
                                                               checked', false);

        // Their own: the Principal and another number, while Form One keeps the treasurer.
        $save(['form_one_staff' => '1', 'extras_staff' => '1', 'form_one_roles' => ['treasurer'], 'form_one_numbers' => '',
            'extras_roles' => ['Principal'], 'extras_numbers' => "0713 000 999 Second master"])->assertRedirect(route('sms.automatic'));
        $settings = ParentSms::settings($this->school->fresh());
        $this->assertSame(['Principal'], $settings['extras_roles']);
        $this->assertSame([['phone' => '0713 000 999', 'name' => 'Second master']], $settings['extras_numbers']);
        $this->assertSame(['Brown Bukuku', 'Second master'], ParentSms::extrasStaff($this->school->fresh())->pluck('name')->all());
        $this->assertSame(['Treasurer One'], ParentSms::formOneStaff($this->school->fresh())->pluck('name')->all());
        $this->actingAs($office)->get(route('sms.automatic'))->assertOk()
            ->assertSee('Told now: Treasurer One (0755 000 002).', false)
            ->assertSee('Told now: Brown Bukuku (0764 001 303), Second master (0713 000 999).', false);

        $save(['extras_numbers' => "Second master 0713 000 999"])->assertSessionHasErrors('extras_numbers');
        $save(['extras_roles' => ['No Such Role']])->assertSessionHasErrors('extras_roles.0');
    }

    public function test_a_number_corrected_on_edit_staff_is_the_one_texted(): void
    {
        // Brown Bukuku's account still had an old number; Edit Staff shows the right one.
        $office = $this->staff('Admin', ['view students', 'send sms', 'view staff', 'edit staff']);
        $brown = $this->staff('Principal', [], ['phone' => '0682 662 122', 'first_name' => 'Brown', 'last_name' => 'Bukuku', 'name' => 'Brown Bukuku']);
        $department = \App\Models\Department::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Administration']);
        $staff = \App\Models\Staff::withoutGlobalScope('school')->forceCreate([
            'school_id' => $this->school->id, 'user_id' => $brown->id, 'first_name' => 'Brown', 'last_name' => 'Bukuku',
            'email' => $brown->email, 'phone' => '0764001303', 'department_id' => $department->id, 'role' => 'Staff',
            'basic_salary' => 0, 'hire_date' => '2020-01-01',
        ]);
        $this->school->update(['sms_settings' => ['form_one_staff' => true, 'form_one_roles' => ['Principal'], 'language' => 'sw']]);

        // The staff record's number, not the old one on the account.
        $this->assertSame(['0764001303'], ParentSms::formOneStaff($this->school->fresh())->pluck('phone')->all());
        $this->send($this->form(['notify' => true]))->assertCreated();
        $this->assertSame(['255764001303'], collect($this->texts())->pluck('to')->unique()->values()->all());
        $this->actingAs($office)->get(route('sms.automatic'))->assertOk()->assertSee('Told now: Brown Bukuku (0764 001 303).', false);

        // Saving Edit Staff puts the same number on the account.
        $this->put(route('staff.update', $staff), [
            'first_name' => 'Brown', 'last_name' => 'Bukuku', 'email' => $brown->email, 'phone' => '0764001303',
            'department_id' => $department->id, 'roles' => ['Principal'], 'basic_salary' => 0, 'hire_date' => '2020-01-01',
        ])->assertRedirect(route('staff.index'));
        $this->assertSame('0764001303', $brown->fresh()->phone);
    }

    public function test_role_sms_find_each_persons_number_and_name_those_without_one(): void
    {
        $office = $this->staff('Admin', ['view students', 'send sms']);
        $department = \App\Models\Department::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Administration']);
        $record = fn (User $u, ?string $phone) => \App\Models\Staff::withoutGlobalScope('school')->forceCreate([
            'school_id' => $this->school->id, 'user_id' => $u->id, 'first_name' => $u->first_name ?? 'A', 'last_name' => $u->last_name ?? 'B',
            'email' => $u->email, 'phone' => $phone, 'department_id' => $department->id, 'role' => 'Staff', 'basic_salary' => 0, 'hire_date' => '2020-01-01',
        ]);
        // Two numbers in one field: the first valid one.
        $record($this->staff('Principal', [], ['name' => 'Brown Bukuku', 'phone' => null]), '0764 001 303 / 0682 662 122');
        // No valid number on the staff record: the account's.
        $record($this->staff('Principal', [], ['name' => 'Second Master', 'phone' => '0713 000 999']), '022 211 0000');
        // No valid number anywhere: named on the page, not texted.
        $record($this->staff('Principal', [], ['name' => 'Bursar Nophone', 'phone' => null]), '0764 00');
        $this->staff('Principal', [], ['name' => 'Account Only', 'phone' => '']);
        // Another school's staff and the platform owner are never picked.
        $other = School::create(['name' => 'Other School', 'slug' => 'other', 'subscription_status' => 'active', 'plan' => 'pro']);
        User::factory()->create(['school_id' => $other->id, 'phone' => '0713 000 333'])->assignRole('Principal');
        User::factory()->create(['school_id' => null, 'is_super_admin' => true, 'phone' => '0713 000 444'])->assignRole('Principal');

        $this->school->update(['sms_settings' => ['form_one_staff' => true, 'form_one_roles' => ['Principal'], 'language' => 'sw']]);
        $school = $this->school->fresh();
        $this->assertSame([['phone' => '0764 001 303', 'name' => 'Brown Bukuku'], ['phone' => '0713 000 999', 'name' => 'Second Master']], ParentSms::formOneStaff($school)->all());
        $this->assertSame(['Bursar Nophone', 'Account Only'], ParentSms::staffWithoutPhone($school, ['Principal'])->all());

        $this->send($this->form(['notify' => true]))->assertCreated();
        $this->assertSame(['255764001303,255713000999'], collect($this->texts())->pluck('to')->all());

        $this->actingAs($office)->get(route('sms.automatic'))->assertOk()
            ->assertSee('Told now: Brown Bukuku (0764 001 303), Second Master (0713 000 999).', false)
            ->assertSee('Not told, no valid mobile number on Staff → Edit: Bursar Nophone, Account Only.', false)
            ->assertDontSee('0764 001 303 Head of school', false);
    }

    public function test_the_treasurer_stand_in_for_a_bank_is_from_this_school(): void
    {
        User::factory()->create(['name' => 'Platform Owner', 'phone' => '0713 000 444', 'school_id' => null, 'is_super_admin' => true])->assignRole(Role::findOrCreate('treasurer', 'web'));
        $other = School::create(['name' => 'Other School', 'slug' => 'other', 'subscription_status' => 'active', 'plan' => 'pro']);
        User::factory()->create(['school_id' => $other->id, 'phone' => '0713 000 333', 'fee_bank' => 'nmb'])->assignRole('treasurer');
        $this->staff('treasurer', [], ['name' => 'Treasurer One', 'phone' => '0755 000 002']);

        app()->instance('currentSchool', $this->school);
        try {
            $this->assertSame([['phone' => '0755 000 002', 'name' => 'Treasurer One']], ParentSms::bankAccountants('nmb')->all());
        } finally {
            app()->forgetInstance('currentSchool');
        }
    }

    public function test_the_sms_page_shows_each_banks_accountant_and_the_number_texted(): void
    {
        $office = $this->staff('Admin', ['view students', 'send sms']);
        $department = \App\Models\Department::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Finance']);
        // An old number on the account; two numbers on the staff record: the first is texted.
        $john = $this->staff('accountant', [], ['name' => 'John Chagonja', 'phone' => '0767 750 542', 'fee_bank' => 'crdb']);
        \App\Models\Staff::withoutGlobalScope('school')->forceCreate([
            'school_id' => $this->school->id, 'user_id' => $john->id, 'first_name' => 'John', 'last_name' => 'Chagonja',
            'email' => $john->email, 'phone' => '0752 569 470 / 0713 652 380', 'department_id' => $department->id, 'role' => 'Staff',
            'basic_salary' => 0, 'hire_date' => '2020-01-01',
        ]);
        $this->staff('accountant', [], ['name' => 'Nophone Accountant', 'phone' => null, 'fee_bank' => 'nmb']);
        $this->staff('treasurer', [], ['name' => 'Treasurer One', 'phone' => '0755 000 002']);

        $banks = ParentSms::bankStaff($this->school->fresh());
        $this->assertSame([['phone' => '0752 569 470', 'name' => 'John Chagonja']], $banks['crdb']['told']->all());
        $this->assertFalse($banks['crdb']['stand_in']);
        $this->assertSame([['phone' => '0755 000 002', 'name' => 'Treasurer One']], $banks['nmb']['told']->all());
        $this->assertTrue($banks['nmb']['stand_in']);
        $this->assertSame(['Nophone Accountant'], $banks['nmb']['no_phone']->all());

        $this->actingAs($office)->get(route('sms.automatic'))->assertOk()
            ->assertSee('John Chagonja (0752 569 470).', false)
            ->assertSee('Treasurer One (0755 000 002), standing in as treasurer', false)
            ->assertSee('Not told, no valid mobile number on Staff → Edit: Nophone Accountant.', false)
            ->assertDontSee('0767 750 542', false);
    }

    public function test_every_section_says_who_is_told_with_names_and_numbers(): void
    {
        $office = $this->staff('Admin', ['view students', 'send sms']);
        $class = SchoolClass::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Form 2', 'level' => '2', 'section' => 'A', 'capacity' => 60]);
        $student = fn (string $first, ?string $phone, string $adm) => Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Mussa', 'admission_no' => $adm, 'class_id' => $class->id,
            'academic_session_id' => null, 'phone' => null, 'status' => 'active',
            'guardian_id' => Guardian::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Parent', 'last_name' => $first, 'phone' => $phone])->id,
        ]);
        $student('Asha', '255754123456', '0001');
        $student('Baraka', '0754 00', '0002');                          // no valid number
        $this->send($this->form())->assertCreated();                     // a Form One registration (custodian 0712 345 678)
        $this->school->update(['sms_settings' => ['payment_numbers' => [['phone' => '0764 001 303', 'name' => 'Brown O. Bukuku']], 'language' => 'sw']]);

        $numbers = ParentSms::parentNumbers($this->school->fresh());
        $this->assertSame(['Baraka Mussa', 'Asha Mussa'], $numbers['students']->pluck('student')->all());   // no number first
        $this->assertSame([null, '0754 123 456'], $numbers['students']->pluck('phone')->all());
        $this->assertCount(1, $numbers['form_one']);
        $this->assertNotNull($numbers['form_one'][0]['phone']);

        $this->actingAs($office)->get(route('sms.automatic'))->assertOk()
            ->assertSee("each absent student's parent, on the guardian's phone")
            ->assertSee('1 of 2 students have a valid number', false)
            ->assertSee('1 of 1 form one registrations have a valid number', false)
            ->assertSee('Also told now, for every website payment: Brown O. Bukuku (0764 001 303).', false)
            ->assertSee('Students: 1 of 2 parents can be texted', false)
            ->assertSee('Parent Asha', false)->assertSee('0754 123 456', false)
            ->assertSee('Parent Baraka', false)->assertSee('No valid number', false);
    }

    public function test_fee_reminders_leave_registrations_out(): void
    {
        $this->school->update(['sms_settings' => ['fee_reminder' => true, 'reminder_days' => 3, 'language' => 'sw']]);
        $this->send($this->form())->assertCreated();

        $result = app(ParentSms::class)->feeReminders($this->school->fresh(), \Carbon\Carbon::parse('2027-01-08'));

        $this->assertSame(0, $result['sent']);
    }

    public function test_the_school_deletes_a_test_registration_with_its_bills_and_payments_and_the_website_is_told(): void
    {
        $this->send($this->form(['bus' => null, 'shop' => null, 'pocket_amount' => null]))->assertCreated();
        $api = '/api/public/form-one/kitungwa/registrations/F1-2027-AB12CD';
        foreach (['NMB-1' => 120000, 'NMB-2' => 35000, 'NMB-3' => 200] as $ref => $amount) {
            $this->postJson($api.'/payments', [
                'amount' => $amount, 'method' => 'NMB Bank', 'bank' => 'nmb', 'reference' => $ref, 'payment_date' => now()->toDateString(),
            ], ['X-API-Key' => $this->apiKey])->assertCreated();
        }
        $accountant = $this->staff('accountant', ['view payments', 'verify payments', 'flag payments'], ['fee_bank' => 'nmb']);
        $this->actingAs($accountant)->post(route('finance.payments.verify', Payment::withoutGlobalScope('school')->where('reference', 'NMB-1')->sole()))->assertRedirect();
        $student = $this->registration();
        $this->assertSame(3, Payment::withoutGlobalScope('school')->where('student_id', $student->id)->count());

        // Without "delete students" there is no button and no delete.
        $office = $this->staff('registrar', ['view students', 'edit students']);
        $this->actingAs($office)->get(route('form-one.registrations.show', $student->id))->assertOk()->assertDontSee('Delete this registration');
        $this->actingAs($office)->delete(route('form-one.registrations.destroy', $student->id), ['confirm_reference' => 'F1-2027-AB12CD'])->assertForbidden();

        $admin = $this->staff('school admin', ['view students', 'delete students']);
        $this->actingAs($admin)->get(route('form-one.registrations.show', $student->id))->assertOk()
            ->assertSee('Delete this registration')->assertSee('all 3 payments (TZS 155,200), verified ones too');

        // The reference must be typed.
        $this->actingAs($admin)->from(route('form-one.registrations.show', $student->id))
            ->delete(route('form-one.registrations.destroy', $student->id), ['confirm_reference' => 'F1-2027'])
            ->assertSessionHasErrors('confirm_reference');
        $this->assertNotNull($this->registration());

        $this->actingAs($admin)->delete(route('form-one.registrations.destroy', $student->id), ['confirm_reference' => 'F1-2027-AB12CD'])
            ->assertRedirect(route('form-one.registrations.index', ['year' => 2027]))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'deleted with its 3 payments'));

        $this->assertNull($this->registration());
        $this->assertSame(0, Payment::withoutGlobalScope('school')->where('student_id', $student->id)->count());
        $this->assertSame(0, StudentBill::withoutGlobalScope('school')->where('student_id', $student->id)->count());
        $this->actingAs($accountant)->get(route('finance.payments.review'))->assertOk()->assertDontSee('NMB-2')->assertDontSee('NMB-3');
        $this->actingAs($admin)->get(route('form-one.registrations.index', ['year' => 2027, 'status' => 'all']))->assertOk()->assertDontSee('F1-2027-AB12CD');

        // The website is told it was deleted, and cannot make it again.
        $this->getJson($api, ['X-API-Key' => $this->apiKey])->assertStatus(410)->assertJsonPath('code', 'deleted');
        $this->postJson($api.'/payments', [
            'amount' => 1000, 'method' => 'NMB Bank', 'reference' => 'NMB-9', 'payment_date' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertStatus(410)->assertJsonPath('code', 'deleted');
        $this->postJson($api.'/plan', ['fee_plan' => 'annual'], ['X-API-Key' => $this->apiKey])->assertStatus(410);
        $this->send($this->form())->assertStatus(410)->assertJsonPath('code', 'deleted');
        $this->assertNull($this->registration());
        $this->deleteJson($api, [], ['X-API-Key' => $this->apiKey])->assertOk()->assertJsonPath('deleted', true);
    }

    public function test_the_website_deletes_a_bill_through_the_api_and_an_admission_number_is_freed(): void
    {
        $this->send($this->form())->assertCreated();
        $student = $this->registration();
        $student->forceFill(['status' => 'active', 'admission_no' => 'KASS/2027/0001', 'class_id' => $this->form1->id])->save();

        $this->deleteJson('/api/public/form-one/kitungwa/registrations/F1-2027-AB12CD', ['by' => 'Head teacher'], ['X-API-Key' => $this->apiKey])
            ->assertOk()->assertJsonPath('deleted', true)->assertJsonPath('payments', 0);

        $deleted = FormOneRegistrations::deleted($this->school, 'F1-2027-AB12CD');
        $this->assertNull($deleted->admission_no);
        $this->assertSame('KASS/2027/0001', $deleted->registration['deleted_admission_no']);
        $this->assertSame('School website (Head teacher)', $deleted->registration['deleted_by']);
        $this->assertSame(0, StudentBill::withoutGlobalScope('school')->where('student_id', $student->id)->count());
        $this->deleteJson('/api/public/form-one/kitungwa/registrations/NOPE', [], ['X-API-Key' => $this->apiKey])->assertNotFound();
    }

    public function test_the_fee_list_for_the_joining_form(): void
    {
        $this->getJson('/api/public/form-one/kitungwa/fees?year=2027', ['X-API-Key' => $this->apiKey])->assertOk()
            ->assertJsonPath('offers_plans', true)
            ->assertJsonPath('totals.term1', 1380000)
            ->assertJsonPath('totals.annual', 2580000)
            ->assertJsonPath('fees.1.term', 2);
        $this->getJson('/api/public/form-one/kitungwa/registrations/NOPE', ['X-API-Key' => $this->apiKey])->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->getJson('/api/public/form-one/kitungwa/fees?year=2027')->assertUnauthorized();
    }
}
