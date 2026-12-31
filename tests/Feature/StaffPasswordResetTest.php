<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An admin can set a staff member's login password from the Staff Edit page
 * (the only reset ShulePRO has besides the login page's "Forgot password").
 * Blank leaves the current password; a typed one replaces it at once.
 */
class StaffPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private Department $department;
    private Staff $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);

        Role::findOrCreate('accountant', 'web');
        $this->department = Department::create(['school_id' => $this->school->id, 'name' => 'Finance']);

        $user = User::factory()->create(['school_id' => $this->school->id, 'password' => Hash::make('old-password')]);
        $user->assignRole('accountant');
        $this->staff = Staff::create([
            'school_id' => $this->school->id, 'user_id' => $user->id,
            'first_name' => 'John', 'last_name' => 'Chagonja', 'email' => $user->email, 'phone' => '0752569470',
            'department_id' => $this->department->id, 'position' => 'Accountant',
            'basic_salary' => 500000, 'hire_date' => '2024-01-10',
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['school_id' => $this->school->id]);
        $admin->assignRole(tap(Role::findOrCreate('Admin', 'web'))->givePermissionTo(Permission::findOrCreate('edit staff', 'web')));

        return $admin;
    }

    /** The staff record's fields, with anything in $override replacing them. */
    private function payload(array $override = []): array
    {
        return array_merge([
            'first_name' => $this->staff->first_name,
            'last_name'  => $this->staff->last_name,
            'email'      => $this->staff->email,
            'phone'      => '0752569470',
            'department_id' => $this->department->id,
            'position'   => 'Accountant',
            'roles'      => ['accountant'],
            'basic_salary' => 500000,
            'hire_date'  => '2024-01-10',
        ], $override);
    }

    public function test_an_admin_sets_a_new_password_and_sees_it_to_pass_on(): void
    {
        $response = $this->actingAs($this->admin())->put(route('staff.update', $this->staff), $this->payload([
            'password' => 'Chagonja2027', 'password_confirmation' => 'Chagonja2027',
        ]));

        $response->assertRedirect(route('staff.index'))->assertSessionHas('success');
        $this->assertSame('Chagonja2027', session('new_staff_credentials')['password']);

        $fresh = $this->staff->user->fresh();
        $this->assertTrue(Hash::check('Chagonja2027', $fresh->password));
        $this->assertFalse(Hash::check('old-password', $fresh->password));
    }

    public function test_a_blank_password_leaves_the_current_one(): void
    {
        $this->actingAs($this->admin())->put(route('staff.update', $this->staff), $this->payload([
            'password' => '', 'password_confirmation' => '',
        ]))->assertRedirect(route('staff.index'));

        $fresh = $this->staff->user->fresh();
        $this->assertTrue(Hash::check('old-password', $fresh->password));
        $this->assertNull(session('new_staff_credentials'));
        // The rest of the edit still saved.
        $this->assertSame('Accountant', $this->staff->fresh()->position);
    }

    public function test_the_two_boxes_must_match_and_be_long_enough(): void
    {
        $this->actingAs($this->admin())->from(route('staff.edit', $this->staff))
            ->put(route('staff.update', $this->staff), $this->payload([
                'password' => 'Chagonja2027', 'password_confirmation' => 'different',
            ]))->assertSessionHasErrors('password');

        $this->actingAs($this->admin())->from(route('staff.edit', $this->staff))
            ->put(route('staff.update', $this->staff), $this->payload([
                'password' => 'short', 'password_confirmation' => 'short',
            ]))->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('old-password', $this->staff->user->fresh()->password));
    }

    public function test_the_edit_page_shows_the_reset_fields(): void
    {
        $this->actingAs($this->admin())->get(route('staff.edit', $this->staff))
            ->assertOk()->assertSee('Reset login password')->assertSee('New password');
    }
}
