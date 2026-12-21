<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Finance → Student Bills lists every bill (it showed only the newest 15,
 * with every amount as 0.00), with search, class and status filters.
 */
class StudentBillsListTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private SchoolClass $form1;
    private SchoolClass $form2;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        $this->form1 = $this->makeClass('Form 1');
        $this->form2 = $this->makeClass('Form 2');
    }

    private function makeClass(string $name): SchoolClass
    {
        return SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => $name, 'level' => '1', 'section' => 'A', 'capacity' => 200,
        ]);
    }

    private function student(string $no, SchoolClass $class, string $first = 'Student', string $last = 'Kitungwa'): Student
    {
        return Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => $no, 'class_id' => $class->id,
            'first_name' => $first, 'last_name' => $last, 'middle_name' => null,
            'academic_session_id' => null, 'guardian_id' => null, 'phone' => null, 'status' => 'active',
        ]);
    }

    private function bursar(): User
    {
        config(['tenancy.default_school_id' => $this->school->id]);
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole(Role::findOrCreate('accountant', 'web'));
        $user->givePermissionTo(Permission::findOrCreate('view student bills', 'web'));

        return $user;
    }

    public function test_every_bill_is_listed_with_its_amounts_50_a_page(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            FeeAccount::setBroughtForward($this->student(sprintf('%04d', $i), $this->form1), 2026, 1000 * $i);
        }
        $user = $this->bursar();

        $first = $this->actingAs($user)->get(route('finance.student-bills.index'))->assertOk();
        $this->assertSame(50, substr_count($first->getContent(), 'Balance brought forward from 2026'));
        $first->assertSee('60</strong> bills', false)
            ->assertSee('billed TZS 1,830,000')
            ->assertSee('60,000.00')          // the newest bill's real total, not 0.00
            ->assertSee('page=2', false);

        $second = $this->actingAs($user)->get(route('finance.student-bills.index', ['page' => 2]))->assertOk();
        $this->assertSame(10, substr_count($second->getContent(), 'Balance brought forward from 2026'));
    }

    public function test_search_class_and_status_filters(): void
    {
        FeeAccount::setBroughtForward($this->student('0001', $this->form1, 'Asha', 'Mussa'), 2026, 378000);
        FeeAccount::setBroughtForward($this->student('0002', $this->form1, 'Juma', 'Ali'), 2026, -300000);
        FeeAccount::setBroughtForward($this->student('0101', $this->form2, 'Neema', 'Mussa'), 2026, 50000);
        $user = $this->bursar();

        $this->actingAs($user)->get(route('finance.student-bills.index', ['q' => 'asha mussa']))
            ->assertSee('Asha')->assertDontSee('Neema')->assertDontSee('Juma');
        $this->actingAs($user)->get(route('finance.student-bills.index', ['q' => '0101']))
            ->assertSee('Neema')->assertDontSee('Asha');
        $this->actingAs($user)->get(route('finance.student-bills.index', ['class_id' => $this->form2->id]))
            ->assertSee('Neema')->assertDontSee('Asha');
        $this->actingAs($user)->get(route('finance.student-bills.index', ['status' => 'overpaid']))
            ->assertSee('Juma')->assertSee('Credit')->assertDontSee('Asha')
            ->assertSee('balance TZS -300,000');
    }
}
