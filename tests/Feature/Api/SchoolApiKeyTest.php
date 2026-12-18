<?php

namespace Tests\Feature\Api;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The public website API is multi-tenant: a school's website must use that
 * school's own key, and can never reach another school's students.
 */
class SchoolApiKeyTest extends TestCase
{
    use RefreshDatabase;

    private string $sharedKey = 'test-shared-key';
    private School $kitungwa;
    private School $other;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config(['services.public_api.key' => $this->sharedKey]);

        $this->kitungwa = $this->school('kitungwa', 'Kitungwa', 'Asha', 'KASS/001');
        $this->other = $this->school('other-school', 'Other School', 'Baraka', 'OTH/001');
    }

    private function school(string $slug, string $name, string $studentName, string $admissionNo): School
    {
        $school = School::create([
            'name' => $name,
            'slug' => $slug,
            'subscription_status' => 'active',
            'plan' => 'pro',
        ]);

        $class = SchoolClass::create(['school_id' => $school->id, 'name' => 'Form 2', 'level' => '2']);

        Student::create([
            'school_id' => $school->id,
            'admission_no' => $admissionNo,
            'first_name' => $studentName,
            'last_name' => 'Test',
            'gender' => 'female',
            'date_of_birth' => '2011-05-05',
            'class_id' => $class->id,
            'status' => 'active',
        ]);

        return $school;
    }

    private function directory(string $slug, ?string $key)
    {
        return $this->getJson("/api/public/students-by-class/{$slug}", $key === null ? [] : ['X-API-Key' => $key]);
    }

    public function test_a_school_with_its_own_key_accepts_only_that_key(): void
    {
        $key = $this->kitungwa->regeneratePublicApiKey();

        $this->directory('kitungwa', $key)
            ->assertOk()
            ->assertExactJson(['Form 2' => [['name' => 'Asha Test', 'admission_no' => 'KASS/001']]]);

        // The shared key no longer works for this school.
        $this->directory('kitungwa', $this->sharedKey)->assertUnauthorized();
        $this->directory('kitungwa', null)->assertUnauthorized();
    }

    public function test_one_schools_key_cannot_read_another_school(): void
    {
        $kitungwaKey = $this->kitungwa->regeneratePublicApiKey();
        $otherKey = $this->other->regeneratePublicApiKey();

        $this->directory('other-school', $kitungwaKey)->assertUnauthorized();
        $this->directory('kitungwa', $otherKey)->assertUnauthorized();

        $this->directory('other-school', $otherKey)
            ->assertOk()
            ->assertJsonMissing(['admission_no' => 'KASS/001']);
    }

    public function test_one_schools_key_cannot_register_guardians_at_another_school(): void
    {
        $kitungwaKey = $this->kitungwa->regeneratePublicApiKey();
        $this->other->regeneratePublicApiKey();

        $this->postJson('/api/public/guardian-registration/other-school', [
            'parentName' => 'Intruder',
            'phone' => '0799999999',
            'childAdmissionNo' => 'OTH/001',
            'childDateOfBirth' => '2011-05-05',
        ], ['X-API-Key' => $kitungwaKey])->assertUnauthorized();

        $this->assertNull(Student::withoutSchoolScope()->where('admission_no', 'OTH/001')->value('guardian_id'));
    }

    public function test_a_school_without_its_own_key_still_accepts_the_shared_key(): void
    {
        $this->directory('kitungwa', $this->sharedKey)->assertOk();
        $this->directory('kitungwa', 'wrong')->assertUnauthorized();

        // ...but never another school's own key.
        $otherKey = $this->other->regeneratePublicApiKey();
        $this->directory('kitungwa', $otherKey)->assertUnauthorized();
    }

    public function test_the_legacy_kitungwa_slug_uses_the_kitungwa_key(): void
    {
        $key = $this->kitungwa->regeneratePublicApiKey();

        $this->directory('kitungwa-adventist-secondary-school', $key)->assertOk();
        $this->directory('kitungwa-adventist-secondary-school', $this->sharedKey)->assertUnauthorized();
    }

    public function test_unknown_school_is_unauthorized(): void
    {
        $this->directory('no-such-school', $this->sharedKey)->assertUnauthorized();
    }

    public function test_command_issues_shows_and_rotates_a_key(): void
    {
        $this->artisan('school:api-key', ['school' => 'kitungwa'])->assertSuccessful();
        $first = $this->kitungwa->fresh()->public_api_key;
        $this->assertSame(64, strlen($first));

        // Without --rotate the existing key is kept.
        $this->artisan('school:api-key', ['school' => 'kitungwa'])
            ->expectsOutputToContain($first)
            ->assertSuccessful();
        $this->assertSame($first, $this->kitungwa->fresh()->public_api_key);

        $this->artisan('school:api-key', ['school' => 'kitungwa', '--rotate' => true])->assertSuccessful();
        $second = $this->kitungwa->fresh()->public_api_key;
        $this->assertNotSame($first, $second);
        $this->directory('kitungwa', $first)->assertUnauthorized();
        $this->directory('kitungwa', $second)->assertOk();

        $this->artisan('school:api-key', ['school' => 'nope'])->assertFailed();
    }
}
