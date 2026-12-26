<?php

namespace Tests\Feature\Api;

use App\Models\Bill;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Services\FeeAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Parents of continuing students choose the school bus and school shop items
 * on the school website; ShulePRO keeps them as the student's bus and shop
 * bills for the year, which the parent can change until money is put on them.
 */
class FeeExtrasTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private SchoolClass $class;
    private Student $student;
    private string $apiKey = 'test-shared-key';

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config(['services.public_api.key' => $this->apiKey]);

        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);
        $this->class = SchoolClass::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => 'Form 2', 'level' => '2', 'section' => 'A', 'capacity' => 60,
        ]);
        $guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => '0754 123 456']);
        $this->student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => '0001', 'first_name' => 'Asha', 'middle_name' => null,
            'last_name' => 'Mussa', 'class_id' => $this->class->id, 'academic_session_id' => null, 'phone' => null,
            'status' => 'active', 'guardian_id' => $guardian->id,
        ]);
        $bill = Bill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'title' => 'School Fees Term 1', 'amount' => 1380000, 'class_id' => $this->class->id,
        ]);
        StudentBill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'student_id' => $this->student->id, 'bill_id' => $bill->id,
            'total_amount' => 1380000, 'amount_paid' => 0, 'balance' => 1380000, 'status' => 'unpaid',
        ]);
    }

    private function choose(array $data)
    {
        return $this->postJson('/api/public/student-fees/kitungwa/extras', array_merge([
            'admission_no' => '0001', 'phone' => '0754123456', 'year' => 2027, 'uses_bus' => false, 'uses_shop' => false,
        ], $data), ['X-API-Key' => $this->apiKey]);
    }

    private function bus(string $route = 'dar', int $amount = 136000): array
    {
        return [
            'uses_bus' => true,
            'bus' => [
                'route' => $route, 'route_name' => $route === 'dar' ? 'Dar es Salaam / Pwani' : 'Dodoma / Gairo / Kibaigwa / Berega',
                'plan' => 'full_year', 'plan_label' => 'Full year', 'trips' => 8, 'amount' => $amount, 'pickup' => 'Ubungo',
            ],
        ];
    }

    private function shop(array $items = [['code' => 'viatu', 'name' => 'Viatu', 'price' => 40000, 'quantity' => 1], ['code' => 'daftari_q3', 'name' => 'Madaftari - Quire 3', 'price' => 3500, 'quantity' => 10]]): array
    {
        return ['uses_shop' => true, 'shop' => $items];
    }

    private function extras(?string $category = null)
    {
        return StudentBill::withoutGlobalScope('school')->where('student_id', $this->student->id)
            ->when($category, fn ($q) => $q->where('category', $category), fn ($q) => $q->whereNotNull('category'))
            ->get();
    }

    public function test_the_parent_adds_the_bus_and_shop_items_to_the_account(): void
    {
        $response = $this->choose($this->bus() + $this->shop())->assertOk()
            ->assertJsonPath('changes.bus', 'created')
            ->assertJsonPath('changes.shop', 'created')
            ->assertJsonPath('totals.balance', 1380000 + 136000 + 75000);

        $bills = collect($response->json('bills'));
        $bus = $bills->firstWhere('category', 'bus');
        $this->assertSame('School bus 2027: Dar es Salaam / Pwani, Full year (8 trips)', $bus['title']);
        $this->assertSame('2027', $bus['academic_year']);
        $this->assertSame('Ubungo', $bus['details']['pickup']);
        $shop = $bills->firstWhere('category', 'shop');
        $this->assertSame('School shop 2027: 11 items', $shop['title']);
        $this->assertEquals(75000, $shop['total']);
        $this->assertSame(35000, $shop['details']['items'][1]['subtotal']);
        $this->assertNull($bills->firstWhere('category', null)['details']);
    }

    public function test_the_parent_can_change_or_remove_them_until_money_is_put_on_them(): void
    {
        $this->choose($this->bus() + $this->shop())->assertOk();

        $this->choose($this->bus('dodoma', 320000) + $this->shop())->assertOk()
            ->assertJsonPath('changes.bus', 'updated')
            ->assertJsonPath('changes.shop', 'unchanged');
        $this->assertEquals(320000, $this->extras('bus')->sole()->balance);

        $this->choose(['uses_bus' => false] + $this->shop([['code' => 'viatu', 'name' => 'Viatu', 'price' => 40000, 'quantity' => 2]]))->assertOk()
            ->assertJsonPath('changes.bus', 'removed')
            ->assertJsonPath('changes.shop', 'updated')
            ->assertJsonPath('totals.balance', 1380000 + 80000);
        $this->assertCount(1, $this->extras());
    }

    public function test_once_paid_only_the_school_changes_them(): void
    {
        $this->choose($this->bus() + $this->shop())->assertOk();

        // A website payment fills the fees first, then the bus, then the shop.
        $this->postJson('/api/public/student-fees/kitungwa/payments', [
            'admission_no' => '0001', 'phone' => '0754123456', 'amount' => 1400000, 'method' => 'NMB Bank',
            'reference' => 'NMB-1', 'payment_date' => now()->toDateString(),
        ], ['X-API-Key' => $this->apiKey])->assertCreated();
        $accountant = User::factory()->create(['school_id' => $this->school->id]);
        $accountant->assignRole(Role::findOrCreate('accountant', 'web'));
        foreach (['verify payments', 'view finance dashboard'] as $name) {
            $accountant->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($accountant)->post(route('finance.payments.verify', Payment::withoutGlobalScope('school')->sole()))->assertSessionHas('success');

        $this->assertEquals(20000, $this->extras('bus')->sole()->amount_paid);
        $this->assertEquals(0, $this->extras('shop')->sole()->amount_paid);

        // The bus has money on it: no change at all, not even to the shop.
        $this->choose($this->bus('dodoma', 320000) + $this->shop([['code' => 'viatu', 'name' => 'Viatu', 'price' => 40000, 'quantity' => 3]]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'already_paid')
            ->assertJsonPath('locked', ['bus']);
        $this->assertSame('dar', $this->extras('bus')->sole()->details['route']);
        $this->assertEquals(75000, $this->extras('shop')->sole()->total_amount);

        // Keeping the bus as it is still lets the shop change.
        $this->choose($this->bus() + $this->shop([['code' => 'viatu', 'name' => 'Viatu', 'price' => 40000, 'quantity' => 3]]))->assertOk()
            ->assertJsonPath('changes.bus', 'unchanged')
            ->assertJsonPath('changes.shop', 'updated');
    }

    public function test_the_people_told_of_new_bills_hear_of_bus_shop_and_pocket_money_once(): void
    {
        config(['services.beem.api_key' => 'test-key', 'services.beem.secret_key' => 'test-secret', 'services.beem.sender_id' => 'KASS']);
        \Illuminate\Support\Facades\Http::fake(['apisms.beem.africa/*' => \Illuminate\Support\Facades\Http::response(['successful' => true, 'request_id' => 77, 'code' => 100, 'message' => 'Message Submitted Successfully'])]);
        $texts = fn () => \Illuminate\Support\Facades\Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send'))->map(fn ($pair) => [
            'to' => collect($pair[0]['recipients'])->pluck('dest_addr')->implode(','),
            'message' => $pair[0]['message'],
        ])->values()->all();
        $settings = fn (bool $on) => $this->school->update(['sms_settings' => [
            'extras_staff' => $on, 'form_one_staff' => false, 'form_one_roles' => ['treasurer'],
            'form_one_numbers' => [['phone' => '0764 001 303', 'name' => 'Head of school']], 'language' => 'sw',
        ]]);
        $treasurer = User::factory()->create(['school_id' => $this->school->id, 'phone' => '0755 000 002', 'name' => 'Treasurer One']);
        $treasurer->assignRole(Role::findOrCreate('treasurer', 'web'));

        // Switched off: nobody is told.
        $settings(false);
        $this->choose($this->bus())->assertOk();
        $this->assertSame([], $texts());

        // On (the Form One staff alert itself may be off): the treasurer and the head of school, once.
        $settings(true);
        $this->choose($this->shop() + $this->bus() + ['uses_pocket' => true, 'pocket_amount' => 50000])->assertOk();
        $this->assertSame([[
            'to' => '255755000002,255764001303',
            'message' => 'Bili mpya kutoka tovuti: Asha Mussa (0001, Form 2): basi TZS 136,000, duka TZS 75,000, pesa ya matumizi TZS 50,000. Jumla TZS 261,000.',
        ]], $texts());

        // The same choice sent again, or only something removed: nothing more.
        $this->choose($this->shop() + $this->bus() + ['uses_pocket' => true, 'pocket_amount' => 50000])->assertOk();
        $this->choose($this->bus() + ['uses_pocket' => true, 'pocket_amount' => 50000])->assertOk();
        $this->assertCount(1, $texts());

        // A change: "Bili imebadilishwa" with what the student has now.
        $this->choose($this->bus('dodoma', 120000) + ['uses_pocket' => true, 'pocket_amount' => 50000])->assertOk();
        $this->assertSame('Bili imebadilishwa kwenye tovuti: Asha Mussa (0001, Form 2): basi TZS 120,000, pesa ya matumizi TZS 50,000. Jumla TZS 170,000.', collect($texts())->last()['message']);
        $this->assertCount(2, $texts());
        $this->assertSame(4, \App\Models\SmsLog::withoutGlobalScope('school')->where('category', 'extras_staff')->count());   // one row per person
    }

    public function test_form_two_and_up_bills_go_to_their_own_people_once_chosen(): void
    {
        config(['services.beem.api_key' => 'test-key', 'services.beem.secret_key' => 'test-secret', 'services.beem.sender_id' => 'KASS']);
        \Illuminate\Support\Facades\Http::fake(['apisms.beem.africa/*' => \Illuminate\Support\Facades\Http::response(['successful' => true, 'request_id' => 77, 'code' => 100, 'message' => 'Message Submitted Successfully'])]);
        $this->school->update(['sms_settings' => [
            'extras_staff' => true, 'form_one_roles' => ['treasurer'], 'form_one_numbers' => [['phone' => '0713 000 999', 'name' => 'Second master']],
            'extras_roles' => [], 'extras_numbers' => [['phone' => '0764 001 303', 'name' => 'Brown O. Bukuku']], 'language' => 'sw',
        ]]);
        $treasurer = User::factory()->create(['school_id' => $this->school->id, 'phone' => '0755 000 002', 'name' => 'Treasurer One']);
        $treasurer->assignRole(Role::findOrCreate('treasurer', 'web'));

        $this->choose($this->bus())->assertOk();
        $sent = \Illuminate\Support\Facades\Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send'))->values();
        $this->assertCount(1, $sent);
        $this->assertSame(['255764001303'], collect($sent[0][0]['recipients'])->pluck('dest_addr')->all());
    }

    public function test_the_parent_gets_the_new_bill_like_a_form_one_parent(): void
    {
        config(['services.beem.api_key' => 'test-key', 'services.beem.secret_key' => 'test-secret', 'services.beem.sender_id' => 'KASS']);
        \Illuminate\Support\Facades\Http::fake(['apisms.beem.africa/*' => \Illuminate\Support\Facades\Http::response(['successful' => true, 'request_id' => 77, 'code' => 100, 'message' => 'Message Submitted Successfully'])]);
        $texts = fn () => \Illuminate\Support\Facades\Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/send'))->map(fn ($pair) => [
            'to' => collect($pair[0]['recipients'])->pluck('dest_addr')->implode(','),
            'message' => $pair[0]['message'],
        ])->values()->all();
        $this->school->update(['sms_settings' => [
            'extras_parent' => true, 'extras_staff' => true, 'form_one_roles' => [],
            'form_one_numbers' => [['phone' => '0764 001 303', 'name' => 'Brown Bukuku']],
            'language' => 'sw', 'signature' => 'Kitungwa Adventist',
        ]]);
        // The parent opened the account with the sheet's number, not the guardian's.
        $this->student->update(['phone' => '0688 111 222']);
        $view = ['view_url' => 'https://kass.ac.tz/fees'];

        $this->choose($this->shop() + $this->bus() + ['phone' => '0688111222'] + $view)->assertOk();
        $this->assertSame([
            ['to' => '255688111222', 'message' => 'Mpendwa mzazi, bili ya 2027 ya Asha Mussa iko tayari: basi TZS 136,000, duka TZS 75,000. Jumla TZS 211,000. Tazama: kass.ac.tz/fees Asante. Kitungwa Adventist'],
            ['to' => '255764001303', 'message' => 'Bili mpya kutoka tovuti: Asha Mussa (0001, Form 2): basi TZS 136,000, duka TZS 75,000. Jumla TZS 211,000.'],
        ], $texts());

        // Pocket money added: the bill "imebadilishwa", shortened to one SMS, to the guardian's number this time.
        $this->choose($this->shop() + $this->bus() + ['uses_pocket' => true, 'pocket_amount' => 50000] + $view)->assertOk();
        $parent = $texts()[2];
        $this->assertSame('255754123456', $parent['to']);
        $this->assertSame('Mpendwa mzazi, bili ya 2027 ya Asha Mussa imebadilishwa. Jumla mpya TZS 261,000. Tazama: https://kass.ac.tz/fees Asante. Kitungwa Adventist', $parent['message']);
        foreach ($texts() as $text) {
            $this->assertLessThanOrEqual(160, mb_strlen($text['message']));
        }

        // The same again, or only something removed: nothing more. Parent switch off: only the staff.
        $this->choose($this->shop() + $this->bus() + ['uses_pocket' => true, 'pocket_amount' => 50000] + $view)->assertOk();
        $this->choose($this->bus() + ['uses_pocket' => true, 'pocket_amount' => 50000] + $view)->assertOk();
        $this->assertCount(4, $texts());
        $this->school->update(['sms_settings' => ['extras_parent' => false] + $this->school->sms_settings]);
        $this->choose($this->bus('dodoma', 120000) + $view)->assertOk();
        $this->assertCount(5, $texts());
        $this->assertSame('255764001303', $texts()[4]['to']);

        // An older website (no link, no pocket money answer, so the pocket bill stays): the text goes without the link.
        $this->school->update(['sms_settings' => ['extras_parent' => true] + $this->school->sms_settings]);
        $this->choose($this->bus())->assertOk();
        $this->assertSame('Mpendwa mzazi, bili ya 2027 ya Asha Mussa imebadilishwa: basi TZS 136,000, pesa ya matumizi TZS 50,000. Jumla TZS 186,000. Asante. Kitungwa Adventist', $texts()[5]['message']);
    }

    public function test_the_phone_must_be_the_students(): void
    {
        $this->choose(['phone' => '0711000000'] + $this->bus())->assertStatus(422)->assertJsonPath('code', 'phone_mismatch');
        $this->choose(['admission_no' => '9999'] + $this->bus())->assertNotFound();
        $this->choose(['uses_bus' => true])->assertStatus(422)->assertJsonValidationErrors('bus');
        $this->assertCount(0, $this->extras());
    }

    public function test_the_accountant_sees_the_route_and_the_items(): void
    {
        $this->choose($this->bus() + $this->shop())->assertOk();
        $admin = User::factory()->create(['school_id' => $this->school->id]);
        $admin->givePermissionTo(Permission::findOrCreate('view student bills', 'web'));
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));

        $this->actingAs($admin)->get(route('finance.student-bills.show', $this->extras('shop')->sole()))
            ->assertOk()->assertSee('School shop items')->assertSee('Madaftari - Quire 3')->assertSee('35,000');
        $this->get(route('finance.student-bills.show', $this->extras('bus')->sole()))
            ->assertOk()->assertSee('Dar es Salaam / Pwani, Full year')->assertSee('Pick-up: Ubungo');
    }
}
