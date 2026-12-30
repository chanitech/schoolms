<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\SmsRetry;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An SMS that never reached Beem (the server could not look up or connect
 * to apisms.beem.africa, e.g. "cURL error 28: Resolving timed out after
 * 5000 milliseconds") is tried again, at once and later; any other failure
 * is not, so nobody is texted twice.
 */
class SmsRetryTest extends TestCase
{
    use RefreshDatabase;

    private const UNREACHED = 'cURL error 28: Resolving timed out after 5000 milliseconds (see https://curl.se/libcurl/c/libcurl-errors.html) for https://apisms.beem.africa/v1/send';

    private School $school;

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.beem.api_key' => 'test-key', 'services.beem.secret_key' => 'test-secret', 'services.beem.sender_id' => 'KASS']);
        Sleep::fake();
        Http::fake(['apisms.beem.africa/*' => function ($request) {
            if (! str_ends_with($request->url(), '/v1/send')) {
                return Http::response(['data' => ['credit_balance' => 600]]);   // the credit, read by the page
            }
            $this->calls++;
            $next = array_shift($this->answers) ?? 'ok';
            if ($next !== 'ok') {
                throw new ConnectionException($next);
            }

            return Http::response(['successful' => true, 'request_id' => 77, 'code' => 100, 'message' => 'Message Submitted Successfully']);
        }]);
        Carbon::setTestNow('2026-12-29 19:55:00');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);
        app()->instance('currentSchool', $this->school);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('currentSchool');
        Carbon::setTestNow();
        parent::tearDown();
    }

    private array $answers = [];

    /** Beem's next answers in turn: an exception message (never reached / other) or 'ok'; 'ok' once they run out. */
    private function beem(array $answers): void
    {
        $this->answers = $answers;
    }

    private function sends(): int
    {
        return $this->calls;
    }

    public function test_a_send_that_never_reached_beem_is_tried_again_at_once(): void
    {
        $this->beem([self::UNREACHED, 'cURL error 6: Could not resolve host: apisms.beem.africa', 'ok']);

        $r = app(SmsService::class)->sendSingle('0786 214 171', 'Malipo mapya ya tovuti', 'accountant_alert', 'Suzana Marwa', 'accountant_alert:1');

        $this->assertSame(1, $r['sent']);
        $this->assertSame(['sent'], SmsLog::pluck('status')->all());
        Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(5)->seconds()]);
    }

    public function test_a_send_that_may_have_reached_beem_is_not_tried_again(): void
    {
        $this->beem(['cURL error 28: Operation timed out after 20000 milliseconds with 0 bytes received', 'ok']);

        $r = app(SmsService::class)->sendSingle('0786 214 171', 'Malipo mapya ya tovuti', 'accountant_alert', 'Suzana Marwa');

        $this->assertSame(0, $r['sent']);
        $this->assertSame(1, $this->sends());
        $this->assertFalse(SmsRetry::willRetry(SmsLog::first()));
    }

    public function test_it_is_sent_again_later_once_and_the_sent_sms_page_says_so(): void
    {
        // Beem out of reach for all three quick tries.
        $this->beem([self::UNREACHED, self::UNREACHED, self::UNREACHED]);
        app(SmsService::class)->sendSingle('0786 214 171', 'Malipo mapya ya tovuti', 'accountant_alert', 'Suzana Marwa', 'accountant_alert:1');
        $failed = SmsLog::first();
        $this->assertSame('failed', $failed->status);
        $this->assertTrue(SmsRetry::willRetry($failed));

        $office = User::factory()->create(['school_id' => $this->school->id]);
        $office->assignRole(tap(Role::findOrCreate('Admin', 'web'))->givePermissionTo(Permission::findOrCreate('send sms', 'web')));

        // Twenty minutes later someone opens ShulePRO: the page says it will go, and opening it sends it, once.
        Carbon::setTestNow('2026-12-29 20:15:00');
        $this->beem(['ok']);
        $this->actingAs($office)->get(route('sms.index'))->assertOk()->assertSee('It is sent again by itself the next time anyone opens ShulePRO');
        $this->assertSame(['failed', 'sent'], SmsLog::orderBy('id')->pluck('status')->all());
        $this->assertSame(['accountant_alert:1', 'accountant_alert'], [SmsLog::latest('id')->first()->dedupe_key, SmsLog::latest('id')->first()->category]);
        $this->assertSame(4, $this->sends());                                       // three quick tries, then the one later

        $this->assertNull(SmsRetry::resendIfDue($this->school));                  // not again within five minutes
        $this->assertSame(0, SmsRetry::resend($this->school));                    // and nothing left to send
        $this->get(route('sms.index'))->assertOk()->assertSee('Sent again 29.12.2026 20:15')->assertDontSee('It is sent again by itself');
        $this->assertSame(4, $this->sends());
    }

    public function test_it_gives_up_after_a_few_tries_or_a_day(): void
    {
        $log = fn (string $at, string $error = self::UNREACHED) => SmsLog::create([
            'batch_id' => 'b', 'category' => 'form_one_staff', 'dedupe_key' => 'form_one_staff:9', 'recipient_name' => 'Brown Bukuku',
            'recipient_phone' => '255764001303', 'message' => 'Usajili mpya', 'status' => 'failed', 'error_message' => $error,
        ])->forceFill(['created_at' => $at])->save();

        // A day old: left alone.
        $log('2026-12-28 18:00:00');
        $this->assertCount(0, SmsRetry::waiting($this->school));

        // Four failed tries today: no more.
        foreach (['18:00', '18:10', '18:20', '18:30'] as $time) {
            $log("2026-12-29 {$time}:00");
        }
        $this->assertCount(0, SmsRetry::waiting($this->school));

        // Another number, refused by Beem itself (not a network problem): left alone.
        SmsLog::create(['batch_id' => 'c', 'category' => 'receipt', 'recipient_phone' => '255713000000', 'message' => 'Risiti',
            'status' => 'failed', 'error_message' => 'Invalid phone number (Beem code 101, sender KASS).']);
        $this->assertCount(0, SmsRetry::waiting($this->school));
    }
}
