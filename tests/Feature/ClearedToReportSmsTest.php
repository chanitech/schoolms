<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Bill;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SmsLog;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\ClearedToReportSms;
use App\Services\FirstTermClearance;
use App\Services\ParentSms;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Once a week the registrar (or whichever roles the school ticks) gets one
 * SMS with how many students were cleared to report since the last one.
 */
class ClearedToReportSmsTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private SchoolClass $form2;
    private Bill $term1;
    private User $registrar;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config(['services.beem.api_key' => 'test-key', 'services.beem.secret_key' => 'test-secret', 'services.beem.sender_id' => 'KASS']);
        Http::fake(['apisms.beem.africa/*' => Http::response(['successful' => true, 'request_id' => 77, 'code' => 100, 'message' => 'Message Submitted Successfully'])]);
        Carbon::setTestNow('2027-01-05 09:00:00');

        $this->school = School::create(['name' => 'Kitungwa Adventist Secondary School', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);
        AcademicSession::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => '2026', 'start_date' => '2026-01-05', 'end_date' => '2026-12-04', 'is_current' => false]);
        $y2027 = AcademicSession::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => '2027', 'start_date' => '2027-01-11', 'end_date' => '2027-12-03', 'is_current' => true]);
        $this->form2 = SchoolClass::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Form 2 A', 'level' => '2', 'section' => 'A', 'capacity' => 60]);
        $this->term1 = Bill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'title' => 'School Fees Term 1', 'amount' => 900000, 'class_id' => $this->form2->id,
            'academic_session_id' => $y2027->id, 'due_date' => '2027-01-11', 'term' => 1,
        ]);

        // Four students with the first-term fees; none has paid yet.
        foreach (['0001' => 'Asha', '0002' => 'Juma', '0003' => 'Neema', '0004' => 'Baraka'] as $adm => $first) {
            $this->student($adm, $first);
        }

        Role::findOrCreate('Registrar', 'web');
        Role::findOrCreate('Teacher', 'web');
        $this->registrar = User::factory()->create(['school_id' => $this->school->id, 'name' => 'Rehema Registrar', 'phone' => '0713000001']);
        $this->registrar->assignRole('Registrar');
        User::factory()->create(['school_id' => $this->school->id, 'phone' => '0713000002'])->assignRole('Teacher');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function student(string $adm, string $first): Student
    {
        $guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => '07541234'.substr($adm, -2), 'first_name' => 'Mama', 'last_name' => $first]);
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => $adm, 'class_id' => $this->form2->id,
            'first_name' => $first, 'middle_name' => null, 'last_name' => 'Mushi',
            'academic_session_id' => null, 'guardian_id' => $guardian->id, 'phone' => null, 'status' => 'active',
        ]);
        StudentBill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'student_id' => $student->id, 'bill_id' => $this->term1->id,
            'total_amount' => 900000, 'amount_paid' => 0, 'balance' => 900000, 'status' => 'unpaid', 'due_date' => '2027-01-11',
        ]);

        return $student;
    }

    /** The student pays the first term: FirstTermClearance marks them cleared now. */
    private function pays(string $adm): void
    {
        $student = Student::withoutGlobalScope('school')->where('admission_no', $adm)->sole();
        StudentBill::withoutGlobalScope('school')->where('student_id', $student->id)->update(['amount_paid' => 900000, 'balance' => 0, 'status' => 'paid']);
        $this->assertSame('cleared', FirstTermClearance::check($student));
    }

    private function settings(array $settings): void
    {
        $this->school->update(['sms_settings' => $settings]);
        $this->school = $this->school->fresh();
    }

    /** @return array<int, array{to:string, message:string}> */
    private function texts(): array
    {
        return Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send'))
            ->map(fn ($pair) => ['to' => collect($pair[0]['recipients'])->pluck('dest_addr')->implode(','), 'message' => $pair[0]['message']])
            ->values()->all();
    }

    public function test_the_registrar_gets_one_sms_a_week_with_the_students_cleared_since_the_last(): void
    {
        // Fridays from 16:00. Today is Tuesday 5 January.
        $this->settings(['cleared_staff' => true, 'cleared_roles' => ['Registrar'], 'cleared_day' => 5, 'cleared_hour' => 16]);
        $this->pays('0001');
        Carbon::setTestNow('2027-01-05 11:00:00');
        $this->pays('0002');

        // Before Friday 16:00 nothing goes.
        $this->assertSame('2027-01-08 16:00', ClearedToReportSms::sendAt($this->school)->format('Y-m-d H:i'));
        $this->assertNull(ClearedToReportSms::sendIfDue($this->school));

        // After Friday 16:00 the next page anybody opens sends it, after the page has gone out.
        Carbon::setTestNow('2027-01-08 16:20:00');
        $this->actingAs($this->registrar);
        app()->instance('currentSchool', $this->school);
        $this->get(route('dashboard'));

        $this->assertSame([[
            'to' => '255713000001',
            'message' => 'Wanafunzi 2 wamekidhi kuripoti 2027 tangu 04/01 00:00. Jumla: 2 kati ya 4. Orodha: ShulePRO > Cleared to report.',
        ]], $this->texts());
        $this->assertSame('cleared_staff', SmsLog::withoutGlobalScope('school')->sole()->category);

        // Later pages that week send nothing more.
        Carbon::setTestNow('2027-01-09 10:00:00');
        $this->pays('0003');
        $this->get(route('dashboard'));
        $this->assertCount(1, $this->texts());

        // The next Friday: only who was cleared since the last SMS.
        Carbon::setTestNow('2027-01-15 16:05:00');
        $this->assertSame(['sent' => 1, 'new' => 1], ClearedToReportSms::sendIfDue($this->school));
        $this->assertSame('Wanafunzi 1 wamekidhi kuripoti 2027 tangu 08/01 16:20. Jumla: 3 kati ya 4. Orodha: ShulePRO > Cleared to report.', $this->texts()[1]['message']);

        // A week nobody was cleared sends nothing.
        Carbon::setTestNow('2027-01-22 17:00:00');
        $this->assertSame(['sent' => 0, 'new' => 0], ClearedToReportSms::sendIfDue($this->school));
        $this->assertCount(2, $this->texts());
    }

    public function test_nothing_goes_while_switched_off_or_with_no_role_ticked(): void
    {
        $this->pays('0001');
        Carbon::setTestNow('2027-01-05 19:00:00');

        $this->settings(['cleared_staff' => false, 'cleared_roles' => ['Registrar']]);
        $this->assertNull(ClearedToReportSms::sendIfDue($this->school));

        $this->settings(['cleared_staff' => true, 'cleared_roles' => []]);
        $this->assertSame(['sent' => 0, 'new' => 0], ClearedToReportSms::sendIfDue($this->school));
        $this->assertSame([], $this->texts());

        $this->artisan('sms:cleared-to-report')->assertSuccessful();
        $this->artisan('schedule:list')->expectsOutputToContain('php artisan sms:cleared-to-report')->assertSuccessful();
    }

    public function test_big_numbers_fit_in_one_sms_in_both_languages(): void
    {
        foreach (['sw', 'en'] as $language) {
            $message = ClearedToReportSms::message(['new' => 1234, 'year' => 2027, 'since' => now(), 'cleared' => 12345, 'total' => 23456], $language);
            $this->assertLessThanOrEqual(ParentSms::SMS_LENGTH, mb_strlen($message), $message);
            $this->assertStringContainsString('12,345', $message);
        }
    }

    public function test_the_settings_page_switches_it_on_with_the_registrar_the_day_and_the_hour(): void
    {
        $admin = User::factory()->create(['school_id' => $this->school->id]);
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $admin->givePermissionTo(Permission::findOrCreate('send sms', 'web'));
        $this->actingAs($admin);
        app()->instance('currentSchool', $this->school);

        $this->get(route('sms.automatic'))->assertOk()
            ->assertSee('Students cleared to report → staff (once a week)', false)
            ->assertSee('Wanafunzi 87 wamekidhi kuripoti 2027');

        $this->post(route('sms.automatic.save'), [
            'cleared_staff' => '1', 'cleared_roles' => ['Registrar'], 'cleared_day' => 5, 'cleared_hour' => 16, 'language' => 'sw', 'reminder_days' => 3,
        ])->assertRedirect(route('sms.automatic'));

        $settings = ParentSms::settings($this->school->fresh());
        $this->assertTrue($settings['cleared_staff']);
        $this->assertSame(['Registrar'], $settings['cleared_roles']);
        $this->assertSame([5, 16], [$settings['cleared_day'], $settings['cleared_hour']]);

        app()->instance('currentSchool', $this->school->fresh());
        $this->get(route('sms.automatic'))->assertSee('Told: Rehema Registrar (0713 000 001).');
    }

    public function test_parents_of_students_cleared_before_it_was_switched_on_are_texted_too(): void
    {
        $admin = User::factory()->create(['school_id' => $this->school->id]);
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $admin->givePermissionTo(Permission::findOrCreate('send sms', 'web'));
        $this->actingAs($admin);
        app()->instance('currentSchool', $this->school);

        $this->get(route('sms.automatic'))->assertOk()
            ->assertSee('Student cleared to report → parent (once a year)', false)
            ->assertSee('Mpendwa mzazi, ada ya muhula wa kwanza 2027 ya Juma Hassan imekamilika. Anakaribishwa kuripoti Form II A. Asante sana.')
            ->assertSee('No parent is waiting for this SMS.');

        // Cleared a week before the SMS is switched on.
        $this->pays('0001');
        $this->travel(7)->days();
        app()->instance('currentSchool', $this->school->fresh());
        $this->get(route('sms.automatic'))->assertSee('Switching this on texts 1 parent of students already cleared (about 1 SMS)');

        $this->post(route('sms.automatic.save'), ['cleared_parent' => '1', 'language' => 'sw', 'reminder_days' => 3])->assertRedirect(route('sms.automatic'));
        $this->assertTrue(ParentSms::settings($this->school->fresh())['cleared_parent']);

        // The look after that page has texted the parent.
        $texts = $this->texts();
        $this->assertCount(1, $texts);
        $this->assertSame('255754123401', $texts[0]['to']);
        $this->assertSame('Mpendwa mzazi, ada ya muhula wa kwanza 2027 ya Asha Mushi imekamilika. Anakaribishwa kuripoti Form 2 A. Asante sana. Kitungwa Adventist Secondary School', $texts[0]['message']);
        app()->instance('currentSchool', $this->school->fresh());
        $this->get(route('sms.automatic'))->assertSee('No parent is waiting for this SMS.');

        // Once only.
        $this->travel(11)->minutes();
        $this->assertSame(0, ParentSms::tellClearedIfDue($this->school->fresh()));
        $this->assertCount(1, $this->texts());
    }

    public function test_students_shown_cleared_but_never_marked_are_marked_after_a_page_and_their_parents_texted(): void
    {
        $admin = User::factory()->create(['school_id' => $this->school->id]);
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $admin->givePermissionTo(Permission::findOrCreate('send sms', 'web'));
        $this->settings(['cleared_parent' => true, 'language' => 'sw', 'signature' => 'Kitungwa Sec']);

        // Paid with nothing marking it (as before the clearance check existed, with no cron for the nightly check).
        $student = Student::withoutGlobalScope('school')->where('admission_no', '0001')->sole();
        StudentBill::withoutGlobalScope('school')->where('student_id', $student->id)->update(['amount_paid' => 900000, 'balance' => 0, 'status' => 'paid']);
        $this->assertTrue(FirstTermClearance::status($student)['cleared']);      // the clearance page shows it
        $this->assertNull($student->fresh()->cleared_for_year);                  // but it is not marked
        $this->assertSame(0, ParentSms::clearedWaiting($this->school));

        // The first page opened marks it and texts the parent at once.
        $this->actingAs($admin);
        app()->instance('currentSchool', $this->school);
        $this->get(route('sms.automatic'))->assertOk();
        $this->assertSame(2027, (int) $student->fresh()->cleared_for_year);
        $this->assertSame(0, ParentSms::clearedWaiting($this->school));
        $texts = $this->texts();
        $this->assertCount(1, $texts);
        $this->assertSame('255754123401', $texts[0]['to']);
        $this->assertSame('Mpendwa mzazi, ada ya muhula wa kwanza 2027 ya Asha Mushi imekamilika. Anakaribishwa kuripoti Form 2 A. Asante sana. Kitungwa Sec', $texts[0]['message']);
    }

    public function test_over_ssh_the_command_says_where_things_stand_and_texts_every_parent_waiting(): void
    {
        $this->settings(['cleared_parent' => true, 'language' => 'sw', 'signature' => 'Kitungwa Sec']);
        foreach (['0001', '0002'] as $adm) {
            $this->pays($adm);   // marked cleared, with no page after it to text the parents
        }
        $this->assertSame(2, ParentSms::clearedWaiting($this->school));

        $this->artisan('sms:cleared-parents', ['--check' => true])->assertSuccessful()
            ->expectsOutputToContain("Parents' SMS switched on: yes")
            ->expectsOutputToContain('SMS set up on this server: yes')
            ->expectsOutputToContain('Students marked cleared: 2, parents told: 0, waiting: 2 (no valid phone: 0).');
        $this->assertSame([], $this->texts());

        $this->artisan('sms:cleared-parents')->assertSuccessful()
            ->expectsOutputToContain('Done: 2 sent, 0 not sent, 0 skipped');
        $this->assertSame(['255754123401', '255754123402'], collect($this->texts())->pluck('to')->all());
        $this->assertSame(0, ParentSms::clearedWaiting($this->school));

        // Switched off: the command says so and sends nothing.
        $this->pays('0003');
        $this->settings(['cleared_parent' => false]);
        $this->artisan('sms:cleared-parents')->assertSuccessful()
            ->expectsOutputToContain("Parents' SMS switched on: NO")
            ->expectsOutputToContain('Nothing sent: see NO above.');
        $this->assertCount(2, $this->texts());
    }

    public function test_the_settings_page_shows_what_was_sent_and_why_an_sms_was_not(): void
    {
        $admin = User::factory()->create(['school_id' => $this->school->id]);
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $admin->givePermissionTo(Permission::findOrCreate('send sms', 'web'));
        SmsLog::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'batch_id' => 'b', 'category' => 'cleared_parent', 'dedupe_key' => 'cleared:1:2027',
            'recipient_phone' => '255754123401', 'message' => 'x', 'status' => 'failed', 'error_message' => 'Beem 111: Invalid Sender Id',
        ]);

        $this->actingAs($admin);
        app()->instance('currentSchool', $this->school);
        $this->get(route('sms.automatic'))->assertOk()
            ->assertSee('Students marked cleared for 2027: 0')
            ->assertSee('not sent: 1')
            ->assertSee('Beem 111: Invalid Sender Id');
    }

    public function test_the_update_marks_not_told_the_students_whose_parent_got_no_sms_saying_so(): void
    {
        foreach (['0001', '0002', '0003', '0004'] as $adm) {
            $this->pays($adm);
        }
        $students = Student::withoutGlobalScope('school')->orderBy('admission_no')->get()->keyBy('admission_no');
        Student::withoutGlobalScope('school')->update(['cleared_told_for_year' => 2027]);   // what the update that added the SMS did
        $sms = fn (string $key, string $message) => SmsLog::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'batch_id' => 'b', 'category' => explode(':', $key)[0], 'dedupe_key' => $key,
            'recipient_phone' => '255754123400', 'message' => $message, 'status' => 'sent',
        ]);
        $payment = fn (Student $student) => Payment::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'student_id' => $student->id, 'class_id' => $student->class_id, 'amount' => 900000,
            'payment_method' => 'NMB Bank', 'bank' => 'nmb', 'reference' => 'NMB-'.$student->id, 'payment_date' => now(), 'status' => 'verified',
            'source' => 'website', 'applied' => true,
        ]);

        // 0001: the receipt said the student may report. 0002: a plain receipt. 0003: the admission SMS. 0004: nothing.
        $sms('receipt:'.$payment($students['0001'])->id, 'Tumepokea TZS 900,000 kwa Asha Mushi. Ada ya muhula wa kwanza 2027 imekamilika; anaruhusiwa kuripoti Form 2 A. Risiti #00001.');
        $sms('receipt:'.$payment($students['0002'])->id, 'Tumepokea TZS 900,000 ya ada kwa Juma Mushi. Salio: TZS 0. Risiti #00002.');
        $sms('admitted:'.$students['0003']->id, 'Mzazi, Neema Mushi amepokelewa rasmi Form 1.');

        $this->assertSame(2, ParentSms::untellStudentsNotTexted());
        $told = Student::withoutGlobalScope('school')->orderBy('admission_no')->pluck('cleared_told_for_year', 'admission_no')->map(fn ($y) => $y ? (int) $y : null)->all();
        $this->assertSame(['0001' => 2027, '0002' => null, '0003' => 2027, '0004' => null], $told);

        // Both are texted, a few at a time.
        $this->settings(['cleared_parent' => true, 'language' => 'sw', 'signature' => 'Kitungwa Sec']);
        $this->travel(11)->minutes();
        $this->assertSame(2, ParentSms::tellClearedIfDue($this->school));
        $this->assertSame(['255754123402', '255754123404'], collect($this->texts())->pluck('to')->all());
    }
}
