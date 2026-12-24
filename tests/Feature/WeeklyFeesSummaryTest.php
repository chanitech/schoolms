<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Bill;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\FeeAccount;
use App\Services\ParentSms;
use App\Services\WeeklyFeesSummary;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Every Monday the treasurer and the accountants get one SMS with the
 * year's fees for all students; an accountant with a fees bank sees their
 * own bank's waiting payments.
 */
class WeeklyFeesSummaryTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private SchoolClass $form2;
    private AcademicSession $y2027;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config([
            'services.beem.api_key' => 'test-key',
            'services.beem.secret_key' => 'test-secret',
            'services.beem.sender_id' => 'INFO',
        ]);
        Http::fake(['apisms.beem.africa/*' => Http::response(['successful' => true, 'request_id' => 77, 'code' => 100, 'message' => 'Message Submitted Successfully'])]);
        Carbon::setTestNow('2026-12-28 07:30:00');

        $this->school = School::create(['name' => 'Kitungwa Adventist Secondary School', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);
        AcademicSession::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => '2026', 'start_date' => '2026-01-05', 'end_date' => '2026-12-04', 'is_current' => true]);
        $this->y2027 = AcademicSession::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => '2027', 'start_date' => '2027-01-11', 'end_date' => '2027-12-03', 'is_current' => false]);
        $this->form2 = SchoolClass::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Form 2', 'level' => '2', 'section' => 'A', 'capacity' => 60]);

        // Asha owes part of the first term and a debt from 2026.
        $asha = $this->student('0001', 'Asha', 'active');
        $this->give($asha, $this->classBill('School Fees Term 1', 1380000), 1380000, 500000);
        $this->give($asha, null, 200000, 0, ['carried_from_year' => 2026, 'notes' => 'Balance brought forward from 2026']);
        // Juma paid the first term and has a credit from 2026.
        $juma = $this->student('0002', 'Juma', 'active');
        $this->give($juma, $this->classBill('School Fees Term 1', 1380000), 1380000, 1380000);
        $this->give($juma, null, -50000, 0, ['carried_from_year' => 2026, 'notes' => 'Credit brought forward from 2026']);
        // A Form One registration with its fee and the school bus.
        $neema = $this->student(null, 'Neema', Student::STATUS_REGISTERED);
        $this->give($neema, $this->classBill('Form One fees Term 1', 1665000), 1665000, 0);
        $this->give($neema, null, 119000, 0, ['category' => 'bus', 'details' => ['year' => 2027, 'route' => 'dar']]);
        // A student who left school is not counted.
        $this->give($this->student('0003', 'Baraka', 'graduated'), null, 999000, 0, ['carried_from_year' => 2026]);

        // Website payments: two waiting (NMB and CRDB), one already verified.
        $this->websitePayment($asha, 'nmb', 300000);
        $this->websitePayment($juma, 'crdb', 100000);
        $this->websitePayment($juma, 'crdb', 400000, ['applied' => true, 'status' => 'verified']);

        Role::findOrCreate('treasurer', 'web');
        Role::findOrCreate('accountant', 'web');
        Role::findOrCreate('Teacher', 'web');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function student(?string $adm, string $first, string $status): Student
    {
        static $phone = 0;
        $guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => '075412345'.(++$phone), 'first_name' => 'Mama', 'last_name' => 'Mushi']);

        return Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => $adm, 'class_id' => $adm ? $this->form2->id : null,
            'first_name' => $first, 'middle_name' => null, 'last_name' => 'Mushi',
            'academic_session_id' => null, 'guardian_id' => $guardian->id, 'phone' => null, 'status' => $status,
        ]);
    }

    private function classBill(string $title, float $amount): Bill
    {
        return Bill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'title' => $title, 'amount' => $amount, 'class_id' => $this->form2->id,
            'academic_session_id' => $this->y2027->id, 'due_date' => '2027-01-11',
        ]);
    }

    private function give(Student $student, ?Bill $bill, float $amount, float $paid, array $extra = []): StudentBill
    {
        return StudentBill::withoutGlobalScope('school')->create($extra + [
            'school_id' => $this->school->id, 'student_id' => $student->id, 'bill_id' => $bill?->id,
            'total_amount' => $amount, 'amount_paid' => $paid, 'balance' => $amount - $paid,
            'status' => $paid >= $amount ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'), 'due_date' => $bill?->due_date,
        ]);
    }

    private function websitePayment(Student $student, string $bank, float $amount, array $extra = []): Payment
    {
        static $n = 0;

        return Payment::withoutGlobalScope('school')->create($extra + [
            'school_id' => $this->school->id, 'student_id' => $student->id, 'student_bill_id' => null,
            'class_id' => $student->class_id, 'amount' => $amount, 'payment_method' => strtoupper($bank).' Bank', 'bank' => $bank,
            'reference' => strtoupper($bank).'-'.(++$n), 'payment_date' => now(), 'status' => 'pending',
            'source' => FeeAccount::SOURCE_WEBSITE, 'applied' => false,
        ]);
    }

    private function staff(string $role, ?string $phone, ?string $bank = null): User
    {
        $user = User::factory()->create(['school_id' => $this->school->id, 'fee_bank' => $bank, 'phone' => $phone]);
        $user->assignRole($role);

        return $user;
    }

    /** @return array<string, string> phone => message */
    private function texts(): array
    {
        return Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send'))
            ->mapWithKeys(fn ($pair) => [collect($pair[0]['recipients'])->pluck('dest_addr')->implode(',') => $pair[0]['message']])
            ->all();
    }

    public function test_the_figures_count_the_years_bills_for_every_student(): void
    {
        $figures = WeeklyFeesSummary::figures($this->school);

        $this->assertSame(2027, $figures['year']);
        $this->assertSame(3, $figures['students']);   // Asha, Juma and the Form One registration
        $this->assertEquals(1380000 + 1380000 + 1665000 + 119000, $figures['billed']);
        $this->assertEquals(500000 + 1380000, $figures['paid']);
        $this->assertEquals(880000 + 1665000 + 119000, $figures['balance']);
        $this->assertEquals(200000 - 50000, $figures['earlier']);
        $this->assertEquals(['count' => 2, 'amount' => 400000.0], $figures['waiting']);
        $this->assertEquals(['count' => 1, 'amount' => 300000.0], $figures['banks']['nmb']);
    }

    public function test_treasurer_and_accountants_get_one_sms_each_once_a_week(): void
    {
        $this->staff('treasurer', '0713000001');
        $this->staff('accountant', '0713000002', 'nmb');
        $this->staff('accountant', null, 'crdb');          // no phone: not told
        $this->staff('Teacher', '0713000003');            // not in the roles
        $this->school->update(['sms_settings' => ['weekly_summary' => true]]);

        $this->artisan('sms:weekly-summary')->assertSuccessful();

        $texts = $this->texts();
        $this->assertEquals(['255713000001', '255713000002'], array_keys($texts));
        $this->assertSame('Ada 2027 hadi 28/12 (TZS): wanafunzi 3, bili 4,544,000, imelipwa 1,880,000, salio 2,664,000; madeni ya nyuma 150,000. Yanasubiri uhakiki: 2 (400,000).', $texts['255713000001']);
        $this->assertStringEndsWith('Yanasubiri uhakiki NMB: 1 (300,000).', $texts['255713000002']);
        foreach ($texts as $message) {
            $this->assertLessThanOrEqual(ParentSms::SMS_LENGTH, mb_strlen($message));
        }

        // Running again the same week texts nobody twice.
        $this->artisan('sms:weekly-summary')->assertSuccessful();
        $this->assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send')));
    }

    public function test_nothing_is_sent_while_it_is_switched_off(): void
    {
        $this->staff('treasurer', '0713000001');

        $this->artisan('sms:weekly-summary')->expectsOutput('No school has the weekly summary switched on.')->assertSuccessful();
        $this->assertSame([], $this->texts());
    }

    public function test_big_figures_still_fit_in_one_sms_and_a_cron_would_check_every_hour(): void
    {
        $figures = ['year' => 2027, 'students' => 1450, 'billed' => 4567890000, 'paid' => 1234560000, 'balance' => 3333330000,
            'earlier' => 123456000, 'waiting' => ['count' => 125, 'amount' => 98765000], 'banks' => ['crdb' => ['count' => 77, 'amount' => 45678000]]];

        foreach (['sw', 'en'] as $language) {
            foreach ([null, 'crdb', 'nbc'] as $bank) {
                $message = WeeklyFeesSummary::message($figures, $language, $bank);
                $this->assertLessThanOrEqual(ParentSms::SMS_LENGTH, mb_strlen($message), $message);
                $this->assertStringContainsString('4,567,890,000', $message);
            }
        }

        $this->artisan('schedule:list')->expectsOutputToContain('0  * * * *  php artisan sms:weekly-summary')->assertSuccessful();
    }

    public function test_the_settings_page_switches_it_on_with_the_roles_and_shows_todays_figures(): void
    {
        $admin = $this->staff('treasurer', '0713000001');
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $admin->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('send sms', 'web'));
        $this->actingAs($admin);
        app()->instance('currentSchool', $this->school);

        $this->get(route('sms.automatic'))->assertOk()
            ->assertSee('Weekly fees summary')
            ->assertSee('bili 4,544,000', false);

        $this->post(route('sms.automatic.save'), [
            'weekly_summary' => '1', 'summary_roles' => ['treasurer'], 'language' => 'sw', 'reminder_days' => 3,
        ])->assertRedirect(route('sms.automatic'));

        $settings = ParentSms::settings($this->school->fresh());
        $this->assertTrue($settings['weekly_summary']);
        $this->assertSame(['treasurer'], $settings['summary_roles']);

        app()->instance('currentSchool', $this->school->fresh());
        $this->get(route('sms.automatic'))->assertSee('Told every week (1 SMS a week)');

        // The day and hour are saved too.
        $this->post(route('sms.automatic.save'), [
            'weekly_summary' => '1', 'summary_roles' => ['treasurer'], 'summary_day' => 5, 'summary_hour' => 16, 'language' => 'sw', 'reminder_days' => 3,
        ])->assertRedirect(route('sms.automatic'));
        $settings = ParentSms::settings($this->school->fresh());
        $this->assertSame([5, 16], [$settings['summary_day'], $settings['summary_hour']]);
        $this->post(route('sms.automatic.save'), ['summary_day' => 9, 'language' => 'sw', 'reminder_days' => 3])->assertSessionHasErrors('summary_day');
    }

    public function test_it_goes_out_with_the_first_page_opened_after_the_time_chosen_without_a_cron(): void
    {
        $treasurer = $this->staff('treasurer', '0713000001');
        $this->staff('accountant', '0713000002', 'nmb');
        $this->school->update(['sms_settings' => ['weekly_summary' => true, 'summary_day' => 1, 'summary_hour' => 8]]);
        $school = $this->school->fresh();

        // Monday 07:30: not yet (08:00 was chosen).
        $this->assertNull(WeeklyFeesSummary::sendIfDue($school));
        $this->assertSame([], $this->texts());

        // Monday 08:05: the next page anybody opens sends it, after the page has gone out.
        Carbon::setTestNow('2026-12-28 08:05:00');
        $this->actingAs($treasurer);
        app()->instance('currentSchool', $school);
        $this->get(route('dashboard'));
        $this->assertCount(2, $this->texts());

        // Later pages that week send nothing more.
        Carbon::setTestNow('2026-12-31 12:00:00');
        $this->assertNull(WeeklyFeesSummary::sendIfDue($school));
        $this->get(route('dashboard'));
        $this->assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send')));

        // The next Monday nothing has changed: nobody is texted.
        Carbon::setTestNow('2027-01-04 09:00:00');
        $this->assertSame(['sent' => 0, 'people' => 2, 'unchanged' => 2], WeeklyFeesSummary::sendIfDue($school));
        $this->assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send')));

        // A payment comes in during the week: the next Monday both are told, with the new figures.
        $this->websitePayment(Student::withoutGlobalScope('school')->where('admission_no', '0001')->sole(), 'nmb', 250000);
        Carbon::setTestNow('2027-01-11 09:00:00');
        $this->assertSame(['sent' => 2, 'people' => 2, 'unchanged' => 0], WeeklyFeesSummary::sendIfDue($school));
        $texts = $this->texts();
        $this->assertStringContainsString('Ada 2027 hadi 11/01', $texts['255713000001']);
        $this->assertStringContainsString('3 (650,000)', $texts['255713000001']);
        $this->assertStringContainsString('NMB: 2 (550,000)', $texts['255713000002']);

        // Only the person whose figures changed: a CRDB payment changes the treasurer's total, not the NMB accountant's.
        $this->websitePayment(Student::withoutGlobalScope('school')->where('admission_no', '0001')->sole(), 'crdb', 10000);
        Carbon::setTestNow('2027-01-18 09:00:00');
        $this->assertSame(['sent' => 1, 'people' => 2, 'unchanged' => 1], WeeklyFeesSummary::sendIfDue($school));
    }

    public function test_a_later_day_waits_for_that_day_and_nothing_goes_while_switched_off(): void
    {
        $this->staff('treasurer', '0713000001');
        $this->school->update(['sms_settings' => ['weekly_summary' => true, 'summary_day' => 5, 'summary_hour' => 16]]);

        $this->assertSame('2027-01-01 16:00', WeeklyFeesSummary::sendAt($this->school->fresh())->format('Y-m-d H:i'));
        $this->assertNull(WeeklyFeesSummary::sendIfDue($this->school->fresh()));                           // Monday
        $this->assertNotNull(WeeklyFeesSummary::sendIfDue($this->school->fresh(), Carbon::parse('2027-01-01 16:10')));

        $this->school->update(['sms_settings' => ['weekly_summary' => false]]);
        $this->assertNull(WeeklyFeesSummary::sendIfDue($this->school->fresh(), Carbon::parse('2027-01-08 09:00')));
        $this->assertCount(1, $this->texts());
    }

    public function test_send_now_texts_the_roles_saved_once_a_week(): void
    {
        $admin = $this->staff('treasurer', '0713000001');
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $admin->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('send sms', 'web'));
        $this->staff('accountant', '0713000002', 'crdb');
        $this->actingAs($admin);
        app()->instance('currentSchool', $this->school);   // the summary is still switched off: Send now works anyway

        $this->post(route('sms.automatic.summary'))->assertRedirect(route('sms.automatic'))
            ->assertSessionHas('success', 'Weekly summary sent to 2 of 2 staff.');
        $this->assertStringEndsWith('Yanasubiri uhakiki CRDB: 1 (100,000).', $this->texts()['255713000002']);

        $this->post(route('sms.automatic.summary'))
            ->assertSessionHas('error', 'This week\'s summary has already been sent to everyone in the roles saved.');
        $this->assertCount(2, $this->texts());

        $teacher = $this->staff('Teacher', '0713000009');
        $this->actingAs($teacher)->post(route('sms.automatic.summary'))->assertForbidden();
    }
}
