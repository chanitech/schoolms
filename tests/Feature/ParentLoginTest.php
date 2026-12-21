<?php

namespace Tests\Feature;

use App\Http\Controllers\GuardianLoginController;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Parents sign in with their phone number in any form; the first password
 * is the number itself, which they replace with their own.
 */
class ParentLoginTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        $class = SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => 'Form 1', 'level' => '1', 'section' => 'A', 'capacity' => 60,
        ]);
        $this->student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => '0001', 'class_id' => $class->id,
            'academic_session_id' => null, 'guardian_id' => null, 'phone' => null, 'status' => 'active',
        ]);
        Role::findOrCreate('guardian', 'web');
        config(['services.public_api.key' => 'test-key']);
    }

    /** A parent account the old way: number saved as written, password = that number. */
    private function parent(string $phone, ?string $password = null): User
    {
        $user = User::factory()->create(['school_id' => $this->school->id, 'phone' => $phone, 'password' => Hash::make($password ?? $phone)]);
        $user->assignRole('guardian');
        $guardian = Guardian::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'user_id' => $user->id, 'first_name' => 'Rehema', 'last_name' => 'Mussa',
            'relation_to_student' => 'Mother', 'phone' => $phone,
        ]);
        $this->student->forceFill(['guardian_id' => $guardian->id])->saveQuietly();

        return $user;
    }

    private function login(string $phone, string $password, string $code = 'kitungwa')
    {
        return $this->post(route('guardian.login.post'), ['school_code' => $code, 'phone' => $phone, 'password' => $password]);
    }

    public function test_registering_on_the_website_saves_the_number_as_0713(): void
    {
        $this->postJson('/api/public/guardian-registration/kitungwa', [
            'parentName' => 'Rehema Mussa', 'phone' => '+255 754 123 456', 'childAdmissionNo' => '0001',
        ], ['X-API-Key' => 'test-key'])
            ->assertOk()
            ->assertJsonPath('login.phone', '0754123456')
            ->assertJsonPath('login.password', '0754123456');

        $this->assertSame('0754123456', User::withoutGlobalScopes()->where('phone', '0754123456')->sole()->phone);
        $this->assertSame('0754123456', Guardian::withoutGlobalScope('school')->sole()->phone);
    }

    public function test_registering_again_with_the_number_written_another_way_finds_the_same_account(): void
    {
        $user = $this->parent('0754123456');

        $this->postJson('/api/public/guardian-registration/kitungwa', [
            'parentName' => 'Rehema Mussa', 'phone' => '255754123456', 'childAdmissionNo' => '0001',
        ], ['X-API-Key' => 'test-key'])->assertOk()->assertJsonPath('new_account', false);

        $this->assertSame(1, User::withoutGlobalScopes()->whereNotNull('phone')->count());
        $this->assertSame($user->id, Guardian::withoutGlobalScope('school')->sole()->user_id);
    }

    public function test_the_phone_number_works_in_any_form_and_leads_to_choosing_a_password(): void
    {
        $user = $this->parent('+255754123456');   // an older account saved with +255

        foreach (['0754 123 456', '255754123456', '+255 754 123 456'] as $written) {
            $this->login($written, '0754123456')
                ->assertRedirect(route('guardian.password.edit'))
                ->assertSessionHas(GuardianLoginController::MUST_CHANGE_PASSWORD, true);
            $this->assertAuthenticatedAs($user);
            auth()->logout();
            $this->flushSession();
        }
    }

    public function test_a_wrong_password_or_another_school_is_refused(): void
    {
        $this->parent('0754123456');
        School::create(['name' => 'Other', 'slug' => 'other', 'subscription_status' => 'active', 'plan' => 'pro']);

        $this->login('0754123456', 'wrong-one')->assertSessionHasErrors('phone');
        $this->login('0754123456', '0754123456', 'other')->assertSessionHasErrors('phone');
        $this->assertGuest();
    }

    public function test_the_portal_waits_until_the_parent_has_chosen_a_password(): void
    {
        $user = $this->parent('0754123456');
        $this->login('0754123456', '0754123456');

        $this->get(route('guardian.dashboard'))->assertRedirect(route('guardian.password.edit'));
        $this->get(route('guardian.password.edit'))->assertOk()->assertSee('choose your own password');

        $this->put(route('guardian.password.update'), ['password' => '0754123456', 'password_confirmation' => '0754123456'])
            ->assertSessionHasErrors('password');
        $this->put(route('guardian.password.update'), ['password' => 'mtoto2027', 'password_confirmation' => 'mtoto2027'])
            ->assertRedirect(route('guardian.dashboard'))
            ->assertSessionMissing(GuardianLoginController::MUST_CHANGE_PASSWORD);

        $this->assertTrue(Hash::check('mtoto2027', $user->fresh()->password));
        auth()->logout();
        $this->flushSession();

        $this->login('0754123456', '0754123456')->assertSessionHasErrors('phone');
        $this->login('+255754123456', 'mtoto2027')->assertRedirect(route('guardian.dashboard'));
    }

    public function test_changing_the_password_later_needs_the_current_one(): void
    {
        $this->parent('0754123456', 'mtoto2027');
        $this->login('0754123456', 'mtoto2027')->assertRedirect(route('guardian.dashboard'));

        $this->put(route('guardian.password.update'), ['password' => 'newpass99', 'password_confirmation' => 'newpass99'])
            ->assertSessionHasErrors('current_password');
        $this->put(route('guardian.password.update'), ['current_password' => 'wrong', 'password' => 'newpass99', 'password_confirmation' => 'newpass99'])
            ->assertSessionHasErrors('current_password');
        $this->put(route('guardian.password.update'), ['current_password' => 'mtoto2027', 'password' => 'newpass99', 'password_confirmation' => 'newpass99'])
            ->assertSessionHasNoErrors();
    }

    public function test_staff_can_set_a_forgotten_password_back_to_the_phone_number(): void
    {
        $user = $this->parent('+255 754 123 456', 'forgotten');
        $guardian = Guardian::withoutGlobalScope('school')->sole();
        config(['tenancy.default_school_id' => $this->school->id]);
        $staff = User::factory()->create(['school_id' => $this->school->id]);
        $staff->assignRole(Role::findOrCreate('secretary', 'web'));
        $staff->givePermissionTo(Permission::findOrCreate('edit guardians', 'web'));

        $staff->givePermissionTo(Permission::findOrCreate('view guardians', 'web'));
        $this->actingAs($staff)->get(route('guardians.show', $guardian))
            ->assertOk()->assertSee('Reset password to phone number');

        $this->actingAs($staff)->post(route('guardians.reset-password', $guardian))
            ->assertSessionHas('success');

        $user->refresh();
        $this->assertSame('0754123456', $user->phone);
        $this->assertTrue(Hash::check('0754123456', $user->password));
    }

    /** A guardian from the fees sheet: linked to the student, no parent account. */
    private function sheetGuardian(string $phone): Guardian
    {
        $guardian = Guardian::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'first_name' => 'Mzazi', 'last_name' => 'wa Bertha Maijo',
            'relation_to_student' => 'Parent/Guardian', 'phone' => $phone,
        ]);
        $this->student->forceFill(['guardian_id' => $guardian->id])->saveQuietly();

        return $guardian;
    }

    public function test_a_guardian_without_an_account_signs_in_with_the_number_and_gets_one(): void
    {
        $guardian = $this->sheetGuardian('0787716301');

        $this->login('+255 787 716 301', '0787716301')->assertRedirect(route('guardian.password.edit'));

        $user = User::withoutGlobalScopes()->where('phone', '0787716301')->sole();
        $this->assertTrue($user->hasRole('guardian'));
        $this->assertSame($this->school->id, $user->school_id);
        $this->assertSame('Mzazi wa Bertha Maijo', $user->name);
        $this->assertSame('guardian.0787716301@parents.kitungwa.local', $user->email);
        $this->assertTrue(Hash::check('0787716301', $user->password));
        $this->assertSame($user->id, $guardian->fresh()->user_id);
        $this->assertAuthenticatedAs($user);
        $this->assertTrue(session(GuardianLoginController::MUST_CHANGE_PASSWORD));

        // They choose a password and see their child.
        $this->put(route('guardian.password.update'), ['password' => 'maijo-2027', 'password_confirmation' => 'maijo-2027'])
            ->assertRedirect(route('guardian.dashboard'));
        $this->get(route('guardian.dashboard'))->assertOk()->assertSee($this->student->first_name);

        // With their number as password again (say after a reset): the same account, no second one.
        auth()->logout();
        $user->forceFill(['password' => Hash::make('0787716301')])->save();
        $this->login('0787716301', '0787716301')->assertRedirect(route('guardian.password.edit'));
        $this->assertSame(1, User::withoutGlobalScopes()->where('phone', '0787716301')->count());
    }

    public function test_no_account_is_made_with_a_wrong_password_or_an_unknown_number(): void
    {
        $this->sheetGuardian('0787716301');

        $this->login('0787716301', 'secret123')->assertSessionHasErrors(['phone' => 'The phone number or password is incorrect.']);
        $this->login('0711111111', '0711111111')->assertSessionHasErrors(['phone' => 'The phone number or password is incorrect.']);
        $this->login('0787716301', '0787716301', 'other-school')->assertSessionHasErrors('school_code');

        $this->assertSame(0, User::withoutGlobalScopes()->count());
        $this->assertGuest();
    }

    public function test_a_parent_who_has_an_account_keeps_it(): void
    {
        $this->parent('0787716301', 'my-own-password');

        $this->login('0787716301', '0787716301')->assertSessionHasErrors(['phone' => 'The phone number or password is incorrect.']);

        $this->assertSame(1, User::withoutGlobalScopes()->count());
        $this->assertGuest();
    }

    public function test_the_guardian_email_is_used_when_free(): void
    {
        $guardian = $this->sheetGuardian('0787716301');
        $guardian->forceFill(['email' => 'maijo@example.com'])->saveQuietly();

        $this->login('0787716301', '0787716301');

        $this->assertSame('maijo@example.com', User::withoutGlobalScopes()->sole()->email);
    }

    public function test_the_login_page_shows_one_error(): void
    {
        $this->sheetGuardian('0787716301');

        // The old parent form's post lands on the shared page with its message, once.
        $this->from(route('guardian.login'))->login('0787716301', 'wrong-password')->assertRedirect(route('guardian.login'));
        $this->get(route('guardian.login'))->assertRedirect(route('login'));
        $html = $this->get(route('login'))->getContent();

        $this->assertSame(1, substr_count($html, 'The phone number or password is incorrect.'));
    }
}
