<?php

namespace Tests\Feature\Api;

use App\Models\Bill;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\FeeAccount;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The school website's continuing-students fees: a parent opens a student's
 * fees with the admission number and a phone ShulePRO knows, records a bank
 * payment, and ShulePRO's accountant verifies it on Payments → Review.
 */
class StudentFeesControllerTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private SchoolClass $class;
    private Student $student;
    private string $apiKey = 'test-shared-key';

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config(['services.public_api.key' => $this->apiKey]);

        $this->school = $this->makeSchool('kitungwa');
        $this->class = SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => 'Form 1', 'level' => '1', 'section' => 'A', 'capacity' => 60,
        ]);
        $guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => '0754 123 456']);
        $this->student = $this->makeStudent($this->school, '0001', ['guardian_id' => $guardian->id]);
    }

    private function makeSchool(string $slug): School
    {
        return School::create(['name' => ucfirst($slug), 'slug' => $slug, 'subscription_status' => 'active', 'plan' => 'pro']);
    }

    private function makeStudent(School $school, string $admissionNo, array $extra = []): Student
    {
        return Student::factory()->create(array_merge([
            'school_id' => $school->id,
            'admission_no' => $admissionNo,
            'first_name' => 'Asha',
            'middle_name' => null,
            'last_name' => 'Mussa',
            'class_id' => $this->class->id ?? null,
            'academic_session_id' => null,
            'phone' => null,
            'status' => 'active',
        ], $extra));
    }

    private function bill(Student $student, string $title, float $total, string $due): StudentBill
    {
        $bill = Bill::withoutGlobalScope('school')->create([
            'school_id' => $student->school_id, 'title' => $title, 'amount' => $total, 'class_id' => $student->class_id, 'due_date' => $due,
        ]);
        $row = StudentBill::withoutGlobalScope('school')->create([
            'school_id' => $student->school_id, 'student_id' => $student->id, 'bill_id' => $bill->id,
            'total_amount' => $total, 'amount_paid' => 0, 'balance' => $total, 'status' => 'unpaid', 'due_date' => $due,
        ]);

        return $row;
    }

    private function api(string $path, array $data, ?array $headers = null)
    {
        return $this->postJson("/api/public/student-fees/{$this->school->slug}/{$path}", $data, $headers ?? ['X-API-Key' => $this->apiKey]);
    }

    private function payment(array $overrides = []): array
    {
        return array_merge([
            'admission_no' => '0001',
            'phone' => '0754123456',
            'amount' => 500000,
            'method' => 'NMB',
            'reference' => 'NMB-778899',
            'payment_date' => now()->toDateString(),
            'payer_name' => 'Mussa Juma',
        ], $overrides);
    }

    public function test_the_api_key_is_required(): void
    {
        $this->api('lookup', ['admission_no' => '0001', 'phone' => '0754123456'], ['X-API-Key' => 'wrong'])
            ->assertStatus(401);
    }

    public function test_lookup_accepts_the_guardian_phone_in_any_format(): void
    {
        FeeAccount::setBroughtForward($this->student, 2026, 378000);
        $this->bill($this->student, 'School fees 2027 term 1', 1380000, '2027-01-10');

        foreach (['0754123456', '+255 754 123 456', '255754123456'] as $phone) {
            $this->api('lookup', ['admission_no' => '0001', 'phone' => $phone])
                ->assertOk()
                ->assertJsonPath('student.name', 'Asha Mussa')
                ->assertJsonPath('student.class', 'Form 1')
                ->assertJsonPath('bills.0.title', 'Balance brought forward from 2026')
                ->assertJsonPath('bills.0.carried_from_year', 2026)
                ->assertJsonPath('bills.1.title', 'School fees 2027 term 1')
                ->assertJsonPath('totals.balance', 1758000);
        }
    }

    public function test_lookup_refuses_a_phone_the_school_does_not_have(): void
    {
        $this->api('lookup', ['admission_no' => '0001', 'phone' => '0711000000'])
            ->assertStatus(422)->assertJsonPath('code', 'phone_mismatch')
            ->assertJsonMissingPath('bills');
    }

    public function test_the_year_end_sheet_phones_also_open_the_fees(): void
    {
        $this->student->update(['billing_phones' => ['255688111222']]);

        $this->api('lookup', ['admission_no' => '0001', 'phone' => '0688 111 222'])->assertOk();
    }

    public function test_a_student_without_any_phone_on_record_is_explained(): void
    {
        $this->makeStudent($this->school, '0002', ['guardian_id' => null]);

        $this->api('lookup', ['admission_no' => '0002', 'phone' => '0754123456'])
            ->assertStatus(422)->assertJsonPath('code', 'no_phone_on_record');
    }

    public function test_unknown_inactive_and_other_schools_students_are_not_found(): void
    {
        $this->makeStudent($this->school, '0003', ['status' => 'graduated', 'phone' => '0754123456']);
        $other = $this->makeSchool('other-school');
        $this->makeStudent($other, '0004', ['phone' => '0754123456']);

        foreach (['9999', '0003', '0004'] as $admissionNo) {
            $this->api('lookup', ['admission_no' => $admissionNo, 'phone' => '0754123456'])
                ->assertNotFound()->assertJsonPath('code', 'not_found');
        }
    }

    public function test_a_credit_brought_forward_lowers_the_balance(): void
    {
        FeeAccount::setBroughtForward($this->student, 2026, -300000);
        $this->bill($this->student, 'School fees 2027 term 1', 1380000, '2027-01-10');

        $this->api('lookup', ['admission_no' => '0001', 'phone' => '0754123456'])
            ->assertOk()
            ->assertJsonPath('bills.0.title', 'Credit brought forward from 2026 (paid in advance)')
            ->assertJsonPath('bills.0.balance', -300000)
            ->assertJsonPath('bills.0.status', 'overpaid')
            ->assertJsonPath('totals.balance', 1080000);
    }

    public function test_a_parent_payment_waits_for_verification(): void
    {
        $this->bill($this->student, 'School fees 2027 term 1', 1380000, '2027-01-10');

        $this->api('payments', $this->payment())
            ->assertCreated()
            ->assertJsonPath('payments.0.state', 'waiting')
            ->assertJsonPath('totals.awaiting_verification', 500000)
            ->assertJsonPath('totals.balance', 1380000);

        $payment = Payment::withoutGlobalScope('school')->sole();
        $this->assertSame('pending', $payment->status);
        $this->assertSame(FeeAccount::SOURCE_WEBSITE, $payment->source);
        $this->assertFalse($payment->applied);
        $this->assertNull($payment->student_bill_id);
        $this->assertSame($this->school->id, $payment->school_id);
        $this->assertSame($this->class->id, $payment->class_id);
        $this->assertSame('NMB', $payment->payment_method);
        $this->assertSame('Mussa Juma', $payment->payer_name);
    }

    public function test_the_same_bank_reference_is_not_recorded_twice(): void
    {
        $this->api('payments', $this->payment())->assertCreated();

        $this->api('payments', $this->payment(['reference' => ' nmb-778899 ']))
            ->assertStatus(422)->assertJsonPath('code', 'duplicate_reference');
        $this->assertSame(1, Payment::withoutGlobalScope('school')->count());
    }

    public function test_a_payment_needs_the_right_phone_and_valid_details(): void
    {
        $this->api('payments', $this->payment(['phone' => '0711000000']))
            ->assertStatus(422)->assertJsonPath('code', 'phone_mismatch');
        $this->api('payments', $this->payment(['amount' => 0, 'reference' => '', 'payment_date' => now()->addDay()->toDateString()]))
            ->assertStatus(422)->assertJsonValidationErrors(['amount', 'reference', 'payment_date']);

        $this->assertSame(0, Payment::withoutGlobalScope('school')->count());
    }

    public function test_verifying_spreads_a_website_payment_over_the_oldest_bills_first(): void
    {
        $carried = FeeAccount::setBroughtForward($this->student, 2026, 378000);
        $term1 = $this->bill($this->student, 'School fees 2027 term 1', 1380000, '2027-01-10');
        $term2 = $this->bill($this->student, 'School fees 2027 term 2', 1395000, '2027-07-01');
        $this->api('payments', $this->payment(['amount' => 1000000]))->assertCreated();

        $this->verifyAs($this->accountant(), Payment::withoutGlobalScope('school')->sole())
            ->assertSessionHas('success');

        $this->assertEqualsWithDelta(0, $carried->fresh()->balance, 0.01);
        $this->assertSame('paid', $carried->fresh()->status);
        $this->assertEqualsWithDelta(758000, $term1->fresh()->balance, 0.01);
        $this->assertSame('partial', $term1->fresh()->status);
        $this->assertEqualsWithDelta(1395000, $term2->fresh()->balance, 0.01);

        $rows = Payment::withoutGlobalScope('school')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([$carried->id, $term1->id], $rows->pluck('student_bill_id')->all());
        $this->assertSame([378000.0, 622000.0], $rows->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $this->assertTrue($rows->every(fn ($p) => $p->status === 'verified' && $p->applied && $p->reference === 'NMB-778899'));

        $this->api('lookup', ['admission_no' => '0001', 'phone' => '0754123456'])
            ->assertJsonPath('totals.balance', 2153000)
            ->assertJsonPath('totals.awaiting_verification', 0);
    }

    public function test_verifying_twice_does_not_count_the_money_twice(): void
    {
        $term1 = $this->bill($this->student, 'School fees 2027 term 1', 1380000, '2027-01-10');
        $this->api('payments', $this->payment())->assertCreated();
        $payment = Payment::withoutGlobalScope('school')->sole();

        $this->verifyAs($this->accountant(), $payment);
        $this->verifyAs($this->accountant(), $payment);

        $this->assertEqualsWithDelta(880000, $term1->fresh()->balance, 0.01);
        $this->assertSame(1, Payment::withoutGlobalScope('school')->count());
    }

    public function test_money_beyond_every_bill_is_kept_as_credit(): void
    {
        $this->api('payments', $this->payment(['amount' => 200000]))->assertCreated();

        $this->verifyAs($this->accountant(), Payment::withoutGlobalScope('school')->sole());

        $row = StudentBill::withoutGlobalScope('school')->sole();
        $this->assertSame('Paid in advance', $row->notes);
        $this->assertEqualsWithDelta(-200000, $row->balance, 0.01);
        $this->assertSame('overpaid', $row->status);
    }

    public function test_a_flagged_website_payment_is_not_counted(): void
    {
        $term1 = $this->bill($this->student, 'School fees 2027 term 1', 1380000, '2027-01-10');
        $this->api('payments', $this->payment())->assertCreated();
        $payment = Payment::withoutGlobalScope('school')->sole();

        $this->actingAs($this->accountant())
            ->post(route('finance.payments.flag', $payment), ['note' => 'Not on the bank statement'])
            ->assertSessionHas('success');

        $this->assertEqualsWithDelta(1380000, $term1->fresh()->balance, 0.01);
        $this->api('lookup', ['admission_no' => '0001', 'phone' => '0754123456'])
            ->assertJsonPath('payments.0.state', 'not_accepted')
            ->assertJsonPath('totals.awaiting_verification', 0);

        // The same reference can be sent again once the first one was not accepted.
        $this->api('payments', $this->payment())->assertCreated();
    }

    public function test_the_review_page_shows_website_payments(): void
    {
        $this->api('payments', $this->payment())->assertCreated();

        $this->actingAs($this->accountant())
            ->get(route('finance.payments.review'))
            ->assertOk()
            ->assertSee('Website')
            ->assertSee('NMB-778899')
            ->assertSee('Asha')
            ->assertSee('Mussa Juma');
    }

    public function test_the_payment_list_and_receipt_show_a_waiting_website_payment(): void
    {
        $this->api('payments', $this->payment())->assertCreated();
        $payment = Payment::withoutGlobalScope('school')->sole();
        $user = $this->accountant();
        $user->givePermissionTo(Permission::findOrCreate('view payments', 'web'));

        $this->actingAs($user)->get(route('finance.payments.index'))
            ->assertOk()->assertSee('Awaiting verification')->assertSee('Parent (website)');
        $this->actingAs($user)->get(route('finance.payments.receipt', $payment->id))
            ->assertOk()->assertSee('Not yet in the student')->assertSee('NMB-778899');
    }

    public function test_the_receipt_sms_quotes_the_whole_payment_and_the_whole_balance(): void
    {
        $this->school->update(['sms_settings' => ['receipt' => true, 'language' => 'en']]);
        FeeAccount::setBroughtForward($this->student, 2026, 378000);
        $this->bill($this->student, 'School fees 2027 term 1', 1380000, '2027-01-10');
        $this->api('payments', $this->payment(['amount' => 1000000]))->assertCreated();

        $sent = [];
        $this->mock(SmsService::class, function ($mock) use (&$sent) {
            $mock->shouldReceive('sendSingle')->once()->andReturnUsing(function ($phone, $message) use (&$sent) {
                $sent[] = [$phone, $message];

                return ['sent' => 1];
            });
        });

        $this->verifyAs($this->accountant(), Payment::withoutGlobalScope('school')->sole());

        $this->assertCount(1, $sent);
        $this->assertSame('0754 123 456', $sent[0][0]);
        $this->assertStringContainsString('Dear parent, we have received TZS 1,000,000 for Asha Mussa\'s fees. Balance: TZS 758,000. Receipt #', $sent[0][1]);
    }

    private function accountant(): User
    {
        config(['tenancy.default_school_id' => $this->school->id]);
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole(Role::findOrCreate('accountant', 'web'));
        foreach (['verify payments', 'flag payments', 'view finance dashboard'] as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }

        return $user;
    }

    private function verifyAs(User $user, Payment $payment)
    {
        return $this->actingAs($user)->post(route('finance.payments.verify', $payment));
    }
}
