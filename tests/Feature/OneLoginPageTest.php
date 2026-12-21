<?php

namespace Tests\Feature;

use App\Http\Controllers\GuardianLoginController;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Staff, parents and guardians sign in on one page, /login, with the school
 * code and an email or phone number.
 */
class OneLoginPageTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        $class = SchoolClass::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Form 1', 'level' => '1', 'section' => 'A', 'capacity' => 60]);
        $this->student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => '0005', 'class_id' => $class->id,
            'academic_session_id' => null, 'guardian_id' => null, 'phone' => null, 'status' => 'active',
        ]);
        Role::findOrCreate('guardian', 'web');
    }

    private function signIn(string $login, string $password, string $code = 'kitungwa')
    {
        return $this->from(route('login'))->post(route('login'), ['school_code' => $code, 'email' => $login, 'password' => $password]);
    }

    private function staff(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['school_id' => $this->school->id, 'password' => Hash::make('staff-pass-1')], $attributes));
        $user->assignRole(Role::findOrCreate('secretary', 'web'));

        return $user;
    }

    public function test_the_old_parent_page_sends_parents_to_the_one_page(): void
    {
        $this->get('/guardian/login')->assertRedirect(route('login'));
        $this->get('/guardian/login?school=kitungwa')->assertRedirect(route('login', ['school' => 'kitungwa']));

        $this->get(route('login', ['school' => 'kitungwa']))
            ->assertOk()
            ->assertSee('Staff, Parents &amp; Guardians', false)
            ->assertSee('value="kitungwa"', false)
            ->assertSee('Parents, first time? Your password is your phone number')
            ->assertDontSee('Login here');
    }

    public function test_a_parent_from_the_fees_sheet_signs_in_with_the_number(): void
    {
        $guardian = Guardian::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'first_name' => 'Mzazi', 'last_name' => 'wa Bertha Maijo',
            'relation_to_student' => 'Parent/Guardian', 'phone' => '0787716301',
        ]);
        $this->student->forceFill(['guardian_id' => $guardian->id])->saveQuietly();

        $this->signIn('+255 787 716 301', '0787716301')->assertRedirect(route('guardian.password.edit'));

        $user = User::withoutGlobalScopes()->where('phone', '0787716301')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->hasRole('guardian'));
        $this->assertSame($user->id, $guardian->fresh()->user_id);
        $this->assertTrue(session(GuardianLoginController::MUST_CHANGE_PASSWORD));
        $this->assertSame($this->school->id, session('tenant_school_id'));
    }

    public function test_a_parent_with_their_own_password_goes_to_the_portal(): void
    {
        $user = User::factory()->create(['school_id' => $this->school->id, 'phone' => '0754123456', 'password' => Hash::make('my-own-pass')]);
        $user->assignRole('guardian');

        $this->signIn('255754123456', 'my-own-pass')->assertRedirect(route('guardian.dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertNull(session(GuardianLoginController::MUST_CHANGE_PASSWORD));

        $this->post(route('logout'))->assertRedirect(route('login'));
    }

    public function test_staff_sign_in_with_email_or_their_number_in_any_form(): void
    {
        $byEmail = $this->staff(['email' => 'bursar@kass.ac.tz']);
        $this->signIn('bursar@kass.ac.tz', 'staff-pass-1')->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($byEmail);
        auth()->logout();

        $byPhone = $this->staff(['phone' => '+255 713 000 222']);
        $this->signIn('0713000222', 'staff-pass-1')->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($byPhone);
        auth()->logout();

        // A number only on the staff record.
        $onRecord = $this->staff(['phone' => null]);
        Staff::withoutGlobalScope('school')->forceCreate([
            'school_id' => $this->school->id, 'user_id' => $onRecord->id, 'first_name' => 'Asha', 'last_name' => 'Juma',
            'email' => 'asha.staff@kass.ac.tz', 'phone' => '0688000333', 'role' => 'Staff',
        ]);
        $this->signIn('0688 000 333', 'staff-pass-1')->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($onRecord);
    }

    public function test_wrong_details_and_other_schools_do_not_sign_in(): void
    {
        $other = School::create(['name' => 'Other', 'slug' => 'other', 'subscription_status' => 'active', 'plan' => 'pro']);
        $elsewhere = User::factory()->create(['school_id' => $other->id, 'phone' => '0799000444', 'password' => Hash::make('0799000444')]);
        $elsewhere->assignRole('guardian');

        $this->signIn('0799000444', '0799000444')->assertSessionHasErrors(['email' => 'The email or phone number, or the password, is incorrect.']);
        $this->signIn('0787716301', 'anything')->assertSessionHasErrors('email');
        $this->signIn('0787716301', '0787716301', 'nowhere')->assertSessionHasErrors('school_code');

        $this->assertGuest();
        $this->assertSame(1, User::withoutGlobalScopes()->count());
    }
}
