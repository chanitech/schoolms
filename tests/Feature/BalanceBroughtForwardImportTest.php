<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\BalanceBroughtForwardImport;
use App\Services\FeeAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Finance → Balances brought forward: the year-end debts and credits from the
 * accounting sheet become one "brought forward" bill per student.
 */
class BalanceBroughtForwardImportTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private string $csv = "admission_no,name,account_code,balance,phones\n"
        ."0001,Asha Mussa,SKAAAB001,\"378,000\",0754 123 456/0688111222\n"
        ."0002,Juma Ali,SKAAAB002,-300000,\n"
        ."0003,Neema John,SKAAAB003,0,0713000000\n"
        ."9999,Not Registered,SKAAAB004,50000,\n"
        ."0004,Bad Row,SKAAAB005,abc,\n";

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        $class = SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => 'Form 1', 'level' => '1', 'section' => 'A', 'capacity' => 60,
        ]);
        foreach (['0001', '0002', '0003', '0004'] as $no) {
            Student::factory()->create([
                'school_id' => $this->school->id, 'admission_no' => $no, 'class_id' => $class->id,
                'academic_session_id' => null, 'guardian_id' => null, 'phone' => null, 'status' => 'active',
            ]);
        }
    }

    private function student(string $no): Student
    {
        return Student::withoutGlobalScope('school')->where('admission_no', $no)->sole();
    }

    private function carried(string $no): ?StudentBill
    {
        return StudentBill::withoutGlobalScope('school')
            ->where('student_id', $this->student($no)->id)->where('carried_from_year', 2026)->first();
    }

    private function bursar(): User
    {
        config(['tenancy.default_school_id' => $this->school->id]);
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole(Role::findOrCreate('accountant', 'web'));
        $user->givePermissionTo(Permission::findOrCreate('create student bills', 'web'));

        return $user;
    }

    private function upload(bool $checkOnly)
    {
        return $this->actingAs($this->bursar())->post(route('finance.balances.store'), array_filter([
            'file' => UploadedFile::fake()->createWithContent('madeni.csv', $this->csv),
            'year' => 2026,
            'check_only' => $checkOnly ? '1' : null,
        ]));
    }

    public function test_reading_amounts_and_phones(): void
    {
        $this->assertSame(378000.0, BalanceBroughtForwardImport::amount('378,000'));
        $this->assertSame(-11837900.0, BalanceBroughtForwardImport::amount('(11,837,900)'));
        $this->assertSame(-102000.0, BalanceBroughtForwardImport::amount('TZS -102 000'));
        $this->assertNull(BalanceBroughtForwardImport::amount('abc'));
        $this->assertSame(['255719136671', '255783809127'], BalanceBroughtForwardImport::phones('0719 136 671/0783809127; 12345'));
    }

    public function test_check_only_reports_without_saving(): void
    {
        $this->upload(true)->assertRedirect(route('finance.balances.index'));

        $this->assertSame(0, StudentBill::withoutGlobalScope('school')->count());
        $this->actingAs($this->bursar())->get(route('finance.balances.index'))
            ->assertOk()
            ->assertSee('Checked, nothing saved')
            ->assertSee('3 students')
            ->assertSee('378,000')
            ->assertSee('Row 5: 9999 Not Registered')
            ->assertSee('Row 6 (0004 Bad Row): the balance is not a number.');
    }

    public function test_import_makes_one_brought_forward_bill_per_student(): void
    {
        $this->upload(false)->assertRedirect(route('finance.balances.index'));

        $debt = $this->carried('0001');
        $this->assertEqualsWithDelta(378000, $debt->balance, 0.01);
        $this->assertSame('unpaid', $debt->status);
        $this->assertSame('Balance brought forward from 2026', $debt->notes);

        $credit = $this->carried('0002');
        $this->assertEqualsWithDelta(-300000, $credit->balance, 0.01);
        $this->assertSame('overpaid', $credit->status);

        $this->assertNull($this->carried('0003'), 'A paid-up student needs no bill.');
        $this->assertSame(2, StudentBill::withoutGlobalScope('school')->count());

        $asha = $this->student('0001');
        $this->assertSame('SKAAAB001', $asha->account_code);
        $this->assertSame(['255754123456', '255688111222'], $asha->billing_phones);
        $this->assertTrue($this->student('0003')->matchesFeePhone('0713 000 000'));
        $this->assertSame(0, Payment::withoutGlobalScope('school')->count(), 'A balance is not money received.');
    }

    public function test_importing_again_replaces_the_totals_and_keeps_payments(): void
    {
        $this->upload(false);
        $debt = $this->carried('0001');
        $debt->amount_paid = 100000;
        $debt->updateBalanceAndStatus();

        $this->csv = "admission_no,balance\n0001,400000\n";
        $this->upload(false);

        $debt = $this->carried('0001');
        $this->assertEqualsWithDelta(400000, $debt->total_amount, 0.01);
        $this->assertEqualsWithDelta(300000, $debt->balance, 0.01);
        $this->assertSame(1, StudentBill::withoutGlobalScope('school')->where('student_id', $this->student('0001')->id)->count());
        $this->assertSame('SKAAAB001', $this->student('0001')->account_code, 'Empty columns leave earlier values alone.');
    }

    public function test_students_with_other_open_bills_are_flagged(): void
    {
        StudentBill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'student_id' => $this->student('0001')->id, 'bill_id' => null,
            'total_amount' => 120000, 'amount_paid' => 0, 'balance' => 120000, 'status' => 'unpaid', 'notes' => 'Term 3 2026',
        ]);

        $report = BalanceBroughtForwardImport::run($this->school, 2026, BalanceBroughtForwardImport::readFile($this->csvFile()), false);

        $this->assertSame(['Row 2 (0001 Asha Mussa): other bills in ShulePRO have a balance of 120,000.'], $report['other_bills']);
    }

    private function csvFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bbf').'.csv';
        file_put_contents($path, $this->csv);

        return $path;
    }

    public function test_a_file_without_the_needed_columns_is_refused(): void
    {
        $this->csv = "student,amount\n0001,5000\n";

        $this->upload(false)->assertSessionHasErrors('file');
        $this->assertSame(0, StudentBill::withoutGlobalScope('school')->count());
    }

    public function test_the_page_needs_the_create_student_bills_permission(): void
    {
        config(['tenancy.default_school_id' => $this->school->id]);
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole(Role::findOrCreate('teacher', 'web'));

        $this->actingAs($user)->get(route('finance.balances.index'))->assertForbidden();
    }

    public function test_the_command_can_check_and_import(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bbf').'.csv';
        file_put_contents($path, $this->csv);

        $this->artisan('fees:import-balances', ['file' => $path, '--year' => 2026, '--school' => 'kitungwa', '--dry-run' => true])
            ->expectsOutputToContain('Checked (nothing saved) 3 students')
            ->expectsOutputToContain('Not found in ShulePRO: Row 5: 9999 Not Registered')
            ->assertSuccessful();
        $this->assertSame(0, StudentBill::withoutGlobalScope('school')->count());

        $this->artisan('fees:import-balances', ['file' => $path, '--year' => 2026, '--school' => 'kitungwa'])
            ->expectsOutputToContain('Imported 3 students')
            ->assertSuccessful();
        $this->assertSame(2, StudentBill::withoutGlobalScope('school')->count());
        $this->assertEqualsWithDelta(378000, FeeAccount::summary($this->student('0001'))['totals']['balance'], 0.01);

        @unlink($path);
    }
}
