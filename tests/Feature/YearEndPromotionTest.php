<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\FeeAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Students → Promotion moves every class up for the new year and graduates
 * the top class; next year's class bills then use each student's credit.
 */
class YearEndPromotionTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    /** @var array<int, SchoolClass> level => class */
    private array $forms = [];
    private AcademicSession $year2026;
    private AcademicSession $year2027;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        foreach ([1, 2, 3, 4] as $level) {
            $this->forms[$level] = SchoolClass::withoutGlobalScope('school')->create([
                'school_id' => $this->school->id, 'name' => "Form {$level}", 'level' => (string) $level, 'section' => 'A', 'capacity' => 60,
            ]);
        }
        $this->year2026 = AcademicSession::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => '2026', 'is_current' => true, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $this->year2027 = AcademicSession::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => '2027', 'is_current' => false, 'start_date' => '2027-01-01', 'end_date' => '2027-12-31']);

        foreach (['0001' => 1, '0002' => 1, '0101' => 2, '0201' => 3, '0301' => 4] as $no => $level) {
            $this->student($no, $level);
        }
        $this->student('0302', 4, 'inactive');
    }

    private function student(string $no, int $level, string $status = 'active'): Student
    {
        return Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => $no, 'class_id' => $this->forms[$level]->id,
            'academic_session_id' => $this->year2026->id, 'guardian_id' => null, 'status' => $status,
        ]);
    }

    private function find(string $no): Student
    {
        return Student::withoutGlobalScope('school')->where('admission_no', $no)->sole();
    }

    private function staff(array $permissions = ['manage promotions']): User
    {
        config(['tenancy.default_school_id' => $this->school->id]);
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function move(array $extra = [])
    {
        return $this->actingAs($this->staff())->post(route('promotion.run'), array_merge([
            'to_session_id' => $this->year2027->id, 'keep' => '0002', 'check_only' => '0',
        ], $extra));
    }

    public function test_the_page_offers_each_class_its_next_class_and_graduates_the_top_one(): void
    {
        $this->actingAs($this->staff())->get(route('promotion.index'))
            ->assertOk()
            ->assertSee('Move students up for the new year')
            ->assertSee('<option value="'.$this->forms[2]->id.'" selected>Form 2</option>', false)
            ->assertSee('<option value="graduate" selected>Graduate (leaves school)</option>', false)
            ->assertSee('<option value="'.$this->year2027->id.'" selected>', false);
    }

    public function test_check_only_changes_nothing(): void
    {
        $this->move(['check_only' => '1'])->assertRedirect(route('promotion.index'))
            ->assertSessionHas('promotion_report', fn ($r) => $r['saved'] === false && $r['moved'] === 3 && $r['graduated'] === 1
                && count($r['kept']) === 1 && str_starts_with($r['kept'][0], '0002 ') && str_ends_with($r['kept'][0], ' stays in Form 1'));

        $this->assertSame($this->forms[1]->id, $this->find('0001')->class_id);
        $this->assertSame('active', $this->find('0301')->status);
        $this->assertSame(0, Enrollment::withoutGlobalScope('school')->count());
    }

    public function test_every_class_moves_up_the_top_class_graduates_and_details_stay(): void
    {
        $guardian = Guardian::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'first_name' => 'Mzazi', 'last_name' => 'wa Asha', 'relation_to_student' => 'Parent/Guardian', 'phone' => '0787716301']);
        $asha = $this->find('0001');
        $asha->forceFill(['guardian_id' => $guardian->id])->saveQuietly();
        $credit = FeeAccount::setBroughtForward($asha, 2026, -1540000);

        $this->move()->assertSessionHas('promotion_report', fn ($r) => $r['saved'] && $r['moved'] === 3 && $r['graduated'] === 1);

        $this->assertSame($this->forms[2]->id, $this->find('0001')->class_id);
        $this->assertSame($this->year2027->id, $this->find('0001')->academic_session_id);
        $this->assertSame($this->forms[1]->id, $this->find('0002')->class_id);   // repeating
        $this->assertSame($this->forms[3]->id, $this->find('0101')->class_id);
        $this->assertSame($this->forms[4]->id, $this->find('0201')->class_id);
        $this->assertSame('graduated', $this->find('0301')->status);
        $this->assertSame('inactive', $this->find('0302')->status);
        $this->assertSame($this->forms[4]->id, $this->find('0302')->class_id);

        // Names, guardian and the credit stay with the student.
        $this->assertSame($guardian->id, $this->find('0001')->guardian_id);
        $this->assertSame(-1540000.0, (float) $credit->fresh()->balance);

        // Marks and results go by the new enrollments.
        $enrollment = Enrollment::withoutGlobalScope('school')->where('student_id', $asha->id)->sole();
        $this->assertSame([$this->forms[2]->id, $this->year2027->id, 'F2A-001'], [$enrollment->class_id, $enrollment->academic_session_id, $enrollment->roll_no]);
        $this->assertSame(3, Enrollment::withoutGlobalScope('school')->count());

        // The website's class list: the graduates are gone, the rest are in their new class.
        config(['services.public_api.key' => 'test-key']);
        $list = $this->getJson('/api/public/students-by-class/kitungwa', ['X-API-Key' => 'test-key'])->assertOk()->json();
        $this->assertSame(['0002'], collect($list['Form 1'])->pluck('admission_no')->all());
        $this->assertSame(['0001'], collect($list['Form 2'])->pluck('admission_no')->all());
        $this->assertSame(['0201'], collect($list['Form 4'])->pluck('admission_no')->all());

        // A second run into 2027 is refused: it would move everyone up again.
        $this->move()->assertSessionHas('promotion_report', fn ($r) => str_contains($r['problems'][0] ?? '', 'already been moved up to 2027'));
        $this->assertSame($this->forms[2]->id, $this->find('0001')->class_id);
    }

    public function test_the_move_can_be_undone(): void
    {
        $this->move();
        $this->actingAs($this->staff())->get(route('promotion.index'))->assertSee('Undo this move');

        $this->actingAs($this->staff())->post(route('promotion.undo'))
            ->assertSessionHas('success', 'Undone: 4 students are back in the class they were in before the move to 2027.');

        $this->assertSame($this->forms[1]->id, $this->find('0001')->class_id);
        $this->assertSame($this->year2026->id, $this->find('0001')->academic_session_id);
        $this->assertSame('active', $this->find('0301')->status);
        $this->assertSame(0, Enrollment::withoutGlobalScope('school')->count());

        // And it can be done again.
        $this->move()->assertSessionHas('promotion_report', fn ($r) => $r['saved']);
        $this->assertSame($this->forms[2]->id, $this->find('0001')->class_id);
    }

    public function test_next_years_class_bill_goes_to_the_class_now_and_uses_credit(): void
    {
        $asha = $this->find('0001');
        $big = FeeAccount::setBroughtForward($asha, 2026, -1540000);
        $juma = $this->student('0003', 1);
        $small = FeeAccount::setBroughtForward($juma, 2026, -100000);
        $this->move();

        $this->actingAs($this->staff(['create bills', 'view bills']))->post(route('finance.bills.store'), [
            'title' => 'School fees 2027 Term 1', 'amount' => 1000000, 'due_date' => '2027-01-10', 'class_id' => $this->forms[2]->id,
            'academic_session_id' => $this->year2027->id,
        ])->assertSessionHas('success', 'Bill for 2027 created and assigned to 2 students. 2 of them had credit: TZS 1,100,000 of it now pays this bill.');

        // Form 2 now: the two moved up from Form 1, not last year's Form 2 (now Form 3).
        $bills = StudentBill::withoutGlobalScope('school')->whereNotNull('bill_id')->get()->keyBy('student_id');
        $this->assertEqualsCanonicalizing([$asha->id, $juma->id], $bills->keys()->all());

        $this->assertSame([1000000.0, 0.0, 'paid'], [(float) $bills[$asha->id]->amount_paid, (float) $bills[$asha->id]->balance, $bills[$asha->id]->status]);
        $this->assertSame([-540000.0, 'overpaid'], [(float) $big->fresh()->balance, $big->fresh()->status]);

        $this->assertSame([100000.0, 900000.0, 'partial'], [(float) $bills[$juma->id]->amount_paid, (float) $bills[$juma->id]->balance, $bills[$juma->id]->status]);
        $this->assertSame([0.0, 'paid'], [(float) $small->fresh()->balance, $small->fresh()->status]);

        // The totals parents see are unchanged by using the credit.
        $this->assertSame(-540000.0, FeeAccount::summary($asha->fresh())['totals']['balance']);
        $this->assertSame(900000.0, FeeAccount::summary($juma->fresh())['totals']['balance']);
    }

    public function test_a_credit_imported_after_the_bills_pays_them(): void
    {
        $asha = $this->find('0001');
        $bill = StudentBill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'student_id' => $asha->id, 'bill_id' => null, 'total_amount' => 500000,
            'amount_paid' => 0, 'balance' => 500000, 'status' => 'unpaid', 'notes' => 'Custom fee',
        ]);

        FeeAccount::setBroughtForward($asha, 2026, -102000);
        $this->assertSame(102000.0, FeeAccount::useCredit($asha));

        $this->assertSame([102000.0, 398000.0, 'partial', 'Custom fee'], [(float) $bill->fresh()->amount_paid, (float) $bill->fresh()->balance, $bill->fresh()->status, $bill->fresh()->notes]);
        $this->assertSame(0.0, FeeAccount::useCredit($asha));   // nothing left to use
    }
}
