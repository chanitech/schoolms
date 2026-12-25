<?php

namespace Tests\Feature\Api;

use App\Models\AcademicSession;
use App\Models\Bill;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SmsLog;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\FeeAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A continuing student's parent chooses on the school website to pay the
 * first term only or the whole year, like a Form One parent: with the first
 * term only, the year's second-term class bills stay off the account.
 */
class FeePlansTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private SchoolClass $class;

    private Student $student;

    private AcademicSession $y2027;

    private Bill $term1;

    private Bill $term2;

    private string $apiKey = 'test-shared-key';

    protected function setUp(): void
    {
        parent::setUp();
        app()->forgetInstance('currentSchool');
        config([
            'services.public_api.key' => $this->apiKey,
            'services.beem.api_key' => 'test-key', 'services.beem.secret_key' => 'test-secret', 'services.beem.sender_id' => 'KASS',
        ]);
        Http::fake(['apisms.beem.africa/*' => Http::response(['successful' => true, 'request_id' => 77, 'code' => 100, 'message' => 'Message Submitted Successfully'])]);

        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro',
            'sms_settings' => ['extras_parent' => true, 'extras_staff' => true, 'form_one_roles' => [],
                'form_one_numbers' => [['phone' => '0764 001 303', 'name' => 'Brown Bukuku']], 'language' => 'sw', 'signature' => 'Kitungwa Adventist']]);
        config(['tenancy.default_school_id' => $this->school->id]);
        $this->y2027 = AcademicSession::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => '2027', 'start_date' => '2027-01-11', 'end_date' => '2027-12-03', 'is_current' => true]);
        $this->class = SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => 'Form 2', 'level' => '2', 'section' => 'A', 'capacity' => 60,
        ]);
        $guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => '0754 123 456']);
        $this->student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => '0001', 'first_name' => 'Asha', 'middle_name' => null,
            'last_name' => 'Mussa', 'class_id' => $this->class->id, 'academic_session_id' => null, 'phone' => null,
            'status' => 'active', 'guardian_id' => $guardian->id,
        ]);
        [$this->term1, $this->term2] = [$this->classBill('School Fees Term 1', 1190000), $this->classBill('School Fees Term 2', 1190000)];
    }

    private function classBill(string $title, int $amount, ?Student $only = null): Bill
    {
        $bill = Bill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'title' => $title, 'amount' => $amount, 'class_id' => $this->class->id,
            'academic_session_id' => $this->y2027->id, 'term' => str_ends_with($title, '2') ? 2 : 1,
        ]);
        StudentBill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'student_id' => ($only ?? $this->student)->id, 'bill_id' => $bill->id,
            'total_amount' => $amount, 'amount_paid' => 0, 'balance' => $amount, 'status' => 'unpaid',
        ]);

        return $bill;
    }

    private function choose(array $data)
    {
        return $this->postJson('/api/public/student-fees/kitungwa/extras', array_merge([
            'admission_no' => '0001', 'phone' => '0754123456', 'year' => 2027, 'uses_bus' => false, 'uses_shop' => false,
            'view_url' => 'https://kass.ac.tz/fees',
        ], $data), ['X-API-Key' => $this->apiKey]);
    }

    private function bus(): array
    {
        return ['uses_bus' => true, 'bus' => ['route' => 'dar', 'route_name' => 'Dar es Salaam / Pwani', 'plan' => 'full_year',
            'plan_label' => 'Full year', 'trips' => 8, 'amount' => 136000, 'pickup' => null]];
    }

    private function billIds(): array
    {
        return StudentBill::withoutGlobalScope('school')->where('student_id', $this->student->id)->whereNotNull('bill_id')->orderBy('bill_id')->pluck('bill_id')->all();
    }

    private function texts(): array
    {
        return Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send'))->map(fn ($pair) => [
            'to' => collect($pair[0]['recipients'])->pluck('dest_addr')->implode(','),
            'message' => $pair[0]['message'],
        ])->values()->all();
    }

    public function test_the_parent_chooses_the_first_term_or_the_whole_year_and_gets_the_whole_bill(): void
    {
        // The lookup tells the website the year's two terms.
        $this->postJson('/api/public/student-fees/kitungwa/lookup', ['admission_no' => '0001', 'phone' => '0754123456', 'year' => 2027], ['X-API-Key' => $this->apiKey])
            ->assertOk()->assertJsonPath('fee_plan', ['year' => 2027, 'plan' => null, 'term1' => 1190000, 'term2' => 1190000]);

        // First term only: the second term's bill leaves the account.
        $this->choose($this->bus() + ['fee_plan' => 'term1'])->assertOk()
            ->assertJsonPath('changes.fee_plan', 'set')->assertJsonPath('fee_plan.plan', 'term1')
            ->assertJsonPath('totals.billed', 1326000);
        $this->assertSame([$this->term1->id], $this->billIds());
        $this->assertSame([
            ['to' => '255754123456', 'message' => 'Mpendwa mzazi, bili ya 2027 ya Asha Mussa iko tayari. Jumla TZS 1,326,000. Tazama: https://kass.ac.tz/fees Asante. Kitungwa Adventist'],
            ['to' => '255764001303', 'message' => 'Bili mpya kutoka tovuti: Asha Mussa (0001, Form 2): ada muhula wa kwanza TZS 1,190,000, basi TZS 136,000. Jumla TZS 1,326,000.'],
        ], $this->texts());

        // A second-term bill the school makes now skips her.
        $other = Student::factory()->create(['school_id' => $this->school->id, 'admission_no' => '0002', 'class_id' => $this->class->id, 'academic_session_id' => null, 'status' => 'active']);
        $role = Role::findOrCreate('treasurer', 'web');
        foreach (['view bills', 'create bills'] as $name) $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        $treasurer = User::factory()->create(['school_id' => $this->school->id]);
        $treasurer->assignRole($role);
        $this->actingAs($treasurer)->post(route('finance.bills.store'), [
            'title' => 'Exam fee Term 2', 'amount' => 20000, 'class_id' => $this->class->id, 'academic_session_id' => $this->y2027->id,
        ])->assertSessionHas('success', fn ($m) => str_contains($m, 'assigned to 1 students. 1 chose the first term only on the school website'));
        $exam = Bill::withoutGlobalScope('school')->where('title', 'Exam fee Term 2')->sole();
        $this->assertSame([$other->id], StudentBill::withoutGlobalScope('school')->where('bill_id', $exam->id)->pluck('student_id')->all());
        $this->assertSame(0, $exam->lateStudents()->count());

        // The whole year: both second-term bills come back, and the SMS says the bill changed.
        $this->choose($this->bus() + ['fee_plan' => 'annual'])->assertOk()->assertJsonPath('changes.fee_plan', 'changed')
            ->assertJsonPath('fee_plan.term2', 1210000);
        $this->assertSame([$this->term1->id, $this->term2->id, $exam->id], $this->billIds());
        $this->assertSame('Mpendwa mzazi, bili ya 2027 ya Asha Mussa imebadilishwa. Jumla mpya TZS 2,536,000. Tazama: https://kass.ac.tz/fees Asante. Kitungwa Adventist', $this->texts()[2]['message']);
        $this->assertCount(4, $this->texts());

        // The same again: nothing more.
        $this->choose($this->bus() + ['fee_plan' => 'annual'])->assertOk()->assertJsonPath('changes.fee_plan', 'unchanged');
        $this->assertCount(4, $this->texts());

        // A payment on the second term: only the school can take it off.
        $second = StudentBill::withoutGlobalScope('school')->where('bill_id', $this->term2->id)->first();
        Payment::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'student_id' => $this->student->id,
            'student_bill_id' => $second->id, 'amount' => 100000, 'payment_method' => 'cash', 'payment_date' => now(), 'status' => 'pending']);
        $second->update(['amount_paid' => 100000, 'balance' => 1090000]);
        $this->choose($this->bus() + ['fee_plan' => 'term1'])->assertStatus(422)
            ->assertJsonPath('code', 'already_paid')->assertJsonPath('locked', ['second_term']);
        $this->assertSame([$this->term1->id, $this->term2->id, $exam->id], $this->billIds());
        $this->assertSame(1, SmsLog::withoutGlobalScope('school')->where('category', 'extras_parent')->where('message', 'like', '%iko tayari%')->count());
    }

    public function test_before_the_year_has_class_bills_the_sms_uses_the_fee_notice(): void
    {
        Bill::withoutGlobalScope('school')->whereIn('id', [$this->term1->id, $this->term2->id])->get()->each(function (Bill $bill) {
            StudentBill::withoutGlobalScope('school')->where('bill_id', $bill->id)->delete();
            $bill->delete();
        });

        $this->postJson('/api/public/student-fees/kitungwa/lookup', ['admission_no' => '0001', 'phone' => '0754123456', 'year' => 2027], ['X-API-Key' => $this->apiKey])
            ->assertOk()->assertJsonPath('fee_plan', ['year' => 2027, 'plan' => null, 'term1' => null, 'term2' => null]);

        $this->choose(['fee_plan' => 'annual', 'notice_fees' => ['term1' => 1190000, 'term2' => 1190000]])->assertOk();
        $this->assertSame('Mpendwa mzazi, bili ya 2027 ya Asha Mussa iko tayari: ada mwaka mzima TZS 2,380,000. Jumla TZS 2,380,000. Tazama: kass.ac.tz/fees Asante. Kitungwa Adventist', $this->texts()[0]['message']);

        // An older website (no plan, no notice) sends nothing new for an unchanged bill.
        $this->choose([])->assertOk();
        $this->assertCount(2, $this->texts());
    }

    private function paidOn(Bill $bill): float
    {
        return (float) StudentBill::withoutGlobalScope('school')->where('student_id', $this->student->id)->where('bill_id', $bill->id)->value('amount_paid');
    }

    private function credit(): StudentBill
    {
        return StudentBill::withoutGlobalScope('school')->where('student_id', $this->student->id)->where('carried_from_year', 2026)->first();
    }

    public function test_a_credit_from_2026_pays_the_first_term_then_the_second_and_comes_back_for_the_first_term_only(): void
    {
        // The second term falls due earlier: the credit still pays the first term first.
        StudentBill::withoutGlobalScope('school')->where('bill_id', $this->term1->id)->update(['due_date' => '2027-03-01']);
        StudentBill::withoutGlobalScope('school')->where('bill_id', $this->term2->id)->update(['due_date' => '2027-01-05']);
        FeeAccount::setBroughtForward($this->student, 2026, -1300000);
        FeeAccount::useCredit($this->student);
        $this->assertSame([1190000.0, 110000.0], [$this->paidOn($this->term1), $this->paidOn($this->term2)]);

        // First term only: the credit used on the second term is given back, not lost.
        $this->choose(['fee_plan' => 'term1'])->assertOk()->assertJsonPath('fee_plan.plan', 'term1')
            ->assertJsonPath('totals.balance', -110000);
        $this->assertSame([$this->term1->id], $this->billIds());
        $this->assertSame(-110000.0, (float) $this->credit()->balance);
        $this->assertStringContainsString('ziada ya 2026 -TZS 1,300,000. Jumla TZS 0.', $this->texts()[1]['message']);

        // The whole year again: the credit left pays the second term.
        $this->choose(['fee_plan' => 'annual'])->assertOk()->assertJsonPath('totals.balance', 1080000);
        $this->assertSame([110000.0, 0.0], [$this->paidOn($this->term2), (float) $this->credit()->balance]);
    }

    public function test_the_bill_sms_deducts_a_credit_from_2026(): void
    {
        FeeAccount::setBroughtForward($this->student, 2026, -200000);
        FeeAccount::useCredit($this->student);

        $this->choose($this->bus() + ['fee_plan' => 'term1'])->assertOk()->assertJsonPath('totals.balance', 1126000);
        $this->assertSame([
            // The parent is told the credit was deducted, even when the whole list does not fit.
            ['to' => '255754123456', 'message' => 'Mpendwa mzazi, bili ya 2027 ya Asha iko tayari. Ziada ya 2026 TZS 200,000 imekatwa. Jumla TZS 1,126,000. Tazama: kass.ac.tz/fees Asante. Kitungwa Adventist'],
            ['to' => '255764001303', 'message' => 'Bili mpya kutoka tovuti: Asha Mussa (0001, Form 2): ada muhula wa kwanza TZS 1,190,000, basi TZS 136,000, ziada ya 2026 -TZS 200,000. Jumla TZS 1,126,000.'],
        ], $this->texts());

    }

    public function test_the_bill_sms_adds_a_debt_from_2026(): void
    {
        FeeAccount::setBroughtForward($this->student, 2026, 378000);

        $this->choose($this->bus() + ['fee_plan' => 'term1'])->assertOk()->assertJsonPath('totals.balance', 1704000);
        $this->assertSame('Bili mpya kutoka tovuti: Asha Mussa (0001, Form 2): ada muhula wa kwanza TZS 1,190,000, basi TZS 136,000, deni la 2026 TZS 378,000. Jumla TZS 1,704,000.', $this->texts()[1]['message']);
        $this->assertSame('Mpendwa mzazi, bili ya 2027 ya Asha iko tayari. Deni la 2026 TZS 378,000 limeongezwa. Jumla TZS 1,704,000. Tazama: kass.ac.tz/fees Asante. Kitungwa Adventist', $this->texts()[0]['message']);
    }


    public function test_the_credit_line_stays_in_one_sms_in_english_and_with_long_names(): void
    {
        $this->school->update(['sms_settings' => array_merge($this->school->sms_settings, ['language' => 'en'])]);
        $this->student->update(['first_name' => 'Wilhelmina-Josephine', 'middle_name' => 'Kokubelwa', 'last_name' => 'Rwegasira-Mwakalinga']);
        FeeAccount::setBroughtForward($this->student, 2026, -200000);
        FeeAccount::useCredit($this->student);

        $this->choose($this->bus() + ['fee_plan' => 'annual', 'uses_shop' => true,
            'shop' => [['code' => 'viatu', 'name' => 'Viatu', 'price' => 40000, 'quantity' => 1]]])->assertOk();
        $parent = $this->texts()[0]['message'];
        $this->assertLessThanOrEqual(160, mb_strlen($parent));
        $this->assertStringContainsString('Your 2026 credit of TZS 200,000 is deducted. Total TZS 2,356,000.', $parent);
    }

}
