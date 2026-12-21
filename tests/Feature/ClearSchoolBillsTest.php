<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Services\FeeAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * fees:clear-bills removes one school's test bills and staff payments before
 * the real balances are imported, and nothing else.
 */
class ClearSchoolBillsTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private School $other;
    private Student $student;
    private Student $otherStudent;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        $this->other = School::create(['name' => 'Other School', 'slug' => 'other', 'subscription_status' => 'active', 'plan' => 'pro']);
        $this->student = $this->makeStudent($this->school, '0001');
        $this->otherStudent = $this->makeStudent($this->other, 'X001');
    }

    private function makeStudent(School $school, string $no): Student
    {
        $class = SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $school->id, 'name' => 'Form 1', 'level' => '1', 'section' => 'A', 'capacity' => 60,
        ]);

        return Student::factory()->create([
            'school_id' => $school->id, 'admission_no' => $no, 'class_id' => $class->id,
            'academic_session_id' => null, 'guardian_id' => null, 'phone' => null, 'status' => 'active',
        ]);
    }

    private function bill(Student $student, float $total, float $paid = 0): StudentBill
    {
        $bill = Bill::withoutGlobalScope('school')->create([
            'school_id' => $student->school_id, 'title' => 'Test fees', 'amount' => $total,
            'class_id' => $student->class_id, 'due_date' => '2026-03-01',
        ]);

        return StudentBill::withoutGlobalScope('school')->create([
            'school_id' => $student->school_id, 'student_id' => $student->id, 'bill_id' => $bill->id,
            'total_amount' => $total, 'amount_paid' => $paid, 'balance' => $total - $paid,
            'status' => $paid > 0 ? 'partial' : 'unpaid', 'due_date' => '2026-03-01',
        ]);
    }

    private function payment(Student $student, float $amount, array $extra = []): Payment
    {
        $payment = new Payment;
        $payment->forceFill(array_merge([
            'school_id' => $student->school_id, 'student_id' => $student->id, 'amount' => $amount,
            'reference' => 'REF-'.uniqid(), 'payment_date' => '2026-03-02', 'status' => 'verified',
        ], $extra))->save();

        return $payment;
    }

    private function rows(string $model, ?School $school = null): int
    {
        return $model::withoutGlobalScope('school')
            ->when($school, fn ($q) => $q->where('school_id', $school->id))->count();
    }

    public function test_the_school_is_required(): void
    {
        $this->artisan('fees:clear-bills')->assertFailed();
        $this->artisan('fees:clear-bills', ['--school' => 'nowhere'])->assertFailed();
    }

    public function test_a_dry_run_deletes_nothing(): void
    {
        $row = $this->bill($this->student, 500000, 200000);
        $this->payment($this->student, 200000, ['student_bill_id' => $row->id]);

        $this->artisan('fees:clear-bills', ['--school' => 'kitungwa', '--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertSame(1, $this->rows(Bill::class));
        $this->assertSame(1, $this->rows(StudentBill::class));
        $this->assertSame(1, $this->rows(Payment::class));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_answering_no_deletes_nothing(): void
    {
        $this->bill($this->student, 500000);

        $this->artisan('fees:clear-bills', ['--school' => 'kitungwa'])
            ->expectsConfirmation('Delete these rows? A backup is saved first.', 'no')
            ->assertSuccessful();

        $this->assertSame(1, $this->rows(StudentBill::class));
    }

    public function test_it_deletes_only_this_schools_bills_and_staff_payments(): void
    {
        $row = $this->bill($this->student, 500000, 200000);
        $this->payment($this->student, 200000, ['student_bill_id' => $row->id]);
        $otherRow = $this->bill($this->otherStudent, 300000, 100000);
        $this->payment($this->otherStudent, 100000, ['student_bill_id' => $otherRow->id]);

        $this->artisan('fees:clear-bills', ['--school' => 'kitungwa'])
            ->expectsConfirmation('Delete these rows? A backup is saved first.', 'yes')
            ->assertSuccessful();

        $this->assertSame(0, $this->rows(Bill::class, $this->school));
        $this->assertSame(0, $this->rows(StudentBill::class, $this->school));
        $this->assertSame(0, $this->rows(Payment::class, $this->school));
        $this->assertSame(1, $this->rows(Bill::class, $this->other));
        $this->assertSame(1, $this->rows(StudentBill::class, $this->other));
        $this->assertSame(1, $this->rows(Payment::class, $this->other));
    }

    public function test_rows_saved_without_a_school_id_are_found_through_the_student_and_class(): void
    {
        $row = $this->bill($this->student, 500000);
        Bill::withoutGlobalScope('school')->whereKey($row->bill_id)->update(['school_id' => null]);
        $row->forceFill(['school_id' => null])->save();
        $this->payment($this->student, 50000, ['school_id' => null, 'student_bill_id' => $row->id]);

        $this->artisan('fees:clear-bills', ['--school' => 'kitungwa', '--force' => true])->assertSuccessful();

        $this->assertSame(0, $this->rows(Bill::class));
        $this->assertSame(0, $this->rows(StudentBill::class));
        $this->assertSame(0, $this->rows(Payment::class));
    }

    public function test_balances_brought_forward_are_kept_unless_asked(): void
    {
        FeeAccount::setBroughtForward($this->student, 2026, 378000);
        $this->bill($this->student, 500000);

        $this->artisan('fees:clear-bills', ['--school' => 'kitungwa', '--force' => true])
            ->expectsOutputToContain('1 balance(s) brought forward')
            ->assertSuccessful();
        $this->assertSame(2026, StudentBill::withoutGlobalScope('school')->sole()->carried_from_year);

        $this->artisan('fees:clear-bills', ['--school' => 'kitungwa', '--force' => true, '--with-brought-forward' => true])
            ->assertSuccessful();
        $this->assertSame(0, $this->rows(StudentBill::class));
    }

    public function test_website_payments_are_kept_and_a_verified_one_goes_back_to_pending_whole(): void
    {
        $carried = FeeAccount::setBroughtForward($this->student, 2026, 100000);
        $this->bill($this->student, 500000);
        $pending = $this->payment($this->student, 70000, ['source' => FeeAccount::SOURCE_WEBSITE, 'status' => 'pending', 'applied' => false]);
        $verified = $this->payment($this->student, 300000, ['source' => FeeAccount::SOURCE_WEBSITE, 'status' => 'pending', 'applied' => false, 'note' => 'NMB']);
        $parts = FeeAccount::applyWebsitePayment($verified, null);
        $this->assertCount(2, $parts); // 100,000 on the 2026 balance, 200,000 on the test bill
        $this->assertSame(100000.0, (float) $carried->fresh()->amount_paid);

        $this->artisan('fees:clear-bills', ['--school' => 'kitungwa', '--force' => true])
            ->expectsOutputToContain('2 website payment(s) by parents (1 go back to pending')
            ->assertSuccessful();

        $left = Payment::withoutGlobalScope('school')->orderBy('id')->get();
        $this->assertSame([$pending->id, $verified->id], $left->pluck('id')->all());
        $back = $left->last();
        $this->assertSame(300000.0, (float) $back->amount);
        $this->assertSame('pending', $back->status);
        $this->assertFalse((bool) $back->applied);
        $this->assertNull($back->student_bill_id);
        $this->assertSame('NMB', $back->note);
        $this->assertSame('pending', $pending->fresh()->status);

        // The 2026 balance no longer counts the payment, which an accountant verifies again.
        $carried->refresh();
        $this->assertSame(0.0, (float) $carried->amount_paid);
        $this->assertSame(100000.0, (float) $carried->balance);
    }

    public function test_a_backup_of_every_row_is_saved_first(): void
    {
        $row = $this->bill($this->student, 500000, 200000);
        $this->payment($this->student, 200000, ['student_bill_id' => $row->id]);

        $this->artisan('fees:clear-bills', ['--school' => 'kitungwa', '--force' => true])
            ->expectsOutputToContain('Backup:')
            ->assertSuccessful();

        $files = Storage::disk('local')->files('backups');
        $this->assertCount(1, $files);
        $this->assertStringStartsWith('backups/bills-kitungwa-', $files[0]);
        $backup = json_decode(Storage::disk('local')->get($files[0]), true);
        $this->assertSame('kitungwa', $backup['school']['slug']);
        $this->assertCount(1, $backup['bills']);
        $this->assertCount(1, $backup['student_bills']);
        $this->assertCount(1, $backup['payments']);
        $this->assertSame(500000.0, (float) $backup['student_bills'][0]['total_amount']);
    }
}
