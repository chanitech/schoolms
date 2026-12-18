<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\PasswordSetupController;
use App\Http\Controllers\GuardianLoginController;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Accounts used to get the person's phone number as password, and anyone
 * can know a phone number. Now new accounts get a temporary password, and
 * any account still on a temporary or phone-number password must choose its
 * own before it can be used. A parent still on their phone number must
 * also confirm one of their children first.
 */
class PasswordSetupTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '0712345678';

    private School $school;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');

        // Stands in for any page of the app.
        Route::middleware(['web', 'auth'])->get('/__test/page', fn () => 'the page');

        $this->school = School::create([
            'name' => 'Test School',
            'slug' => 'test-school',
            'subscription_status' => 'active',
            'plan' => 'pro',
        ]);

        $class = SchoolClass::create(['school_id' => $this->school->id, 'name' => 'Form 2', 'level' => '2']);

        $this->student = Student::create([
            'school_id' => $this->school->id,
            'admission_no' => 'KASS/2025/007',
            'first_name' => 'Asha',
            'last_name' => 'Mwita',
            'gender' => 'female',
            'date_of_birth' => '2011-06-02',
            'class_id' => $class->id,
            'status' => 'active',
        ]);
    }

    private function guardianUser(string $password, bool $mustChange = false): User
    {
        Role::firstOrCreate(['name' => 'guardian', 'guard_name' => 'web']);

        $user = User::withoutSchoolScope()->create([
            'school_id' => $this->school->id,
            'name' => 'Juma Mwita',
            'first_name' => 'Juma',
            'last_name' => 'Mwita',
            'email' => 'juma@example.com',
            'phone' => self::PHONE,
            'password' => Hash::make($password),
        ]);
        $user->forceFill(['must_change_password' => $mustChange])->save();
        $user->assignRole('guardian');

        $guardian = Guardian::withoutSchoolScope()->create([
            'school_id' => $this->school->id,
            'user_id' => $user->id,
            'first_name' => 'Juma',
            'last_name' => 'Mwita',
            'phone' => self::PHONE,
            'relation_to_student' => 'father',
        ]);
        $this->student->forceFill(['guardian_id' => $guardian->id])->save();

        return $user;
    }

    private function guardianLogin(string $password)
    {
        return $this->post('/guardian/login', [
            'school_code' => 'test-school',
            'phone' => '0712 345 678',
            'password' => $password,
        ]);
    }

    private function setPassword(array $data)
    {
        return $this->post('/set-password', $data + [
            'password' => 'new-secret-pass',
            'password_confirmation' => $data['password'] ?? 'new-secret-pass',
        ]);
    }

    /** As a fresh request would: reload the logged-in user from the database. */
    private function nextRequest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    public function test_parent_still_on_phone_number_password_must_confirm_a_child_then_choose_a_new_password(): void
    {
        $user = $this->guardianUser(self::PHONE);

        $this->guardianLogin(self::PHONE)->assertRedirect(route('password.setup'));
        $this->assertTrue($user->fresh()->must_change_password);

        // Nothing else is reachable until the password is changed.
        $this->get('/__test/page')->assertRedirect(route('password.setup'));
        $this->getJson('/__test/page')->assertForbidden();

        $this->get('/set-password')->assertOk()->assertSee('Admission number')->assertSee('Date of birth');

        // Child details are required, and must match a child linked to this parent.
        $this->setPassword([])->assertSessionHasErrors(['childAdmissionNo', 'childDateOfBirth']);
        $this->setPassword(['childAdmissionNo' => 'KASS/2025/007', 'childDateOfBirth' => '2011-06-03'])
            ->assertSessionHasErrors('childAdmissionNo');
        $this->assertTrue($user->fresh()->must_change_password);

        // The phone number can't be chosen again.
        $this->setPassword([
            'childAdmissionNo' => 'KASS/2025/007', 'childDateOfBirth' => '2011-06-02',
            'password' => '0712 345 678',
        ])->assertSessionHasErrors('password');

        $this->setPassword(['childAdmissionNo' => 'KASS/2025/007', 'childDateOfBirth' => '2011-06-02'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('guardian.dashboard'));

        $user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->assertTrue(Hash::check('new-secret-pass', $user->password));

        $this->nextRequest();
        $this->get('/__test/page')->assertOk()->assertSee('the page');

        // The phone number no longer works as a password.
        $this->post('/guardian/logout');
        $this->guardianLogin(self::PHONE)->assertSessionHasErrors('phone');
        $this->assertGuest();
    }

    public function test_child_of_another_parent_does_not_count(): void
    {
        $this->guardianUser(self::PHONE);
        $this->student->forceFill(['guardian_id' => null])->save();

        $this->guardianLogin(self::PHONE);

        $this->setPassword(['childAdmissionNo' => 'KASS/2025/007', 'childDateOfBirth' => '2011-06-02'])
            ->assertSessionHasErrors('childAdmissionNo');
    }

    public function test_child_check_is_limited_to_a_few_attempts(): void
    {
        $user = $this->guardianUser(self::PHONE);
        $this->guardianLogin(self::PHONE);

        for ($i = 0; $i < PasswordSetupController::MAX_FAILED_CHILD_CHECKS; $i++) {
            $this->setPassword(['childAdmissionNo' => 'KASS/2025/007', 'childDateOfBirth' => '2000-01-01']);
        }

        // Even the right details are refused now.
        $this->setPassword(['childAdmissionNo' => 'KASS/2025/007', 'childDateOfBirth' => '2011-06-02'])
            ->assertSessionHasErrors(['childAdmissionNo' => 'Too many unsuccessful attempts. Please try again later or contact the school office.']);
        $this->assertTrue($user->fresh()->must_change_password);
    }

    public function test_temporary_password_only_asks_for_a_new_password(): void
    {
        $user = $this->guardianUser('K7MQ-4TPZ', mustChange: true);

        $this->guardianLogin('K7MQ-4TPZ')->assertRedirect(route('password.setup'));

        $this->get('/set-password')->assertOk()->assertDontSee('Admission number');

        $this->setPassword(['password' => 'K7MQ-4TPZ'])->assertSessionHasErrors('password');

        $this->setPassword([])->assertSessionHasNoErrors()->assertRedirect(route('guardian.dashboard'));
        $this->assertFalse($user->fresh()->must_change_password);
    }

    public function test_parent_with_their_own_password_logs_in_as_before(): void
    {
        $user = $this->guardianUser('their-own-password');

        $this->guardianLogin('their-own-password')->assertRedirect(route('guardian.dashboard'));

        $this->assertFalse($user->fresh()->must_change_password);
        $this->get('/__test/page')->assertOk();
        $this->get('/set-password')->assertRedirect(route('guardian.dashboard'));
    }

    public function test_staff_still_on_phone_number_password_must_choose_a_new_one(): void
    {
        Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);

        $user = User::withoutSchoolScope()->create([
            'school_id' => $this->school->id,
            'name' => 'Mary Teacher',
            'first_name' => 'Mary',
            'last_name' => 'Teacher',
            'email' => 'mary@example.com',
            'password' => Hash::make('0755 000 111'),
        ]);
        $user->assignRole('teacher');

        Staff::withoutSchoolScope()->create([
            'school_id' => $this->school->id,
            'user_id' => $user->id,
            'first_name' => 'Mary',
            'last_name' => 'Teacher',
            'email' => 'mary@example.com',
            'phone' => '0755 000 111',
        ]);

        $this->post('/login', [
            'school_code' => 'test-school',
            'email' => 'mary@example.com',
            'password' => '0755 000 111',
        ]);

        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->fresh()->must_change_password);
        $this->get('/__test/page')->assertRedirect(route('password.setup'));

        // Staff have no child to confirm.
        $this->get('/set-password')->assertOk()->assertDontSee('Admission number');
        $this->setPassword(['password' => '0755000111'])->assertSessionHasErrors('password');
        $this->setPassword([])->assertRedirect(route('dashboard'));

        $this->assertFalse($user->fresh()->must_change_password);
    }

    public function test_a_session_held_at_the_set_password_page_is_logged_out_when_the_password_is_changed_elsewhere(): void
    {
        $user = $this->guardianUser(self::PHONE);

        // Someone who only knows the phone number logs in and is held.
        $this->guardianLogin(self::PHONE);
        $this->get('/set-password')->assertOk();

        // Meanwhile the parent sets a new password from their own phone.
        $user->forceFill(['password' => Hash::make('parents-new-pass'), 'must_change_password' => false])->save();

        // The held session does not get let in: it is logged out.
        $this->nextRequest();
        $this->get('/__test/page')->assertRedirect(route('guardian.login'));
        $this->assertGuest();
    }

    public function test_set_password_page_needs_a_login(): void
    {
        $this->get('/set-password')->assertRedirect(route('login'));
        $this->post('/set-password', [])->assertRedirect(route('login'));
    }

    public function test_guardian_login_is_rate_limited(): void
    {
        $this->guardianUser('their-own-password');

        for ($i = 0; $i < GuardianLoginController::MAX_ATTEMPTS; $i++) {
            $this->guardianLogin('wrong-password')->assertSessionHasErrors('phone');
        }

        $this->guardianLogin('their-own-password')->assertSessionHasErrors('phone');
        $this->assertGuest();
        $this->assertStringContainsString('Too many login attempts', session('errors')->first('phone'));
    }

    public function test_command_flags_accounts_still_on_phone_number_passwords(): void
    {
        $onPhone = $this->guardianUser(self::PHONE);
        $onPhone->forceFill(['remember_token' => 'old-token'])->save();

        $ownPassword = User::withoutSchoolScope()->create([
            'school_id' => $this->school->id,
            'name' => 'Other Parent',
            'first_name' => 'Other',
            'last_name' => 'Parent',
            'email' => 'other@example.com',
            'phone' => '0799999999',
            'password' => Hash::make('a-real-password'),
        ]);

        $this->artisan('users:flag-phone-passwords', ['--dry-run' => true])
            ->expectsOutputToContain('1 account(s) still use their phone number as password')
            ->assertSuccessful();
        $this->assertFalse($onPhone->fresh()->must_change_password);

        $this->artisan('users:flag-phone-passwords')->assertSuccessful();

        $this->assertTrue($onPhone->fresh()->must_change_password);
        $this->assertNotSame('old-token', $onPhone->fresh()->remember_token);
        $this->assertFalse($ownPassword->fresh()->must_change_password);
    }
}
