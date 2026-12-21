<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\PocketMoneyRequest;
use App\Models\PocketTransaction;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\PocketMoney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Parents tell the school about pocket money on the school website (Form One
 * and continuing students); the cashier approves the amount received, which
 * becomes a deposit on the student's pocket money, or rejects the notice.
 */
class PocketMoneyRequestsTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private SchoolClass $form1;
    private Student $student;
    private string $apiKey = 'test-shared-key';

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config(['services.public_api.key' => $this->apiKey]);

        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);
        $form2 = SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => 'Form 2', 'level' => '2', 'section' => 'A', 'capacity' => 60,
        ]);
        $this->form1 = SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => 'Form 1', 'level' => '1', 'section' => 'A', 'capacity' => 60,
        ]);
        $guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => '0754 123 456']);
        $this->student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => '0001', 'first_name' => 'Asha', 'middle_name' => null,
            'last_name' => 'Mussa', 'class_id' => $form2->id, 'academic_session_id' => null, 'phone' => null,
            'status' => 'active', 'guardian_id' => $guardian->id,
        ]);
        PocketTransaction::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'student_id' => $this->student->id, 'type' => 'deposit',
            'amount' => 20000, 'balance_after' => 20000, 'note' => 'Opening',
        ]);
    }

    private function send(array $data = [])
    {
        return $this->postJson('/api/public/student-fees/kitungwa/pocket-money', array_merge([
            'admission_no' => '0001', 'phone' => '0754123456', 'amount' => 50000, 'method' => 'nmb',
            'reference' => 'NMB123', 'paid_on' => now()->toDateString(), 'payer_name' => 'Juma Mussa',
        ], $data), ['X-API-Key' => $this->apiKey]);
    }

    private function sendFormOne(array $data = [])
    {
        return $this->postJson('/api/public/student-fees/kitungwa/form-one/pocket-money', array_merge([
            'form_one_reference' => 'F1-2027-0042', 'student_name' => 'Neema John Paulo', 'phone' => '0712000111',
            'amount' => 60000, 'method' => 'cash', 'paid_on' => now()->addDays(20)->toDateString(),
        ], $data), ['X-API-Key' => $this->apiKey]);
    }

    private function cashier(array $permissions = ['view pocket money', 'manage pocket money']): User
    {
        $user = User::factory()->create(['school_id' => $this->school->id, 'name' => 'Rehema Cashier']);
        $user->assignRole(Role::findOrCreate('cashier', 'web'));
        foreach ($permissions as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }

        return $user;
    }

    private function notice(): PocketMoneyRequest
    {
        return PocketMoneyRequest::withoutGlobalScope('school')->latest('id')->firstOrFail();
    }

    public function test_a_parent_notice_waits_for_the_cashier_and_shows_on_the_website(): void
    {
        $this->send()->assertCreated()
            ->assertJsonPath('pocket.balance', 20000)
            ->assertJsonPath('pocket.requests.0.status', 'pending')
            ->assertJsonPath('pocket.requests.0.amount', 50000)
            ->assertJsonPath('pocket.requests.0.method', 'nmb');

        $notice = $this->notice();
        $this->assertSame($this->student->id, $notice->student_id);
        $this->assertSame('website', $notice->source);
        $this->assertSame(20000.0, PocketMoney::balance($this->student->id));

        // The fees lookup carries the pocket money too.
        $this->postJson('/api/public/student-fees/kitungwa/lookup', ['admission_no' => '0001', 'phone' => '+255754123456'], ['X-API-Key' => $this->apiKey])
            ->assertOk()
            ->assertJsonPath('pocket.balance', 20000)
            ->assertJsonPath('pocket.movements.0.type', 'deposit')
            ->assertJsonPath('pocket.requests.0.reference', 'NMB123');
    }

    public function test_notices_are_checked(): void
    {
        $this->send(['reference' => ''])->assertStatus(422)->assertJsonValidationErrors('reference');
        $this->send(['paid_on' => now()->addDay()->toDateString()])->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $this->send(['method' => 'mpesa'])->assertStatus(422)->assertJsonValidationErrors('method');
        $this->send(['amount' => 500])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->send(['phone' => '0700000000'])->assertStatus(422)->assertJsonPath('code', 'phone_mismatch');

        // Cash to hand in later needs no reference and may be dated ahead.
        $this->send(['method' => 'cash', 'reference' => null, 'paid_on' => now()->addWeek()->toDateString()])->assertCreated();

        $this->send()->assertCreated();
        $this->send(['reference' => ' nmb123 '])->assertStatus(422)->assertJsonPath('code', 'duplicate_reference');

        foreach (range(1, 3) as $i) {
            $this->send(['reference' => "R{$i}"])->assertCreated();
        }
        $this->send(['reference' => 'R9'])->assertStatus(422)->assertJsonPath('code', 'too_many_pending');
    }

    public function test_the_cashier_approves_the_amount_received(): void
    {
        $this->send();
        $notice = $this->notice();
        $cashier = $this->cashier();

        $this->actingAs($cashier)->get(route('finance.pocket.requests.index'))
            ->assertOk()->assertSee('Asha')->assertSee('NMB123')->assertSee('Pocket money now: TZS 20,000');

        $this->actingAs($cashier)->post(route('finance.pocket.requests.approve', $notice), ['amount_received' => 45000])
            ->assertSessionHas('success');

        $notice->refresh();
        $this->assertSame(PocketMoneyRequest::APPROVED, $notice->status);
        $this->assertSame(45000.0, (float) $notice->amount_received);
        $this->assertSame($cashier->id, $notice->reviewed_by);
        $this->assertSame(65000.0, PocketMoney::balance($this->student->id));
        $deposit = PocketTransaction::withoutGlobalScope('school')->find($notice->pocket_transaction_id);
        $this->assertSame('deposit', $deposit->type);
        $this->assertSame($cashier->id, $deposit->performed_by);
        $this->assertStringContainsString('NMB123', $deposit->note);

        // Approving twice adds nothing.
        $this->actingAs($cashier)->post(route('finance.pocket.requests.approve', $notice), ['amount_received' => 45000])
            ->assertSessionHas('error');
        $this->assertSame(65000.0, PocketMoney::balance($this->student->id));

        $this->postJson('/api/public/student-fees/kitungwa/lookup', ['admission_no' => '0001', 'phone' => '0754123456'], ['X-API-Key' => $this->apiKey])
            ->assertJsonPath('pocket.balance', 65000)
            ->assertJsonPath('pocket.requests.0.status', 'approved')
            ->assertJsonPath('pocket.requests.0.amount_received', 45000);
    }

    public function test_the_cashier_rejects_with_a_reason_the_parent_sees(): void
    {
        $this->send();
        $notice = $this->notice();

        $this->actingAs($this->cashier())->post(route('finance.pocket.requests.reject', $notice), ['review_note' => 'Not on the bank statement.'])
            ->assertSessionHas('success');

        $this->assertSame(PocketMoneyRequest::REJECTED, $notice->fresh()->status);
        $this->assertSame(20000.0, PocketMoney::balance($this->student->id));
        $this->postJson('/api/public/student-fees/kitungwa/lookup', ['admission_no' => '0001', 'phone' => '0754123456'], ['X-API-Key' => $this->apiKey])
            ->assertJsonPath('pocket.requests.0.status', 'rejected')
            ->assertJsonPath('pocket.requests.0.review_note', 'Not on the bank statement.');

        // A rejected reference may be sent again.
        $this->send()->assertCreated();
    }

    public function test_only_the_cashier_can_approve(): void
    {
        $this->send();
        $viewer = $this->cashier(['view pocket money']);

        $this->actingAs($viewer)->get(route('finance.pocket.requests.index'))->assertOk()->assertSee('Waiting for the cashier');
        $this->actingAs($viewer)->post(route('finance.pocket.requests.approve', $this->notice()), ['amount_received' => 50000])->assertForbidden();
        $this->assertSame(PocketMoneyRequest::PENDING, $this->notice()->status);
    }

    public function test_form_one_notices_are_linked_to_the_student_when_approved(): void
    {
        $this->sendFormOne()->assertCreated()
            ->assertJsonPath('pocket.linked', false)
            ->assertJsonPath('pocket.requests.0.status', 'pending')
            ->assertJsonPath('pocket.requests.0.method', 'cash');
        $this->postJson('/api/public/student-fees/kitungwa/form-one/pocket-money/status', ['form_one_reference' => 'F1-2027-0042'], ['X-API-Key' => $this->apiKey])
            ->assertOk()->assertJsonPath('pocket.requests.0.amount', 60000)->assertJsonPath('pocket.balance', null);
        $notice = $this->notice();
        $this->assertNull($notice->student_id);

        // The student reports and is admitted into ShulePRO.
        $neema = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => '0400', 'first_name' => 'Neema', 'middle_name' => 'John',
            'last_name' => 'Paulo', 'class_id' => $this->form1->id, 'academic_session_id' => null, 'status' => 'active',
            'guardian_id' => Guardian::factory()->create(['school_id' => $this->school->id])->id,
        ]);
        $cashier = $this->cashier();

        $this->actingAs($cashier)->get(route('finance.pocket.requests.index'))
            ->assertOk()->assertSee('F1-2027-0042')->assertSee('Name matches Neema Paulo', false);

        $this->actingAs($cashier)->post(route('finance.pocket.requests.approve', $notice), ['amount_received' => 60000])
            ->assertSessionHasErrors('student_id');
        $this->actingAs($cashier)->post(route('finance.pocket.requests.approve', $notice), ['amount_received' => 60000, 'student_id' => $neema->id])
            ->assertSessionHas('success');

        $this->assertSame($neema->id, $notice->fresh()->student_id);
        $this->assertSame(60000.0, PocketMoney::balance($neema->id));
        $this->postJson('/api/public/student-fees/kitungwa/form-one/pocket-money/status', ['form_one_reference' => 'F1-2027-0042'], ['X-API-Key' => $this->apiKey])
            ->assertJsonPath('pocket.linked', true)
            ->assertJsonPath('pocket.balance', 60000)
            ->assertJsonPath('pocket.requests.0.status', 'approved');
    }

    public function test_the_api_needs_the_key(): void
    {
        $this->postJson('/api/public/student-fees/kitungwa/form-one/pocket-money/status', ['form_one_reference' => 'F1-2027-0042'])
            ->assertUnauthorized();
    }
}
