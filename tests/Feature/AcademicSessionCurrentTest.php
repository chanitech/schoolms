<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Ticking "Set as Current Session" must work, and the school always keeps
 * exactly one current session.
 */
class AcademicSessionCurrentTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private AcademicSession $y2026;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        config(['tenancy.default_school_id' => $this->school->id]);

        $this->y2026 = $this->makeSession('2026', '2026-01-05', '2026-12-04', true);

        $role = Role::findOrCreate('admin', 'web');
        foreach (['view sessions', 'create sessions', 'edit sessions', 'delete sessions'] as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole($role);
        $this->actingAs($user);
    }

    private function makeSession(string $name, string $start, string $end, bool $current = false, ?int $schoolId = null): AcademicSession
    {
        return AcademicSession::withoutGlobalScope('school')->create([
            'school_id' => $schoolId ?? $this->school->id, 'name' => $name,
            'start_date' => $start, 'end_date' => $end, 'is_current' => $current,
        ]);
    }

    private function currentNames(): array
    {
        return AcademicSession::withoutGlobalScope('school')->where('school_id', $this->school->id)
            ->where('is_current', true)->pluck('name')->all();
    }

    public function test_adding_next_year_early_keeps_this_year_current(): void
    {
        $this->post(route('sessions.store'), ['name' => '2027', 'start_date' => '2027-01-11', 'end_date' => '2027-12-03'])
            ->assertRedirect(route('sessions.index'))->assertSessionHasNoErrors();

        $this->assertSame(['2026'], $this->currentNames());
        $this->assertSame('2026', AcademicSession::current()->name);

        $this->get(route('sessions.index'))->assertOk()
            ->assertSee('The current session is <strong>2026</strong>', false)
            ->assertSee('Make current');
    }

    public function test_the_ticked_box_as_browsers_send_it_saves(): void
    {
        // A checkbox without a value is sent as "on".
        $this->post(route('sessions.store'), ['name' => '2027', 'start_date' => '2027-01-11', 'end_date' => '2027-12-03', 'is_current' => 'on'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['2027'], $this->currentNames());

        $this->put(route('sessions.update', $this->y2026), ['name' => '2026', 'start_date' => '2026-01-05', 'end_date' => '2026-12-04', 'is_current' => 'on'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['2026'], $this->currentNames());
        $this->assertSame('2026', AcademicSession::current()->name);
    }

    public function test_make_current_button_moves_it_and_only_in_this_school(): void
    {
        $other = School::create(['name' => 'Other', 'slug' => 'other', 'subscription_status' => 'active', 'plan' => 'pro']);
        $elsewhere = $this->makeSession('2026', '2026-01-05', '2026-12-04', true, $other->id);
        $y2027 = $this->makeSession('2027', '2027-01-11', '2027-12-03');

        $this->assertSame('2026', AcademicSession::current()->name); // cached now
        $this->post(route('sessions.current', $y2027))->assertRedirect(route('sessions.index'))
            ->assertSessionHas('success', '2027 is now the current session.');

        $this->assertSame(['2027'], $this->currentNames());
        $this->assertSame('2027', AcademicSession::current()->name);
        $this->assertTrue($elsewhere->fresh()->is_current);
    }

    public function test_editing_the_current_session_keeps_it_current_and_it_cannot_be_deleted(): void
    {
        $this->get(route('sessions.edit', $this->y2026))->assertOk()->assertSee('To change it, make another session current.');

        $this->put(route('sessions.update', $this->y2026), ['name' => '2026', 'start_date' => '2026-01-05', 'end_date' => '2026-12-11'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['2026'], $this->currentNames());
        $this->assertSame('2026-12-11', $this->y2026->fresh()->end_date->toDateString());

        $this->delete(route('sessions.destroy', $this->y2026))->assertSessionHas('error');
        $this->assertNotNull($this->y2026->fresh());
    }

    public function test_the_list_warns_when_no_session_is_current(): void
    {
        $this->y2026->forceFill(['is_current' => false])->save();

        $this->get(route('sessions.index'))->assertOk()->assertSee('No session is current.');
    }
}
