<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SmsLog;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * When Beem refuses a message, ShulePRO says why (Beem's code and message,
 * the sender name used and what to do), and `sms:test --school=` sends with
 * that school's sender name like its pages do.
 */
class BeemErrorsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        config(['services.beem' => ['api_key' => 'k', 'secret_key' => 's', 'sender_id' => 'AYFC']]);
    }

    public function test_an_inactive_sender_name_is_named_with_beems_reason(): void
    {
        Http::fake(['apisms.beem.africa/*' => Http::response(['data' => ['code' => 111, 'message' => 'Invalid Sender Id']], 400)]);

        $result = app(SmsService::class)->sendSingle('0754123456', 'Habari', 'custom');

        $this->assertSame(0, $result['sent']);
        $this->assertStringContainsString('Invalid Sender Id (Beem code 111, sender AYFC)', $result['error']);
        $this->assertStringContainsString('SMS > Sender IDs', $result['error']);
        $this->assertSame($result['error'], SmsLog::first()->error_message);
    }

    public function test_an_answer_without_a_message_still_says_what_beem_returned(): void
    {
        Http::fake(['apisms.beem.africa/*' => Http::response('Bad Request', 400)]);

        $result = app(SmsService::class)->sendSingle('0754123456', 'Habari', 'custom');

        $this->assertStringContainsString('Beem answered with HTTP 400: Bad Request (sender AYFC)', $result['error']);
    }

    public function test_code_100_counts_as_sent(): void
    {
        Http::fake(['apisms.beem.africa/*' => Http::response(['code' => 100, 'message' => 'Message Submitted Successfully', 'request_id' => 5])]);

        $this->assertSame(1, app(SmsService::class)->sendSingle('0754123456', 'Habari', 'custom')['sent']);
    }

    public function test_the_test_command_can_use_a_schools_sender_name(): void
    {
        School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro', 'sms_settings' => ['sender_id' => 'KASS']]);
        Http::fake(['apisms.beem.africa/*' => Http::response(['successful' => true, 'code' => 100, 'request_id' => 9])]);

        $this->artisan('sms:test', ['phone' => '0754123456', '--school' => 'kitungwa'])
            ->expectsOutputToContain('as sender KASS')
            ->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request['source_addr'] === 'KASS');

        app()->forgetInstance('currentSchool');
        $this->artisan('sms:test', ['phone' => '0754123456'])->expectsOutputToContain('as sender AYFC')->assertSuccessful();
        $this->artisan('sms:test', ['phone' => '0754123456', '--school' => 'nowhere'])->assertFailed();
    }
}
