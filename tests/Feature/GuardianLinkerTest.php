<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\BalanceBroughtForwardImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The year-end sheet's phone numbers link students to guardians: one
 * guardian per number, brothers and sisters sharing one, never twice.
 */
class GuardianLinkerTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        $this->class = SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => 'Form 1', 'level' => '1', 'section' => 'A', 'capacity' => 60,
        ]);
        foreach (['0001' => ['ASHA', 'MUSSA'], '0002' => ['JUMA', 'MUSSA'], '0003' => ['NEEMA', 'JOHN'], '0004' => ['PETER', 'ALLY']] as $no => [$first, $last]) {
            Student::factory()->create([
                'school_id' => $this->school->id, 'admission_no' => $no, 'class_id' => $this->class->id,
                'first_name' => $first, 'last_name' => $last,
                'academic_session_id' => null, 'guardian_id' => null, 'phone' => null, 'status' => 'active',
            ]);
        }
    }

    private function student(string $no): Student
    {
        return Student::withoutGlobalScope('school')->where('admission_no', $no)->sole();
    }

    private function guardian(string $phone, ?int $userId = null, string $first = 'Rehema'): Guardian
    {
        return Guardian::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'user_id' => $userId, 'first_name' => $first, 'last_name' => 'Kimaro',
            'relation_to_student' => 'Mother', 'phone' => $phone,
        ]);
    }

    private function guardians(): int
    {
        return Guardian::withoutGlobalScope('school')->count();
    }

    /** Asha and Juma are siblings on one number, written two ways; Neema has her own; Peter has none. */
    private function import(bool $save = true): array
    {
        return BalanceBroughtForwardImport::run($this->school, 2026, [
            ['admission_no' => '0001', 'balance' => '378000', 'phones' => '0754 123 456/0688111222'],
            ['admission_no' => '0002', 'balance' => '-300000', 'phones' => '255754123456'],
            ['admission_no' => '0003', 'balance' => '0', 'phones' => '0713000000'],
            ['admission_no' => '0004', 'balance' => '50000', 'phones' => ''],
        ], $save);
    }

    public function test_checking_only_reports_and_changes_nothing(): void
    {
        $report = $this->import(false);

        $g = $report['guardians'];
        $this->assertSame(2, $g['created']);      // one for the siblings' number, one for Neema
        $this->assertSame(3, $g['to_new']);
        $this->assertSame(0, $g['to_existing']);
        $this->assertSame(1, $g['no_phone']);
        $this->assertSame(0, $this->guardians());
        $this->assertNull($this->student('0001')->guardian_id);
    }

    public function test_siblings_on_one_number_share_one_new_guardian(): void
    {
        $this->import();

        $this->assertSame(2, $this->guardians());
        $asha = $this->student('0001');
        $this->assertNotNull($asha->guardian_id);
        $this->assertSame($asha->guardian_id, $this->student('0002')->guardian_id);
        $this->assertNotSame($asha->guardian_id, $this->student('0003')->guardian_id);
        $this->assertNull($this->student('0004')->guardian_id);

        $guardian = Guardian::withoutGlobalScope('school')->find($asha->guardian_id);
        $this->assertSame('Mzazi', $guardian->first_name);
        $this->assertSame('wa Asha Mussa', $guardian->last_name);
        $this->assertSame('0754123456', $guardian->phone);
        $this->assertSame($this->school->id, $guardian->school_id);
    }

    public function test_an_existing_guardian_with_the_number_in_another_format_is_reused(): void
    {
        $existing = $this->guardian('+255 688 111 222');   // Asha's second number

        $report = $this->import();

        $this->assertSame($existing->id, $this->student('0001')->guardian_id);
        $this->assertSame($existing->id, $this->student('0002')->guardian_id);   // same family as Asha's first number
        $this->assertSame(1, $report['guardians']['created']);                   // only Neema's number is new
        $this->assertSame(2, $report['guardians']['to_existing']);
    }

    public function test_importing_again_makes_no_duplicates(): void
    {
        $this->import();
        $report = $this->import();

        $this->assertSame(2, $this->guardians());
        $this->assertSame(3, $report['guardians']['already']);
        $this->assertSame(0, $report['guardians']['created']);
        $this->assertSame(3, StudentBill::withoutGlobalScope('school')->whereNotNull('carried_from_year')->count());
    }

    public function test_a_guardian_with_another_number_is_replaced_unless_the_parent_logs_in(): void
    {
        $staffMade = $this->guardian('0699000111');
        $this->student('0003')->forceFill(['guardian_id' => $staffMade->id])->saveQuietly();
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $withLogin = $this->guardian('0699000222', $user->id);
        $this->student('0001')->forceFill(['guardian_id' => $withLogin->id])->saveQuietly();

        $report = $this->import();

        $this->assertSame($withLogin->id, $this->student('0001')->guardian_id);      // kept
        $this->assertNotSame($staffMade->id, $this->student('0003')->guardian_id);   // moved to the sheet's number
        $this->assertSame('0713000000', Guardian::withoutGlobalScope('school')->find($this->student('0003')->guardian_id)->phone);
        $this->assertCount(1, $report['guardians']['kept']);
        $this->assertCount(1, $report['guardians']['moved']);
        $this->assertStringContainsString('0699000111', $report['guardians']['moved'][0]);
    }

    public function test_registering_on_the_website_takes_over_the_guardian_from_the_sheet(): void
    {
        config(['services.public_api.key' => 'test-key']);
        Role::findOrCreate('guardian', 'web');
        $this->import();
        $guardianId = $this->student('0001')->guardian_id;

        $this->postJson('/api/public/guardian-registration/kitungwa', [
            'parentName' => 'Mussa Juma', 'phone' => '0754 123 456', 'childAdmissionNo' => '0002',
        ], ['X-API-Key' => 'test-key'])->assertOk();

        $this->assertSame(2, $this->guardians());
        $guardian = Guardian::withoutGlobalScope('school')->find($guardianId);
        $this->assertNotNull($guardian->user_id);
        $this->assertSame('Mussa', $guardian->first_name);
        $this->assertSame('Juma', $guardian->last_name);
        $this->assertSame($guardianId, $this->student('0002')->guardian_id);
    }

    public function test_registering_keeps_a_named_guardian_name(): void
    {
        config(['services.public_api.key' => 'test-key']);
        Role::findOrCreate('guardian', 'web');
        $existing = $this->guardian('0713000000');

        $this->postJson('/api/public/guardian-registration/kitungwa', [
            'parentName' => 'Someone Else', 'phone' => '+255713000000', 'childAdmissionNo' => '0003',
        ], ['X-API-Key' => 'test-key'])->assertOk();

        $this->assertSame(1, $this->guardians());
        $existing->refresh();
        $this->assertNotNull($existing->user_id);
        $this->assertSame('Rehema', $existing->first_name);
    }

    public function test_the_parent_portal_names_the_balance_brought_forward(): void
    {
        Role::findOrCreate('guardian', 'web');
        $this->import();
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole('guardian');
        Guardian::withoutGlobalScope('school')->find($this->student('0001')->guardian_id)->update(['user_id' => $user->id]);
        app()->instance('currentSchool', $this->school);

        $this->actingAs($user)->withSession(['tenant_school_id' => $this->school->id])
            ->get(route('guardian.fees'))
            ->assertOk()
            ->assertSee('Balance brought forward from 2026')
            ->assertSee('Credit brought forward from 2026', false);
    }
}
