<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Staff can name the guardians made from the fees sheet ("Mzazi wa …")
 * without an email or gender, and cannot give one number to two guardians.
 */
class GuardianFormTest extends TestCase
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
    }

    private function staff(): User
    {
        config(['tenancy.default_school_id' => $this->school->id]);
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole(Role::findOrCreate('secretary', 'web'));
        foreach (['create guardians', 'edit guardians', 'view guardians'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function guardian(string $phone, array $extra = []): Guardian
    {
        return Guardian::withoutGlobalScope('school')->create(array_merge([
            'school_id' => $this->school->id, 'first_name' => 'Mzazi', 'last_name' => 'wa Asha Mussa',
            'relation_to_student' => 'Parent/Guardian', 'phone' => $phone,
        ], $extra));
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Rehema', 'last_name' => 'Mussa', 'relation_to_student' => 'Mother',
            'phone' => '0754123456', 'student_ids' => [$this->student->id],
        ], $overrides);
    }

    public function test_a_sheet_guardian_can_be_named_without_email_or_gender(): void
    {
        $guardian = $this->guardian('0754123456');
        $this->student->forceFill(['guardian_id' => $guardian->id])->saveQuietly();

        $this->actingAs($this->staff())->put(route('guardians.update', $guardian), $this->form())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('guardians.index'));

        $guardian->refresh();
        $this->assertSame('Rehema', $guardian->first_name);
        $this->assertSame('Mussa', $guardian->last_name);
        $this->assertNull($guardian->email);
        $this->assertNull($guardian->gender);
        $this->assertSame($guardian->id, $this->student->fresh()->guardian_id);
    }

    public function test_a_guardian_with_a_login_keeps_its_email_when_the_field_is_empty(): void
    {
        $login = User::factory()->create(['school_id' => $this->school->id, 'email' => 'guardian.0754123456@parents.kitungwa.local']);
        $guardian = $this->guardian('0754123456', ['user_id' => $login->id]);

        $this->actingAs($this->staff())->put(route('guardians.update', $guardian), $this->form(['email' => '']))
            ->assertSessionHasNoErrors();

        $this->assertSame('guardian.0754123456@parents.kitungwa.local', $login->fresh()->email);
        $this->assertSame('Rehema Mussa', $login->fresh()->name);
    }

    public function test_a_new_guardian_needs_no_email(): void
    {
        $this->actingAs($this->staff())->post(route('guardians.store'), $this->form())
            ->assertSessionHasNoErrors();

        $guardian = Guardian::withoutGlobalScope('school')->sole();
        $this->assertNull($guardian->email);
        $this->assertSame('guardian.0754123456@parents.kitungwa.local', $guardian->user->email);
        $this->assertSame($guardian->id, $this->student->fresh()->guardian_id);
    }

    public function test_a_number_another_guardian_has_is_refused_in_any_format(): void
    {
        $this->guardian('+255 754 123 456');

        $this->actingAs($this->staff())->post(route('guardians.store'), $this->form(['phone' => '0754123456']))
            ->assertSessionHasErrors('phone');

        $other = $this->guardian('0713000000', ['last_name' => 'wa Juma']);
        $this->actingAs($this->staff())->put(route('guardians.update', $other), $this->form(['phone' => '255754123456']))
            ->assertSessionHasErrors('phone');

        $this->assertSame(2, Guardian::withoutGlobalScope('school')->count());
    }

    public function test_an_old_duplicate_can_still_be_renamed_if_its_number_stays(): void
    {
        $this->guardian('0754123456');
        $duplicate = $this->guardian('+255754123456', ['last_name' => 'wa Juma Mussa']);

        $this->actingAs($this->staff())->put(route('guardians.update', $duplicate), $this->form(['phone' => '+255754123456']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Rehema', $duplicate->fresh()->first_name);
    }

    public function test_the_forms_do_not_mark_email_or_gender_as_required(): void
    {
        $guardian = $this->guardian('0754123456');
        $staff = $this->staff();

        foreach ([route('guardians.edit', $guardian), route('guardians.create')] as $url) {
            $html = $this->actingAs($staff)->get($url)->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/<input type="email" name="email"[^>]*>/', $html);
            $this->assertDoesNotMatchRegularExpression('/<input type="email" name="email"[^>]*required/', $html);
            $this->assertDoesNotMatchRegularExpression('/<select name="gender"[^>]*required/', $html);
            $this->assertStringContainsString('Parents sign in with their phone number', $html);
        }
    }

    public function test_staff_numbers_are_saved_as_0713(): void
    {
        $guardian = $this->guardian('0713000000', ['last_name' => 'wa Neema']);

        $this->actingAs($this->staff())->put(route('guardians.update', $guardian), $this->form(['phone' => '+255 754 123 456']))
            ->assertSessionHasNoErrors();
        $this->assertSame('0754123456', $guardian->fresh()->phone);

        $this->actingAs($this->staff())->post(route('guardians.store'), $this->form(['phone' => '255 688 111 222', 'student_ids' => []]))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Guardian::withoutGlobalScope('school')->where('phone', '0688111222')->count());
    }

    public function test_staff_search_guardians_by_name_phone_or_child(): void
    {
        $staff = $this->staff();
        $amina = $this->guardian('0754123456', ['first_name' => 'Amina', 'last_name' => 'Juma', 'email' => 'amina@example.com']);
        $this->guardian('+255 713 222 333', ['first_name' => 'Peter', 'last_name' => 'Mollel', 'national_id' => '19800101-12345']);
        $this->guardian('0688999000', ['first_name' => 'Rehema', 'last_name' => 'Mushi']);
        $this->student->forceFill(['guardian_id' => $amina->id, 'first_name' => 'Neema', 'last_name' => 'Kimaro'])->save();

        $search = fn (string $q) => $this->actingAs($staff)->get(route('guardians.index', ['search' => $q]))->assertOk();

        $search('')->assertSee('Amina')->assertSee('Peter')->assertSee('Rehema')->assertSee('placeholder="Search by name, phone', false);
        $search('amina juma')->assertSee('Amina')->assertDontSee('Mollel')->assertDontSee('Rehema')->assertSee('1 guardian found for');
        $search('+255 754 123 456')->assertSee('Amina')->assertDontSee('Mollel');     // the number in another form
        $search('713222333')->assertSee('Mollel')->assertDontSee('Amina');            // stored with spaces and +255
        $search('amina@example')->assertSee('Amina')->assertDontSee('Rehema');
        $search('19800101')->assertSee('Mollel')->assertDontSee('Amina');
        $search('Neema Kimaro')->assertSee('Amina')->assertDontSee('Rehema');          // a child's name
        $search('0001')->assertSee('Amina')->assertDontSee('Mollel');                  // a child's admission number
        $search('nobody here')->assertSee('No guardian matches "nobody here".')->assertSee('Clear');
    }
}
