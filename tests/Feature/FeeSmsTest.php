<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SmsLog;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\FeeAccount;
use App\Services\ParentSms;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Fee SMS for continuing students: the parent hears when a website payment
 * is not accepted, the bank's accountant hears of a new website payment, and
 * the school can text each parent the whole balance once the year's bills
 * are made.
 */
class FeeSmsTest extends TestCase
{
    use RefreshDatabase;

    private string $apiKey = 'test-public-key';
    private School $school;
    private SchoolClass $class;
    private Student $student;
    private StudentBill $bill;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config([
            'services.public_api.key' => $this->apiKey,
            'services.beem.api_key' => 'test-key',
            'services.beem.secret_key' => 'test-secret',
            'services.beem.sender_id' => 'INFO',
        ]);
        Http::fake(['apisms.beem.africa/*' => Http::response(['successful' => true, 'request_id' => 77, 'code' => 100, 'message' => 'Message Submitted Successfully'])]);

        $this->school = School::create(['name' => 'Kitungwa Adventist Secondary School', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);

        $this->class = SchoolClass::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Form 2', 'level' => '2', 'section' => 'A', 'capacity' => 60]);
        $this->student = $this->student('0001', 'Asha', 'Mussa', '0754123456');
        $this->bill = $this->bill($this->student, 1380000);

        $accountant = Role::findOrCreate('accountant', 'web');
        $treasurer = Role::findOrCreate('treasurer', 'web');
        foreach (['view payments', 'record payments', 'verify payments', 'flag payments'] as $name) {
            $permission = Permission::findOrCreate($name, 'web');
            $accountant->givePermissionTo($permission);
            $treasurer->givePermissionTo($permission);
        }
        $treasurer->givePermissionTo(Permission::findOrCreate('view finance dashboard', 'web'));
        $treasurer->givePermissionTo(Permission::findOrCreate('send sms', 'web'));
    }

    private function settings(array $settings): void
    {
        $this->school->update(['sms_settings' => $settings]);
        if (app()->bound('currentSchool')) {
            app()->instance('currentSchool', $this->school->fresh());
        }
    }

