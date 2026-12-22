<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\StudentFeesController;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Changes that let ShulePRO serve many people at once: the website's API
 * limits, the old parent sign-in limit, passwords saved again at the
 * server's cost, the faster report PDF and the super admin's Server check.
 */
class ServerCapacityTest extends TestCase
{
    use RefreshDatabase;

    private string $apiKey = 'test-website-key';
    private School $school;
    private SchoolClass $class;
    private Student $student;
    private Guardian $guardian;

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
        $this->guardian = Guardian::factory()->create(['school_id' => $this->school->id, 'phone' => '0754 123 456']);
        $this->student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => '0001', 'first_name' => 'Asha', 'middle_name' => null,
            'last_name' => 'Mussa', 'class_id' => $this->class->id, 'academic_session_id' => null, 'phone' => null,
            'status' => 'active', 'guardian_id' => $this->guardian->id,
        ]);
        Role::findOrCreate('guardian', 'web');
    }

    private function lookup(string $phone)
    {
        return $this->postJson('/api/public/student-fees/kitungwa/lookup', ['admission_no' => '0001', 'phone' => $phone], ['X-API-Key' => $this->apiKey]);
    }

    public function test_the_website_can_look_up_far_more_than_240_accounts_a_minute(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->lookup('0754123456')->assertOk();
        }
    }

    public function test_wrong_phone_numbers_for_one_student_are_capped_per_day(): void
    {
        for ($i = 0; $i < StudentFeesController::MAX_WRONG_PHONES_PER_STUDENT; $i++) {
            $this->lookup('0700'.str_pad((string) $i, 6, '0', STR_PAD_LEFT))->assertStatus(422)->assertJson(['code' => 'phone_mismatch']);
        }

        $this->lookup('0700999999')->assertStatus(429)->assertJson(['code' => 'too_many_attempts']);
        // Even the right number waits until the next day.
        $this->lookup('0754123456')->assertStatus(429);

        $this->travel(25)->hours();
        $this->lookup('0754123456')->assertOk();
    }

    public function test_the_old_parent_form_counts_attempts_per_phone_number_not_per_address(): void
    {
        // Many parents behind one mobile network address.
        for ($i = 0; $i < 15; $i++) {
            $this->post('/guardian/login', ['school_code' => 'kitungwa', 'phone' => '0711'.str_pad((string) $i, 6, '0', STR_PAD_LEFT), 'password' => 'wrong-pass'])
                ->assertStatus(302);
        }

        // One number tried over and over is still stopped.
        for ($i = 0; $i < 10; $i++) {
            $this->post('/guardian/login', ['school_code' => 'kitungwa', 'phone' => '0722000000', 'password' => 'wrong-'.$i])->assertStatus(302);
        }
        $this->post('/guardian/login', ['school_code' => 'kitungwa', 'phone' => '0722000000', 'password' => 'wrong-x'])->assertStatus(429);
    }

    private function serverCostBecomes(int $rounds): void
    {
        config(['hashing.bcrypt.rounds' => $rounds]);
        app('hash')->forgetDrivers();
    }

    public function test_a_password_saved_at_another_cost_is_saved_again_at_sign_in(): void
    {
        $user = User::factory()->create([
            'school_id' => $this->school->id, 'phone' => '0754123456',
            'password' => password_hash('my-own-pass', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        $user->assignRole('guardian');
        $this->guardian->update(['user_id' => $user->id]);
        $this->serverCostBecomes(5);
        $this->assertTrue(Hash::needsRehash($user->fresh()->password));

        $this->post(route('login'), ['school_code' => 'kitungwa', 'email' => '+255 754 123 456', 'password' => 'my-own-pass'])
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $saved = $user->fresh()->password;
        $this->assertFalse(Hash::needsRehash($saved));
        $this->assertTrue(Hash::check('my-own-pass', $saved));
    }

    public function test_the_first_password_typed_another_way_keeps_the_saved_form(): void
    {
        $user = User::factory()->create([
            'school_id' => $this->school->id, 'phone' => '0754123456',
            'password' => password_hash('0754123456', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        $user->assignRole('guardian');
        $this->guardian->update(['user_id' => $user->id]);
        $this->serverCostBecomes(5);

        $this->post(route('login'), ['school_code' => 'kitungwa', 'email' => '0754123456', 'password' => '+255754123456'])
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $saved = $user->fresh()->password;
        $this->assertFalse(Hash::needsRehash($saved));
        $this->assertTrue(Hash::check('0754123456', $saved), 'the number in the form it was saved in still works');
    }

    public function test_the_payments_report_pdf_has_every_row_over_several_pages(): void
    {
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole(Role::findOrCreate('treasurer', 'web'));
        $user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('view payments', 'web'));
        for ($i = 1; $i <= 50; $i++) {
            Payment::withoutGlobalScope('school')->create([
                'school_id' => $this->school->id, 'student_id' => $this->student->id, 'student_bill_id' => null,
                'class_id' => $this->class->id, 'amount' => 1000 * $i, 'payment_method' => 'NMB Bank', 'bank' => 'nmb',
                'reference' => 'REF'.$i, 'payment_date' => now(), 'status' => 'verified',
            ]);
        }

        $response = $this->actingAs($user)->withSession(['tenant_school_id' => $this->school->id])
            ->get(route('treasurer.reports.payments'));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertGreaterThanOrEqual(3, preg_match_all('#/Type\s*/Page[^s]#', $response->getContent()), '20 rows on the first page, 24 after');
    }

    public function test_only_the_super_admin_sees_the_server_check(): void
    {
        $admin = User::factory()->create(['school_id' => $this->school->id]);
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($admin)->withSession(['tenant_school_id' => $this->school->id])
            ->get(route('super.server.index'))->assertForbidden();

        $super = User::factory()->create(['school_id' => $this->school->id, 'is_super_admin' => true]);
        $this->actingAs($super)->withSession(['tenant_school_id' => $this->school->id])
            ->get(route('super.server.index'))
            ->assertOk()
            ->assertSee('Server check')
            ->assertSee('OPcache')
            ->assertSee('Settings cache')
            ->assertSee('Password cost (bcrypt)')
            ->assertSee('Sessions');
    }
}
