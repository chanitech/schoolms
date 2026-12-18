<?php

namespace Tests\Feature\Api;

use App\Http\Controllers\Api\GuardianRegistrationController;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Parent self-registration from a school's public website. The important
 * property: knowing a child's admission number is not enough to become their
 * guardian, and an existing guardian link is never replaced from here.
 */
class GuardianRegistrationControllerTest extends TestCase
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

        $this->school = School::create([
            'name' => 'Test School',
            'slug' => 'test-school',
            'subscription_status' => 'active',
            'plan' => 'pro',
        ]);

        $class = SchoolClass::create([
            'school_id' => $this->school->id,
            'name' => 'Form 1',
            'level' => '1',
        ]);

        $this->student = Student::create([
            'school_id' => $this->school->id,
            'admission_no' => 'KASS/2026/001',
            'first_name' => 'Asha',
            'middle_name' => 'Neema',
            'last_name' => 'Mwita',
            'gender' => 'female',
            'date_of_birth' => '2012-03-14',
            'class_id' => $class->id,
            'status' => 'active',
        ]);
    }

    private function register(array $overrides = [], array $headers = [])
    {
        return $this->postJson(
            "/api/public/guardian-registration/{$this->school->slug}",
            array_merge([
                'parentName' => 'Juma Mwita',
                'email' => 'juma@example.com',
                'phone' => '0712 345 678',
                'childAdmissionNo' => 'KASS/2026/001',
                'childDateOfBirth' => '2012-03-14',
            ], $overrides),
            array_merge(['X-API-Key' => $this->apiKey], $headers),
        );
    }

    private function existingGuardian(string $phone, ?User $user = null): Guardian
    {
        $guardian = Guardian::create([
            'school_id' => $this->school->id,
            'user_id' => $user?->id,
            'first_name' => 'Real',
            'last_name' => 'Parent',
            'gender' => 'female',
            'relation_to_student' => 'Mother',
            'phone' => $phone,
        ]);

        $this->student->update(['guardian_id' => $guardian->id]);

        return $guardian;
    }

    private function guardianUser(string $phone): User
    {
        $user = User::create([
            'school_id' => $this->school->id,
            'first_name' => 'Real',
            'last_name' => 'Parent',
            'name' => 'Real Parent',
            'email' => "real.{$phone}@example.com",
            'phone' => $phone,
            'password' => Hash::make('their-own-password'),
        ]);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'guardian', 'guard_name' => 'web']);
        $user->assignRole('guardian');

        return $user;
    }

    public function test_requires_the_api_key(): void
    {
        $this->register([], ['X-API-Key' => 'wrong'])->assertUnauthorized();
    }

    public function test_requires_the_childs_date_of_birth(): void
    {
        $this->register(['childDateOfBirth' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('childDateOfBirth');

        $this->assertNull($this->student->fresh()->guardian_id);
    }

    public function test_parent_with_matching_admission_number_and_date_of_birth_is_linked(): void
    {
        $response = $this->register();

        $response->assertOk()->assertJson([
            'success' => true,
            'new_account' => true,
            'login' => ['phone' => '0712345678'],
            'student' => ['name' => 'Asha Neema Mwita', 'class' => 'Form 1'],
        ]);

        $user = User::withoutSchoolScope()->where('phone', '0712345678')->sole();
        $this->assertTrue($user->hasRole('guardian'));

        // A random temporary password, never the phone number; the parent
        // must replace it at first login.
        $password = $response->json('login.password');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $password);
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertFalse(Hash::check('0712345678', $user->password));
        $this->assertTrue($user->must_change_password);

        $guardian = Guardian::withoutSchoolScope()->where('user_id', $user->id)->sole();
        $this->assertSame($guardian->id, $this->student->fresh()->guardian_id);
        $this->assertSame($this->school->id, (int) $guardian->school_id);
    }

    public function test_wrong_date_of_birth_is_refused_with_the_same_message_as_an_unknown_admission_number(): void
    {
        $wrongDob = $this->register(['childDateOfBirth' => '2012-03-15']);
        $unknownAdmission = $this->register(['childAdmissionNo' => 'KASS/2026/999']);

        $wrongDob->assertUnprocessable()->assertJsonValidationErrors('childAdmissionNo');
        $unknownAdmission->assertUnprocessable()->assertJsonValidationErrors('childAdmissionNo');
        $this->assertSame(
            $wrongDob->json('errors.childAdmissionNo'),
            $unknownAdmission->json('errors.childAdmissionNo'),
        );

        $this->assertNull($this->student->fresh()->guardian_id);
        $this->assertSame(0, User::withoutSchoolScope()->count());
    }

    public function test_a_student_with_a_guardian_cannot_be_taken_over_by_someone_else(): void
    {
        $guardian = $this->existingGuardian('0700000001', $this->guardianUser('0700000001'));

        $this->register(['phone' => '0799999999', 'parentName' => 'Stranger'])
            ->assertStatus(409)
            ->assertJson(['message' => 'This student already has a registered parent/guardian. If you are also a parent or guardian, please contact the school office.']);

        $this->assertSame($guardian->id, $this->student->fresh()->guardian_id);
        $this->assertFalse(User::withoutSchoolScope()->where('phone', '0799999999')->exists());
    }

    public function test_the_guardian_on_file_registering_again_is_a_no_op(): void
    {
        $user = $this->guardianUser('0700000001');
        $guardian = $this->existingGuardian('0700000001', $user);

        $this->register(['phone' => '0700 000 001'])
            ->assertOk()
            ->assertJson(['success' => true, 'new_account' => false, 'login' => null]);

        $this->assertSame($guardian->id, $this->student->fresh()->guardian_id);
        // Their own password is untouched.
        $this->assertTrue(Hash::check('their-own-password', $user->fresh()->password));
    }

    public function test_guardian_entered_by_staff_without_a_login_gets_an_account_on_the_same_record(): void
    {
        $guardian = $this->existingGuardian('0700000001');

        $this->register(['phone' => '0700000001'])
            ->assertOk()
            ->assertJson(['success' => true, 'new_account' => true, 'login' => ['phone' => '0700000001']]);

        $user = User::withoutSchoolScope()->where('phone', '0700000001')->sole();
        $this->assertSame($user->id, (int) $guardian->fresh()->user_id);
        $this->assertSame($guardian->id, $this->student->fresh()->guardian_id);
        $this->assertSame(1, Guardian::withoutSchoolScope()->count());
    }

    public function test_guardian_on_file_who_already_has_a_login_for_a_sibling_keeps_one_profile(): void
    {
        // Staff recorded the mother (no login) on this student...
        $this->existingGuardian('0700000001');

        // ...and she already self-registered for a sibling, so her login has
        // its own guardian profile.
        $user = $this->guardianUser('0700000001');
        $profile = Guardian::create([
            'school_id' => $this->school->id,
            'user_id' => $user->id,
            'first_name' => 'Real',
            'last_name' => 'Parent',
            'relation_to_student' => 'Parent/Guardian',
            'phone' => '0700 000 001',
        ]);

        $this->register(['phone' => '0700000001'])
            ->assertOk()
            ->assertJson(['success' => true, 'new_account' => false, 'login' => null]);

        // Both children now show up under her one login.
        $this->assertSame($profile->id, $this->student->fresh()->guardian_id);
    }

    public function test_failed_attempts_are_throttled_per_admission_number(): void
    {
        for ($i = 0; $i < GuardianRegistrationController::MAX_FAILED_ATTEMPTS; $i++) {
            $this->register(['childDateOfBirth' => '2011-01-'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT)])
                ->assertUnprocessable();
        }

        // Locked now, even with the right date of birth.
        $this->register()->assertStatus(429);
        $this->assertNull($this->student->fresh()->guardian_id);
    }

    public function test_inactive_students_cannot_be_linked(): void
    {
        $this->student->update(['status' => 'graduated']);

        $this->register()->assertUnprocessable()->assertJsonValidationErrors('childAdmissionNo');
        $this->assertNull($this->student->fresh()->guardian_id);
    }
}
