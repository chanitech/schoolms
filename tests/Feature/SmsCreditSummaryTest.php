<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\SmsCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The SMS credit summary at the top of the SMS pages. */
class SmsCreditSummaryTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config(['services.beem' => ['api_key' => 'k', 'secret_key' => 's', 'sender_id' => 'AYFC']]);
        $this->travelTo(now()->setDate(2027, 1, 20)->setTime(10, 0));

        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        $this->user = User::factory()->create(['school_id' => $this->school->id]);
        $this->user->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->user->givePermissionTo(Permission::findOrCreate('send sms', 'web'));
    }

    private function log(string $message, string $status = 'sent', $when = null, ?int $schoolId = null): void
    {
        $row = SmsLog::withoutGlobalScope('school')->create([
            'school_id' => $schoolId ?? $this->school->id, 'batch_id' => (string) Str::uuid(), 'category' => 'announcement',
            'recipient_phone' => '255754123456', 'message' => $message, 'status' => $status,
        ]);
        $row->forceFill(['created_at' => $when ?? now()])->saveQuietly();
    }

    private function open(string $route = 'sms.index', array $query = [])
    {
        return $this->actingAs($this->user)->withSession(['tenant_school_id' => $this->school->id])->get(route($route, $query));
    }

    public function test_every_sms_page_shows_the_credit_and_this_months_use(): void
    {
        Http::fake(['apisms.beem.africa/public/v1/vendors/balance' => Http::response(['data' => ['credit_balance' => 6140]])]);
        $this->log('Habari wazazi');                          // 1 SMS
        $this->log(str_repeat('a', 200));                     // 2 SMS
        $this->log('Jana', 'sent', now()->subDay());          // 1 SMS, this month but not today
        $this->log('Failed one', 'failed');
        $this->log('December', 'sent', now()->subMonth());    // last month

        foreach (['sms.index', 'sms.compose', 'sms.automatic', 'sms.balances'] as $route) {
            $this->open($route)->assertOk()->assertSee('SMS credit left')->assertSee('6,140');
        }

        $this->open()
            ->assertSeeInOrder(['Used this month', '4', 'SMS', '3 messages since 1 Jan'])
            ->assertSeeInOrder(['Used today', '3', 'SMS', '2 messages'])
            ->assertSeeInOrder(['Failed this month', '1', 'See why']);

        // Beem was asked once for all those pages.
        Http::assertSentCount(1);
    }

    public function test_check_now_asks_beem_again(): void
    {
        Http::fakeSequence('apisms.beem.africa/*')
            ->push(['data' => ['credit_balance' => 500]])
            ->push(['data' => ['credit_balance' => 9000]]);

        $this->open()->assertSee('500');
        $this->open()->assertSee('500');
        $this->open('sms.index', ['refresh_credit' => 1])->assertSee('9,000');
        Http::assertSentCount(2);
    }

    public function test_the_credit_shows_as_low_when_it_lasts_less_than_two_weeks(): void
    {
        Http::fake(['apisms.beem.africa/*' => Http::response(['data' => ['credit_balance' => 100]])]);
        // 300 SMS in the last 30 days on the account, from two schools: 10 a day, so 100 lasts 10 days.
        $other = School::create(['name' => 'Mema', 'slug' => 'mema', 'subscription_status' => 'active', 'plan' => 'pro']);
        for ($i = 0; $i < 150; $i++) {
            $this->log('Habari', 'sent', now()->subDays(3));
            $this->log('Hello', 'sent', now()->subDays(5), $other->id);
        }

        $this->open()->assertSee('running low: about 10 days left at the recent pace')->assertSee('engage.beem.africa');
        $this->assertSame(10, SmsCredit::summary()['daysLeft']);
    }

    public function test_a_healthy_credit_says_how_long_it_lasts(): void
    {
        Http::fake(['apisms.beem.africa/*' => Http::response(['data' => ['credit_balance' => 3000]])]);
        for ($i = 0; $i < 30; $i++) {
            $this->log('Habari', 'sent', now()->subDays(2));
        }

        $this->open()->assertSee('the credit lasts about 3,000 days')->assertDontSee('running low');
    }

    public function test_a_refusal_from_beem_is_shown_instead_of_the_credit(): void
    {
        Http::fake(['apisms.beem.africa/*' => Http::response(['code' => 120, 'message' => 'Invalid api_key or secret_key'], 401)]);

        $this->open()->assertOk()->assertSee('The SMS credit could not be read')->assertSee('Beem code 120')
            ->assertSee('API key or secret');
    }

    public function test_without_keys_the_page_says_sms_is_not_set_up(): void
    {
        config(['services.beem' => ['api_key' => null, 'secret_key' => null, 'sender_id' => 'AYFC']]);
        Http::fake();

        $this->open()->assertOk()->assertSee('SMS is not set up');
        Http::assertNothingSent();
    }

    public function test_long_messages_count_as_several_sms(): void
    {
        $this->assertSame(1, SmsCredit::parts(str_repeat('a', 160)));
        $this->assertSame(2, SmsCredit::parts(str_repeat('a', 161)));
        $this->assertSame(2, SmsCredit::parts(str_repeat('a', 306)));
        $this->assertSame(3, SmsCredit::parts(str_repeat('a', 307)));
    }
}
