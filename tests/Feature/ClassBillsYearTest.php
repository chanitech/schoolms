<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Bill;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\FeeAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Class bills name their academic year, reach only their own class's
 * students, and a changed amount reaches the students' bills.
 */
class ClassBillsYearTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private SchoolClass $form1;
    private SchoolClass $form2;
    private AcademicSession $y2026;
    private AcademicSession $y2027;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);

        $this->form1 = $this->makeClass('Form 1', '1');
        $this->form2 = $this->makeClass('Form 2', '2');
        $this->y2026 = $this->makeSession('2026', '2026-01-05', true);
        $this->y2027 = $this->makeSession('2027', '2027-01-11');

        $role = Role::findOrCreate('accountant', 'web');
        foreach (['view bills', 'create bills', 'edit bills', 'delete bills'] as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole($role);
        $this->actingAs($user);
    }

    private function makeClass(string $name, string $level): SchoolClass
    {
        return SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => $name, 'level' => $level, 'section' => 'A', 'capacity' => 200,
        ]);
    }

    private function makeSession(string $name, string $start, bool $current = false): AcademicSession
    {
        return AcademicSession::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => $name, 'start_date' => $start,
            'end_date' => substr($start, 0, 4).'-12-04', 'is_current' => $current,
        ]);
    }

    private function student(string $no, SchoolClass $class, ?AcademicSession $session = null, string $status = 'active'): Student
    {
        return Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => $no, 'class_id' => $class->id,
            'academic_session_id' => $session?->id, 'guardian_id' => null, 'phone' => null, 'status' => $status,
        ]);
    }

    private function billData(SchoolClass $class, array $extra = []): array
    {
        return array_merge([
            'title' => 'School Fees Term 1', 'amount' => 1380000, 'class_id' => $class->id,
            'academic_session_id' => $this->y2027->id,
        ], $extra);
    }

    public function test_the_form_offers_next_year_while_this_year_is_current(): void
    {
        $this->get(route('finance.bills.create'))->assertOk()
            ->assertSee('Academic year')
            ->assertSee('<option value="'.$this->y2027->id.'" selected', false)
            ->assertSee('2026 (current)');
    }

    public function test_a_bill_for_one_class_leaves_the_other_class_alone(): void
    {
        $a = $this->student('0001', $this->form1, $this->y2027);
        $b = $this->student('0002', $this->form1, $this->y2027);
        $this->student('0003', $this->form1, $this->y2027, 'graduated');
        $other = $this->student('0100', $this->form2, $this->y2027);

        $this->post(route('finance.bills.store'), $this->billData($this->form1))
            ->assertRedirect(route('finance.bills.index'))
            ->assertSessionHas('success', 'Bill for 2027 created and assigned to 2 students.');

        $bill = Bill::sole();
        $this->assertSame($this->y2027->id, $bill->academic_session_id);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], StudentBill::pluck('student_id')->all());
        $this->assertSame(0, StudentBill::where('student_id', $other->id)->count());

        $this->get(route('finance.bills.index'))->assertOk()->assertSee('2027')->assertDontSee('draft');
        $this->get(route('finance.bills.index', ['academic_session_id' => $this->y2026->id]))->assertDontSee('School Fees Term 1');
    }

    public function test_a_class_with_no_students_is_not_billed(): void
    {
        $this->from(route('finance.bills.create'))
            ->post(route('finance.bills.store'), $this->billData($this->form1, ['amount' => 1665000]))
            ->assertRedirect(route('finance.bills.create'))
            ->assertSessionHasErrors('class_id');

        $this->assertSame(0, Bill::count());
    }

    public function test_the_year_is_required(): void
    {
        $this->student('0001', $this->form1);
        $this->post(route('finance.bills.store'), $this->billData($this->form1, ['academic_session_id' => null]))
            ->assertSessionHasErrors('academic_session_id');
        $this->assertSame(0, Bill::count());
    }

    public function test_a_new_amount_reaches_the_students_bills_and_keeps_what_they_paid(): void
    {
        $student = $this->student('0001', $this->form2, $this->y2027);
        $this->post(route('finance.bills.store'), $this->billData($this->form2));
        $bill = Bill::sole();

        $row = StudentBill::sole();
        $row->amount_paid = 500000;
        $row->updateBalanceAndStatus();

        $this->get(route('finance.bills.edit', $bill))->assertOk()->assertSee('Given to 1 students of this class.');

        $this->put(route('finance.bills.update', $bill), $this->billData($this->form2, ['amount' => 1400000, 'due_date' => '2027-01-15']))
            ->assertSessionHas('success', 'Bill updated successfully. 1 students\' bills now show the new amount or due date.');

        $row->refresh();
        $this->assertEquals(1400000, (float) $row->total_amount);
        $this->assertEquals(500000, (float) $row->amount_paid);
        $this->assertEquals(900000, (float) $row->balance);
        $this->assertSame('partial', $row->status);
        $this->assertSame('2027-01-15', $row->due_date->toDateString());

        // The class can't be changed once its students were billed.
        $this->put(route('finance.bills.update', $bill), $this->billData($this->form1, ['amount' => 1400000]))
            ->assertSessionHasErrors('class_id');
        $this->assertSame($this->form2->id, $bill->fresh()->class_id);
        $this->assertSame($student->id, StudentBill::sole()->student_id);
    }

    public function test_bills_made_before_get_the_year_most_of_their_students_are_in(): void
    {
        $kept = $this->student('0001', $this->form2, $this->y2026); // a repeater keeps the old session
        $moved = [$this->student('0002', $this->form2, $this->y2027), $this->student('0003', $this->form2, $this->y2027)];

        $bill = Bill::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'title' => 'School Fees Term 1', 'amount' => 1380000, 'class_id' => $this->form2->id]);
        $empty = Bill::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'title' => 'Old', 'amount' => 1, 'class_id' => $this->form1->id]);
        foreach ([$kept, ...$moved] as $s) {
            StudentBill::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'bill_id' => $bill->id, 'student_id' => $s->id, 'total_amount' => 1380000, 'amount_paid' => 0, 'balance' => 1380000, 'status' => 'unpaid']);
        }

        (require database_path('migrations/2026_12_21_000000_give_class_bills_their_academic_year.php'))->up();

        $this->assertSame($this->y2027->id, $bill->fresh()->academic_session_id);
        $this->assertNull($empty->fresh()->academic_session_id);

        $this->get(route('finance.bills.index'))->assertSee('Not set: edit the bill');
    }

    public function test_the_fees_api_names_each_bills_year(): void
    {
        $student = $this->student('0001', $this->form2, $this->y2027);
        $this->post(route('finance.bills.store'), $this->billData($this->form2));
        FeeAccount::setBroughtForward($student, 2026, -200000);

        $bills = collect(FeeAccount::summary($student->fresh())['bills']);

        $this->assertSame('2027', $bills->firstWhere('title', 'School Fees Term 1')['academic_year']);
        $this->assertNull($bills->firstWhere('carried_from_year', 2026)['academic_year']);
    }

    public function test_students_who_join_later_are_given_this_years_bill_and_their_credit_pays_it(): void
    {
        $first = $this->student('0001', $this->form2, $this->y2027);
        $this->post(route('finance.bills.store'), $this->billData($this->form2));
        $bill = Bill::sole();

        // Two students join Form 2 after the bill was made; one has a credit from 2026.
        $late = $this->student('0739', $this->form2, $this->y2027);
        $withCredit = $this->student('0744', $this->form2, $this->y2027);
        FeeAccount::setBroughtForward($withCredit, 2026, -102000);
        $this->student('0800', $this->form2, $this->y2027, 'graduated');

        $this->get(route('finance.bills.index'))->assertSee('2 new not billed');
        $this->get(route('finance.bills.show', $bill))->assertOk()
            ->assertSee('2 students of Form 2 joined after this bill was made')
            ->assertSee('Give to new students');

        $this->post(route('finance.bills.add-students', $bill))
            ->assertRedirect(route('finance.bills.show', $bill))
            ->assertSessionHas('success', 'Bill given to 2 more students: 0739, 0744. 1 of them had credit: TZS 102,000 of it now pays this bill.');

        $rows = StudentBill::where('bill_id', $bill->id)->get()->keyBy('student_id');
        $this->assertEqualsCanonicalizing([$first->id, $late->id, $withCredit->id], $rows->keys()->all());
        $this->assertEquals(1278000, (float) $rows[$withCredit->id]->balance);
        $this->assertSame(1278000.0, FeeAccount::summary($withCredit->fresh())['totals']['balance']);

        // Nobody is billed twice.
        $this->post(route('finance.bills.add-students', $bill))->assertSessionHas('success', 'Every student of the class already has this bill.');
        $this->assertSame(3, StudentBill::where('bill_id', $bill->id)->count());
        $this->get(route('finance.bills.show', $bill))->assertDontSee('Give to new students');
    }

    public function test_last_years_bill_is_not_given_to_the_class_new_students(): void
    {
        $old = Bill::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'title' => 'School Fees Term 1', 'amount' => 1000, 'class_id' => $this->form2->id, 'academic_session_id' => $this->y2026->id]);
        $this->y2026->forceFill(['is_current' => false])->save();
        $this->y2027->forceFill(['is_current' => true])->save();
        $this->student('0001', $this->form2, $this->y2027);

        $this->assertTrue($old->lateStudents()->isEmpty());
        $this->post(route('finance.bills.add-students', $old))->assertSessionHas('success', 'Every student of the class already has this bill.');
        $this->assertSame(0, StudentBill::count());
    }
}
