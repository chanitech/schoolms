<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Support\FeeBanks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Accountants work by bank: each sees, verifies and flags only the payments
 * made through their bank; the treasurer's office sees every bank.
 */
class BankAccountantsTest extends TestCase
{
    use RefreshDatabase;

    private string $apiKey = 'test-public-key';
    private School $school;
    private SchoolClass $class;
    private Student $student;
    private StudentBill $bill;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config(['services.public_api.key' => $this->apiKey]);
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);

        $this->class = SchoolClass::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Form 2', 'level' => '2', 'section' => 'A', 'capacity' => 60]);
        $guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => '0754123456']);
        $this->student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => '0001', 'class_id' => $this->class->id,
            'academic_session_id' => null, 'guardian_id' => $guardian->id, 'phone' => null, 'status' => 'active',
        ]);
        $this->bill = StudentBill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'student_id' => $this->student->id, 'bill_id' => null,
            'total_amount' => 1380000, 'amount_paid' => 0, 'balance' => 1380000, 'status' => 'unpaid', 'notes' => 'School Fees Term 1',
        ]);

        $accountant = Role::findOrCreate('accountant', 'web');
        $treasurer = Role::findOrCreate('treasurer', 'web');
        foreach (['view payments', 'record payments', 'verify payments', 'flag payments'] as $name) {
            $permission = Permission::findOrCreate($name, 'web');
            $accountant->givePermissionTo($permission);
            $treasurer->givePermissionTo($permission);
        }
        $treasurer->givePermissionTo(Permission::findOrCreate('view finance dashboard', 'web'));
    }

    private function user(string $role, ?string $bank = null): User
    {
        $user = User::factory()->create(['school_id' => $this->school->id, 'fee_bank' => $bank]);
        $user->assignRole($role);

        return $user;
    }

    private function payment(?string $bank, string $reference, array $extra = []): Payment
    {
        return Payment::withoutGlobalScope('school')->create(array_merge([
            'school_id' => $this->school->id, 'student_id' => $this->student->id, 'student_bill_id' => $this->bill->id,
            'class_id' => $this->class->id, 'amount' => 100000, 'payment_method' => 'bank_transfer', 'bank' => $bank,
            'reference' => $reference, 'payment_date' => now(), 'status' => 'pending',
        ], $extra));
    }

    public function test_banks_are_read_from_what_people_write(): void
    {
        $this->assertSame('nmb', FeeBanks::fromText('NMB Bank'));
        $this->assertSame('crdb', FeeBanks::fromText('crdb'));
        $this->assertSame('nbc', FeeBanks::fromText('Deposit at NBC Kahama'));
        $this->assertNull(FeeBanks::fromText('mobile_money'));
        $this->assertNull(FeeBanks::fromText(null));
    }

    public function test_each_accountant_sees_and_verifies_only_their_banks_payments(): void
    {
        $nmb = $this->payment('nmb', 'NMB-REF-1');
        $crdb = $this->payment('crdb', 'CRDB-REF-1');
        $none = $this->payment(null, 'CASH-1');
        $suzan = $this->user('accountant', 'nmb');

        $this->actingAs($suzan)->get(route('finance.payments.review'))->assertOk()
            ->assertSee('NMB-REF-1')->assertDontSee('CRDB-REF-1')->assertDontSee('CASH-1')
            ->assertSee('NMB Bank only');
        $this->get(route('finance.payments.index'))->assertOk()
            ->assertSee('NMB Bank payments only')->assertSee('NMB Bank')->assertDontSee('CRDB Bank</td>', false);

        $this->post(route('finance.payments.verify', $crdb))->assertForbidden();
        $this->post(route('finance.payments.flag', $crdb), ['note' => 'not ours'])->assertForbidden();
        $this->get(route('finance.payments.receipt', $crdb->id))->assertForbidden();
        $this->assertSame('pending', $crdb->fresh()->status);

        $this->post(route('finance.payments.verify', $nmb))->assertSessionHas('success', 'Payment verified.');
        $this->assertSame('verified', $nmb->fresh()->status);
        $this->assertSame($suzan->id, $nmb->fresh()->verified_by);
        $this->get(route('finance.payments.receipt', $nmb->id))->assertOk()->assertSee('NMB Bank');
        $this->assertSame('pending', $none->fresh()->status);
    }

    public function test_the_treasurer_sees_every_bank_and_can_filter(): void
    {
        $this->payment('nmb', 'NMB-REF-1');
        $this->payment('crdb', 'CRDB-REF-1');
        $this->payment(null, 'CASH-1');
        $this->actingAs($this->user('treasurer'));

        $this->get(route('finance.payments.review'))->assertSee('NMB-REF-1')->assertSee('CRDB-REF-1')->assertSee('CASH-1');
        $this->get(route('finance.payments.review', ['bank' => 'crdb']))->assertSee('CRDB-REF-1')->assertDontSee('NMB-REF-1');
        $this->get(route('finance.payments.index', ['bank' => 'none']))->assertDontSee('NMB Bank</td>', false);
    }

    public function test_an_accountant_without_a_bank_or_class_sees_nothing_to_verify(): void
    {
        $nmb = $this->payment('nmb', 'NMB-REF-1');
        $this->actingAs($this->user('accountant'));

        $this->get(route('finance.payments.review'))->assertOk()->assertDontSee('NMB-REF-1');
        $this->post(route('finance.payments.verify', $nmb))->assertForbidden();
    }

    public function test_a_website_payment_goes_to_its_banks_accountant_and_verifying_spreads_it(): void
    {
        $this->postJson('/api/public/student-fees/kitungwa/payments', [
            'admission_no' => '0001', 'phone' => '0754123456', 'amount' => 500000, 'method' => 'CRDB Bank',
            'reference' => 'CRDB778899', 'payment_date' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertCreated();

        $payment = Payment::withoutGlobalScope('school')->where('reference', 'CRDB778899')->sole();
        $this->assertSame('crdb', $payment->bank);

        $this->actingAs($this->user('accountant', 'nmb'))->post(route('finance.payments.verify', $payment))->assertForbidden();

        $this->actingAs($this->user('accountant', 'crdb'))->get(route('finance.payments.review'))->assertSee('CRDB778899');
        $this->post(route('finance.payments.verify', $payment))
            ->assertSessionHas('success', 'Website payment verified and added to the student\'s bills.');
        $this->assertEquals(500000, (float) $this->bill->fresh()->amount_paid);
    }

    public function test_an_accountant_records_payments_of_their_own_bank(): void
    {
        $this->actingAs($this->user('accountant', 'nbc'))
            ->get(route('finance.payments.create.individual', $this->bill))->assertOk()
            ->assertSee('You record and verify NBC Bank payments.');

        $this->post(route('finance.payments.store.individual'), [
            'student_bill_id' => $this->bill->id, 'amount' => 200000, 'payment_method' => 'bank_transfer', 'bank' => 'crdb', 'reference' => 'NBC-55',
        ])->assertRedirect();

        $this->assertSame('nbc', Payment::withoutGlobalScope('school')->where('reference', 'NBC-55')->sole()->bank);
    }

    public function test_the_migration_reads_the_bank_of_older_payments(): void
    {
        $old = $this->payment(null, 'OLD-1', ['payment_method' => 'NMB Bank']);
        $cash = $this->payment(null, 'OLD-2', ['payment_method' => 'cash']);

        (require database_path('migrations/2026_12_22_000000_add_fee_banks_for_accountants.php'))->up();

        $this->assertSame('nmb', $old->fresh()->bank);
        $this->assertNull($cash->fresh()->bank);
    }

    public function test_parents_see_the_accountants_number_from_the_staff_record(): void
    {
        $suzan = $this->user('accountant');
        $suzan->forceFill(['first_name' => 'Suzan', 'last_name' => 'Marwa', 'fee_bank' => 'nmb', 'phone' => '0682 000 111'])->save();
        $department = \App\Models\Department::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Finance']);
        \App\Models\Staff::withoutGlobalScope('school')->forceCreate([
            'school_id' => $this->school->id, 'user_id' => $suzan->id, 'first_name' => 'Suzan', 'last_name' => 'Marwa',
            'email' => $suzan->email, 'phone' => '0786 214 171', 'department_id' => $department->id, 'role' => 'Staff',
            'basic_salary' => 0, 'hire_date' => '2020-01-01',
        ]);

        $this->assertSame(['nmb' => [['name' => 'Suzan Marwa', 'phone' => '0786214171']]], \App\Services\FormOneRegistrations::bankContacts($this->school));
    }

    public function test_the_staff_page_gives_an_accountant_a_bank(): void
    {
        $admin = $this->user('treasurer');
        $admin->givePermissionTo(Permission::findOrCreate('edit staff', 'web'), Permission::findOrCreate('view staff', 'web'));
        $department = \App\Models\Department::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Finance']);
        $suzanUser = $this->user('accountant');
        $staff = \App\Models\Staff::withoutGlobalScope('school')->forceCreate([
            'school_id' => $this->school->id, 'user_id' => $suzanUser->id, 'first_name' => 'Suzan', 'last_name' => 'Marwa',
            'email' => $suzanUser->email, 'phone' => '0786214171', 'department_id' => $department->id, 'role' => 'Staff',
            'basic_salary' => 0, 'hire_date' => '2020-01-01',
        ]);

        $this->actingAs($admin)->get(route('staff.edit', $staff))->assertOk()->assertSee('Fees bank (accountants)');
        $this->put(route('staff.update', $staff), [
            'first_name' => 'Suzan', 'last_name' => 'Marwa', 'email' => $suzanUser->email, 'phone' => '0786214171',
            'department_id' => $department->id, 'roles' => ['accountant'], 'fee_bank' => 'nmb',
            'basic_salary' => 0, 'hire_date' => '2020-01-01',
        ])->assertRedirect(route('staff.index'));

        $this->assertSame('nmb', $suzanUser->fresh()->fee_bank);
        $this->get(route('staff.index'))->assertSee('NMB Bank');

        $this->put(route('staff.update', $staff), [
            'first_name' => 'Suzan', 'last_name' => 'Marwa', 'email' => $suzanUser->email, 'phone' => '0786214171',
            'department_id' => $department->id, 'roles' => ['accountant'], 'fee_bank' => 'equity',
            'basic_salary' => 0, 'hire_date' => '2020-01-01',
        ])->assertSessionHasErrors('fee_bank');
    }
}