    private function student(string $adm, string $first, string $last, string $guardianPhone): Student
    {
        $guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => $guardianPhone, 'first_name' => 'Mama', 'last_name' => $last]);

        return Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => $adm, 'class_id' => $this->class->id,
            'first_name' => $first, 'middle_name' => null, 'last_name' => $last,
            'academic_session_id' => null, 'guardian_id' => $guardian->id, 'phone' => null, 'status' => 'active',
        ]);
    }

    private function bill(Student $student, float $amount, float $paid = 0): StudentBill
    {
        return StudentBill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'student_id' => $student->id, 'bill_id' => null,
            'total_amount' => $amount, 'amount_paid' => $paid, 'balance' => $amount - $paid,
            'status' => $paid >= $amount ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'), 'notes' => 'School Fees Term 1',
        ]);
    }

    private function user(string $role, ?string $bank = null, ?string $phone = null): User
    {
        $user = User::factory()->create(['school_id' => $this->school->id, 'fee_bank' => $bank, 'phone' => $phone]);
        $user->assignRole($role);

        return $user;
    }

    private function websitePayment(string $bank, string $reference, array $extra = []): Payment
    {
        return Payment::withoutGlobalScope('school')->create(array_merge([
            'school_id' => $this->school->id, 'student_id' => $this->student->id, 'student_bill_id' => null,
            'class_id' => $this->class->id, 'amount' => 500000, 'payment_method' => strtoupper($bank) . ' Bank', 'bank' => $bank,
            'reference' => $reference, 'payment_date' => now(), 'status' => 'pending',
            'source' => FeeAccount::SOURCE_WEBSITE, 'applied' => false, 'payer_phone' => '0754 123 456',
        ], $extra));
    }

    /** @return array<int, array{to:string, message:string, from:string}> */
    private function texts(): array
    {
        // Only the messages sent: the SMS pages also ask Beem for the credit left.
        return Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send'))->map(fn ($pair) => [
            'to' => collect($pair[0]['recipients'])->pluck('dest_addr')->implode(','),
            'message' => $pair[0]['message'],
            'from' => $pair[0]['source_addr'],
        ])->all();
    }

    public function test_the_parent_is_told_when_a_website_payment_is_not_accepted(): void
    {
        $this->settings(['not_accepted' => true, 'signature' => 'Kitungwa Sec']);
        $payment = $this->websitePayment('nmb', 'NMB7781234');

        $this->actingAs($this->user('accountant', 'nmb', '0711000001'))
            ->post(route('finance.payments.flag', $payment), ['note' => 'Hayajaonekana kwenye taarifa ya benki'])
            ->assertSessionHas('success');

        $texts = $this->texts();
        $this->assertCount(1, $texts);
        $this->assertSame('255754123456', $texts[0]['to']);
        $this->assertSame('Mpendwa mzazi, samahani: malipo ya TZS 500,000 ya Asha Mussa (kumb. NMB7781234) hayajakubaliwa. Sababu: Hayajaonekana kwenye taarifa ya benki. Kitungwa Sec', $texts[0]['message']);
        $this->assertSame('not_accepted', SmsLog::withoutGlobalScope('school')->sole()->category);

        // Flagging it again sends nothing more.
        $this->post(route('finance.payments.flag', $payment), ['note' => 'again']);
        $this->assertCount(1, $this->texts());
    }

    public function test_without_a_reason_the_parent_gets_the_accountants_phone_and_a_long_reason_is_shortened(): void
    {
        $this->settings(['not_accepted' => true, 'signature' => 'Kitungwa Sec']);
        $staffUser = $this->user('accountant', 'crdb');
        $department = Department::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Finance']);
        Staff::withoutGlobalScope('school')->forceCreate([
            'school_id' => $this->school->id, 'user_id' => $staffUser->id, 'first_name' => 'John', 'last_name' => 'Doe',
            'email' => $staffUser->email, 'phone' => '0711000002', 'department_id' => $department->id, 'role' => 'Staff',
            'basic_salary' => 0, 'hire_date' => '2020-01-01',
        ]);

        $this->actingAs($staffUser)->post(route('finance.payments.flag', $this->websitePayment('crdb', 'CRDB-1')));
        $this->assertStringContainsString('hayajakubaliwa. Tafadhali wasiliana na mhasibu 0711000002. Kitungwa Sec', $this->texts()[0]['message']);

        $this->post(route('finance.payments.flag', $this->websitePayment('crdb', 'CRDB-2')), [
            'note' => str_repeat('Kiasi hakilingani na kilichoingia benki tarehe hiyo ', 4),
        ]);
        $message = $this->texts()[1]['message'];
        $this->assertLessThanOrEqual(160, mb_strlen($message));
        $this->assertStringContainsString('Sababu: Kiasi hakilingani', $message);
        $this->assertStringEndsWith('... Kitungwa Sec', $message);
    }

    public function test_no_sms_when_switched_off_or_for_payments_recorded_by_staff(): void
    {
        $this->settings(['not_accepted' => false]);
        $this->actingAs($this->user('treasurer'))->post(route('finance.payments.flag', $this->websitePayment('nmb', 'NMB-1')));

        $this->settings(['not_accepted' => true]);
        $staffPayment = $this->websitePayment('nmb', 'NMB-2', ['source' => null, 'student_bill_id' => $this->bill->id]);
        $this->post(route('finance.payments.flag', $staffPayment));

        Http::assertNothingSent();
    }

    public function test_the_banks_accountant_hears_of_a_new_website_payment(): void
    {
        $this->settings(['accountant_alert' => true]);
        $this->user('accountant', 'nmb', '0711000003');
        $this->user('accountant', 'crdb', '0711000004');
        $this->user('treasurer', null, '0711000005');

        $this->postJson('/api/public/student-fees/kitungwa/payments', [
            'admission_no' => '0001', 'phone' => '0754123456', 'amount' => 500000, 'method' => 'NMB Bank',
            'reference' => 'NMB998877', 'payment_date' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertCreated();

        $texts = $this->texts();
        $this->assertCount(1, $texts);
        $this->assertSame('255711000003', $texts[0]['to']);
        $this->assertSame('Malipo mapya ya tovuti: TZS 500,000, Asha Mussa (0001), NMB Bank, kumb. NMB998877. Yahakiki kwenye ShulePRO.', $texts[0]['message']);

        $log = SmsLog::withoutGlobalScope('school')->sole();
        $this->assertSame($this->school->id, $log->school_id);
        $this->assertSame('accountant_alert', $log->category);
    }

    public function test_the_other_people_listed_get_every_website_payment_alert_too(): void
    {
        $this->settings(['accountant_alert' => true, 'payment_numbers' => [
            ['phone' => '0764 001 303', 'name' => 'Brown Bukuku'],
            ['phone' => '+255 711 000 003', 'name' => 'Also the accountant'],   // texted once
        ]]);
        $this->user('accountant', 'nmb', '0711000003');

        $this->postJson('/api/public/student-fees/kitungwa/payments', [
            'admission_no' => '0001', 'phone' => '0754123456', 'amount' => 764000, 'method' => 'NMB Bank',
            'reference' => 'NMB-764', 'payment_date' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertCreated();

        $texts = $this->texts();
        $this->assertCount(1, $texts);
        $this->assertSame('255711000003,255764001303', $texts[0]['to']);
        $this->assertSame('Malipo mapya ya tovuti: TZS 764,000, Asha Mussa (0001), NMB Bank, kumb. NMB-764. Yahakiki kwenye ShulePRO.', $texts[0]['message']);
        $this->assertSame(2, SmsLog::withoutGlobalScope('school')->where('category', 'accountant_alert')->count());

        // A bank with no accountant: the treasurer and the people listed.
        $this->user('treasurer', null, '0711000005');
        $this->postJson('/api/public/student-fees/kitungwa/payments', [
            'admission_no' => '0001', 'phone' => '0754123456', 'amount' => 250000, 'method' => 'CRDB Bank',
            'reference' => 'CRDB-1', 'payment_date' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertCreated();
        $this->assertSame('255711000005,255764001303,255711000003', $this->texts()[1]['to']);

        // Switched off: nobody, the people listed included.
        $this->settings(['accountant_alert' => false, 'payment_numbers' => [['phone' => '0764 001 303', 'name' => 'Brown Bukuku']]]);
        $this->postJson('/api/public/student-fees/kitungwa/payments', [
            'admission_no' => '0001', 'phone' => '0754123456', 'amount' => 100000, 'method' => 'NMB Bank',
            'reference' => 'NMB-100', 'payment_date' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertCreated();
        $this->assertCount(2, $this->texts());
    }

    public function test_a_treasurer_gets_the_alert_when_the_bank_has_nobody_with_a_phone(): void
    {
        $this->settings(['accountant_alert' => true, 'language' => 'en']);
        $this->user('accountant', 'nbc', null);
        $this->user('treasurer', null, '0711000006');
        $this->user('treasurer', null, '0711000007');

        $this->postJson('/api/public/student-fees/kitungwa/payments', [
            'admission_no' => '0001', 'phone' => '0754123456', 'amount' => 250000, 'method' => 'NBC Bank',
            'reference' => 'NBC-1', 'payment_date' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertCreated();

        $texts = $this->texts();
        $this->assertCount(1, $texts);
        $this->assertSame('255711000006', $texts[0]['to']);
        $this->assertStringStartsWith('New website payment: TZS 250,000, Asha Mussa (0001), NBC Bank', $texts[0]['message']);
    }

    public function test_no_alert_when_switched_off(): void
    {
        $this->user('accountant', 'nmb', '0711000003');

        $this->postJson('/api/public/student-fees/kitungwa/payments', [
            'admission_no' => '0001', 'phone' => '0754123456', 'amount' => 500000, 'method' => 'NMB Bank',
            'reference' => 'NMB-OFF', 'payment_date' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertCreated();

        Http::assertNothingSent();
    }

    public function test_balance_sms_quotes_the_whole_balance_and_only_texts_parents_who_owe(): void
    {
        $this->settings(['signature' => 'Kitungwa Sec']);
        // Asha: 378,000 brought forward from 2026 plus 1,380,000.
        FeeAccount::setBroughtForward($this->student, 2026, 378000);
        // Paid up, in credit, and no phone: not texted.
        $paid = $this->student('0002', 'Baraka', 'Juma', '0754000002');
        $this->bill($paid, 1380000, 1380000);
        $credit = $this->student('0003', 'Neema', 'Paulo', '0754000003');
        FeeAccount::setBroughtForward($credit, 2026, -500000);
        $noPhone = $this->student('0004', 'Daudi', 'Ally', '');
        $this->bill($noPhone, 1380000);
        // A long name still fits one SMS.
        $long = $this->student('0005', 'Mwanaisha-Kuruthumu', 'Abdulrahmani-Mwinyimkuu', '0754000005');
        $this->bill($long, 2775000);

        $treasurer = $this->user('treasurer');
        $this->actingAs($treasurer)->get(route('sms.balances', ['class_id' => $this->class->id, 'pay_info' => 'Lipa NMB, NBC au CRDB. Maelezo: kass.ac.tz/fees']))
            ->assertOk()
            ->assertSee('Send to 2 parent(s)')
            ->assertSee('Mpendwa mzazi, salio la ada ya Asha Mussa (Form 2) ni TZS 1,758,000. Lipa NMB, NBC au CRDB. Maelezo: kass.ac.tz/fees Asante. Kitungwa Sec');

        $this->post(route('sms.balances.send'), ['class_id' => (string) $this->class->id, 'pay_info' => 'Lipa NMB, NBC au CRDB. Maelezo: kass.ac.tz/fees'])
            ->assertRedirect(route('sms.balances', ['class_id' => $this->class->id]))
            ->assertSessionHas('success');

        $texts = collect($this->texts())->keyBy('to');
        $this->assertSame(['255754123456', '255754000005'], $texts->pluck('to')->all());
        foreach ($texts as $text) {
            $this->assertLessThanOrEqual(160, mb_strlen($text['message']));
        }
        $this->assertStringContainsString('2,775,000', $texts['255754000005']['message']);
        $this->assertSame('Lipa NMB, NBC au CRDB. Maelezo: kass.ac.tz/fees', ParentSms::settings($this->school->fresh())['pay_info']);

        // Sending again the same day texts nobody twice.
        $this->post(route('sms.balances.send'), ['class_id' => 'all', 'pay_info' => '']);
        $this->assertCount(2, $this->texts());
        $this->get(route('sms.balances', ['class_id' => 'all']))->assertSee('Already texted today');
    }

    public function test_the_settings_page_saves_the_new_switches_and_the_sender_name(): void
    {
        $admin = $this->user('treasurer');
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));

        $this->actingAs($admin)->get(route('sms.automatic'))->assertOk()
            ->assertSee('Payment not accepted')->assertSee('New website payment')->assertSee('Sender name');

        $this->post(route('sms.automatic.save'), [
            'not_accepted' => '1', 'accountant_alert' => '1', 'receipt' => '1',
            'language' => 'sw', 'reminder_days' => 3, 'signature' => 'Kitungwa Sec', 'sender_id' => 'KASS',
            'payment_numbers' => "0764 001 303 Brown Bukuku (Mkuu wa shule)",
        ])->assertRedirect(route('sms.automatic'));
        $this->assertSame([['phone' => '0764 001 303', 'name' => 'Brown Bukuku (Mkuu wa shule)']], ParentSms::settings($this->school->fresh())['payment_numbers']);
        $this->get(route('sms.automatic'))->assertSee('0764 001 303 Brown Bukuku (Mkuu wa shule)', false);
        $this->post(route('sms.automatic.save'), ['language' => 'sw', 'reminder_days' => 3, 'sender_id' => 'KASS', 'payment_numbers' => 'Brown 0682'])
            ->assertSessionHasErrors('payment_numbers');

        $settings = ParentSms::settings($this->school->fresh());
        $this->assertTrue($settings['not_accepted']);
        $this->assertTrue($settings['accountant_alert']);
        $this->assertSame('KASS', $settings['sender_id']);

        $this->post(route('sms.automatic.save'), ['language' => 'sw', 'reminder_days' => 3, 'sender_id' => 'KASS!!'])
            ->assertSessionHasErrors('sender_id');
    }

    public function test_texts_go_out_under_the_schools_sender_name(): void
    {
        app()->instance('currentSchool', $this->school);
        $this->assertSame('INFO', app(SmsService::class)->senderId());

        $this->settings(['sender_id' => 'KASS']);
        app(SmsService::class)->sendSingle('0754123456', 'Test', 'custom');

        Http::assertSent(fn (HttpRequest $request) => $request['source_addr'] === 'KASS');
    }
}
