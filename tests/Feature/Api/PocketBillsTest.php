<?php

namespace Tests\Feature\Api;

use App\Models\Bill;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\PocketMoneyRequest;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\FeeAccount;
use App\Services\PocketMoney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Pocket money a parent puts on the student's account on the school website:
 * a "pocket" bill paid after the fees, the bus and the shop. Money that lands
 * on it waits for the cashier, like a parent's own notice.
 */
class PocketBillsTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private Student $student;
    private string $apiKey = 'test-shared-key';

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config(['services.public_api.key' => $this->apiKey]);

        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);
        $class = SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => 'Form 2', 'level' => '2', 'section' => 'A', 'capacity' => 60,
        ]);
        $guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => '0754 123 456']);
        $this->student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => '0001', 'first_name' => 'Asha', 'middle_name' => null,
            'last_name' => 'Mussa', 'class_id' => $class->id, 'academic_session_id' => null, 'phone' => null,
            'status' => 'active', 'guardian_id' => $guardian->id,
        ]);
        $bill = Bill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'title' => 'School Fees Term 1', 'amount' => 100000, 'class_id' => $class->id,
        ]);
        StudentBill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'student_id' => $this->student->id, 'bill_id' => $bill->id,
            'total_amount' => 100000, 'amount_paid' => 0, 'balance' => 100000, 'status' => 'unpaid',
        ]);
    }

    private function choose(array $data)
    {
        return $this->postJson('/api/public/student-fees/kitungwa/extras', array_merge([
            'admission_no' => '0001', 'phone' => '0754123456', 'year' => 2027, 'uses_bus' => false, 'uses_shop' => false,
        ], $data), ['X-API-Key' => $this->apiKey]);
    }

    private function pocketBills()
    {
        return StudentBill::withoutGlobalScope('school')->where('category', 'pocket')->orderBy('id')->get();
    }

    private function payAndVerify(int $amount, string $reference): void
    {
        $this->postJson('/api/public/student-fees/kitungwa/payments', [
            'admission_no' => '0001', 'phone' => '0754123456', 'amount' => $amount, 'method' => 'NMB Bank',
            'reference' => $reference, 'payment_date' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertCreated();
        $accountant = User::factory()->create(['school_id' => $this->school->id]);
        $accountant->assignRole(Role::findOrCreate('accountant', 'web'));
        foreach (['verify payments', 'view finance dashboard'] as $name) {
            $accountant->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $payment = Payment::withoutGlobalScope('school')->where('reference', $reference)->sole();
        $this->actingAs($accountant)->post(route('finance.payments.verify', $payment))->assertSessionHas('success');
    }

    public function test_pocket_money_goes_on_the_account_and_can_be_changed_until_paid(): void
    {
        $this->choose(['uses_pocket' => true, 'pocket_amount' => 50000])->assertOk()
            ->assertJsonPath('changes.pocket', 'created')
            ->assertJsonPath('totals.balance', 150000)
            ->assertJsonPath('bills.1.category', 'pocket')
            ->assertJsonPath('bills.1.title', 'Pocket money 2027')
            ->assertJsonPath('bills.1.academic_year', '2027')
            ->assertJsonPath('pocket.on_account', true);

        $this->choose(['uses_pocket' => true, 'pocket_amount' => 50000])->assertJsonPath('changes.pocket', 'unchanged');
        $this->choose(['uses_pocket' => true, 'pocket_amount' => 70000])->assertJsonPath('changes.pocket', 'updated')
            ->assertJsonPath('totals.balance', 170000);
        // An older website sends no pocket money answer: nothing changes.
        $this->choose([])->assertOk()->assertJsonMissingPath('changes.pocket');
        $this->assertEquals(70000, $this->pocketBills()->sole()->total_amount);

        $this->choose(['uses_pocket' => false])->assertJsonPath('changes.pocket', 'removed')->assertJsonPath('totals.balance', 100000);
        $this->assertCount(0, $this->pocketBills());

        $this->choose(['uses_pocket' => true])->assertStatus(422)->assertJsonValidationErrors('pocket_amount');
    }

    public function test_money_on_the_pocket_bill_waits_for_the_cashier(): void
    {
        $this->choose(['uses_pocket' => true, 'pocket_amount' => 50000]);

        // Paid after the fees: 130,000 covers the fees and 30,000 of the pocket money.
        $this->payAndVerify(130000, 'NMB-1');
        $this->assertEquals(30000, $this->pocketBills()->sole()->amount_paid);

        $notice = PocketMoneyRequest::withoutGlobalScope('school')->sole();
        $this->assertSame(PocketMoneyRequest::PENDING, $notice->status);
        $this->assertSame('bill', $notice->method);
        $this->assertSame('bill', $notice->source);
        $this->assertEquals(30000, $notice->amount);
        $this->assertSame($this->student->id, $notice->student_id);
        $this->assertSame($this->pocketBills()->sole()->id, $notice->student_bill_id);
        $this->assertSame('Paid with the fees', $notice->methodName());
        $this->assertSame(0.0, PocketMoney::balance($this->student->id));

        // The cashier approves it like any notice.
        $cashier = User::factory()->create(['school_id' => $this->school->id]);
        $cashier->assignRole(Role::findOrCreate('cashier', 'web'));
        foreach (['view pocket money', 'manage pocket money'] as $name) {
            $cashier->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($cashier)->get(route('finance.pocket.requests.index'))->assertOk()->assertSee('Paid with the fees');
        $this->actingAs($cashier)->post(route('finance.pocket.requests.approve', $notice), ['amount_received' => 30000])->assertSessionHas('success');
        $this->assertSame(30000.0, PocketMoney::balance($this->student->id));

        // The rest comes with the next payment, as a second notice.
        $this->payAndVerify(20000, 'NMB-2');
        $this->assertCount(2, PocketMoneyRequest::withoutGlobalScope('school')->get());
        $this->assertEquals(20000, PocketMoneyRequest::withoutGlobalScope('school')->latest('id')->first()->amount);

        // A paid pocket bill stays; more pocket money makes a new bill.
        $this->choose(['uses_pocket' => true, 'pocket_amount' => 40000])->assertJsonPath('changes.pocket', 'created');
        $this->assertSame([50000.0, 40000.0], $this->pocketBills()->pluck('total_amount')->map(fn ($v) => (float) $v)->all());
        $this->choose(['uses_pocket' => false])->assertJsonPath('changes.pocket', 'removed');
        $this->assertCount(1, $this->pocketBills());
    }

    public function test_a_payment_undone_cancels_the_notice_still_waiting(): void
    {
        $this->choose(['uses_pocket' => true, 'pocket_amount' => 50000]);
        $this->payAndVerify(150000, 'NMB-1');
        $notice = PocketMoneyRequest::withoutGlobalScope('school')->sole();
        $this->assertEquals(50000, $notice->amount);

        FeeAccount::unapplyWebsitePayment(Payment::withoutGlobalScope('school')->where('reference', 'NMB-1')->first());

        $this->assertSame(PocketMoneyRequest::REJECTED, $notice->fresh()->status);
        $this->assertSame('The payment on the account was undone.', $notice->fresh()->review_note);
    }

    public function test_form_one_pocket_money_paid_with_the_bill(): void
    {
        $send = fn (array $data = []) => $this->postJson('/api/public/student-fees/kitungwa/form-one/pocket-money', array_merge([
            'form_one_reference' => 'KASS-F1-2027-0042', 'student_name' => 'Neema John Paulo', 'phone' => '0712000111',
            'paid_with_bill' => true, 'amount' => 30000, 'reference' => 'KASS-F1-2027-0042', 'paid_on' => now()->toDateString(),
        ], $data), ['X-API-Key' => $this->apiKey]);

        $send()->assertCreated()->assertJsonPath('pocket.requests.0.method', 'bill');
        // A second part of the same bill is not a duplicate, and has no limit of waiting notices.
        foreach (range(1, 6) as $i) {
            $send(['amount' => 1000])->assertCreated();
        }
        $notice = PocketMoneyRequest::withoutGlobalScope('school')->oldest('id')->first();
        $this->assertSame('form_one_bill', $notice->source);
        $this->assertSame('Paid with the Form One bill', $notice->methodName());

        // Continuing students' notices cannot claim to be paid with a bill.
        $this->postJson('/api/public/student-fees/kitungwa/pocket-money', [
            'admission_no' => '0001', 'phone' => '0754123456', 'paid_with_bill' => true, 'amount' => 30000, 'paid_on' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertStatus(422)->assertJsonValidationErrors('method');
    }
}
