<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\School;
use App\Models\User;
use App\Support\MobileMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The phone menu: a button bar and a grid of buttons built from each person's own sidebar. */
class MobileMenuTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
    }

    private function open(User $user, string $url): string
    {
        return $this->actingAs($user)->withSession(['tenant_school_id' => $this->school->id])->get($url)->assertOk()->getContent();
    }

    private function between(string $html, string $start, string $end): string
    {
        $from = strpos($html, $start);
        $this->assertNotFalse($from, "{$start} is missing");

        return substr($html, $from, strpos($html, $end, $from) - $from);
    }

    public function test_parents_get_buttons_for_their_own_pages(): void
    {
        $user = User::factory()->create(['school_id' => $this->school->id, 'phone' => '0754123456', 'password' => Hash::make('mtoto2027')]);
        $user->assignRole(Role::findOrCreate('guardian', 'web'));
        Guardian::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'user_id' => $user->id, 'first_name' => 'Rehema', 'last_name' => 'Mussa',
            'relation_to_student' => 'Mother', 'phone' => '0754123456',
        ]);

        $html = $this->open($user, route('guardian.dashboard'));
        $bar = $this->between($html, '<nav class="mm-bar', '</nav>');
        $panel = $this->between($html, '<div id="mm-panel"', '<div class="mm-level" data-mm-results');

        $this->assertStringContainsString('href="' . route('guardian.dashboard') . '" class="mm-bar-btn active"', $bar);
        foreach (['Home', 'Fees', 'Notices', 'Suggestions', 'Menu'] as $i => $label) {
            $this->assertStringContainsString("<span>{$label}</span>", $bar);
        }
        $this->assertStringContainsString(route('guardian.fees'), $bar);
        $this->assertStringContainsString('Change Password', $panel);
        $this->assertStringContainsString('Log out', $panel);
        $this->assertStringNotContainsString('Treasurer Office', $html);
        $this->assertStringNotContainsString('data-mm-search', $html); // a short menu needs no search box
    }

    public function test_staff_see_only_buttons_they_may_open(): void
    {
        $teacher = User::factory()->create(['school_id' => $this->school->id]);
        $teacher->givePermissionTo(Permission::findOrCreate('view marks', 'web'));
        Permission::findOrCreate('view bills', 'web');
        Permission::findOrCreate('verify payments', 'web');

        $html = $this->open($teacher, route('notices.index'));
        $bar = $this->between($html, '<nav class="mm-bar', '</nav>');

        $this->assertStringContainsString('href="' . url('dashboard') . '"', $bar);
        $this->assertStringContainsString('<span>Marks</span>', $bar);
        $this->assertStringContainsString('href="' . route('notices.index') . '" class="mm-bar-btn active"', $bar);
        $this->assertStringNotContainsString('Verify', $bar);
        $this->assertStringContainsString(url('marks'), $html);
        $this->assertStringNotContainsString(route('finance.bills.index'), $html);
        $this->assertStringNotContainsString(route('finance.payments.review'), $html);
    }

    public function test_the_menu_skips_hidden_items_and_single_item_screens(): void
    {
        $menu = MobileMenu::build([
            'MAIN NAVIGATION',
            ['text' => 'Dashboard', 'href' => url('dashboard'), 'icon' => 'fas fa-tachometer-alt', 'active' => true],
            ['text' => 'Secret', 'href' => url('secret'), 'restricted' => true],
            ['text' => 'Academic', 'href' => '#', 'icon' => 'fas fa-book', 'submenu' => [
                ['text' => 'Assessment', 'href' => '#', 'submenu' => [
                    ['text' => 'Marks', 'href' => url('marks'), 'icon' => 'fas fa-pen'],
                    ['text' => 'Exams', 'href' => url('exams')],
                ]],
            ]],
            ['text' => 'Notice Board', 'href' => '#', 'icon' => 'fas fa-bullhorn', 'submenu' => [
                ['text' => 'View Notices', 'href' => url('notices')],
                ['text' => 'Post Notice', 'href' => url('notices/create'), 'restricted' => true],
            ]],
            ['text' => 'Library', 'href' => '#', 'submenu' => [['text' => 'Books', 'href' => url('books'), 'restricted' => true]]],
        ], [
            ['url' => 'dashboard', 'label' => 'Dash'],
            ['url' => 'secret', 'label' => 'Secret'],
            ['url' => 'notices', 'label' => 'Notices'],
            ['url' => 'marks', 'label' => 'Marks'],
            ['url' => 'exams', 'label' => 'Exams'],
            ['url' => 'books', 'label' => 'Books'],
        ]);

        $this->assertSame(['Dashboard', 'Academic', 'Notice Board'], array_column($menu['tree'], 'text'));
        $this->assertSame(url('dashboard'), $menu['home']['href']);

        // Academic holds only Assessment, so its button opens Assessment's buttons at once.
        [$dashboard, $academic, $notices] = $menu['tree'];
        $this->assertSame(['Marks', 'Exams'], array_column($academic['children'], 'text'));
        $this->assertSame('Academic › Assessment', $academic['children'][0]['trail']);
        $this->assertSame(['Academic'], array_column($menu['sections'], 'text'));

        // Notice Board holds one page the person may open: the button is that page.
        $this->assertSame(url('notices'), $notices['href']);
        $this->assertSame('View Notices', $notices['sub']);

        // Shortcuts: never Home again, never a hidden page, at most three.
        $this->assertSame(['Notices', 'Marks', 'Exams'], array_column($menu['shortcuts'], 'label'));
        $this->assertSame(['Dashboard', 'Marks', 'Exams', 'Notice Board'], array_column($menu['links'], 'text'));
    }

    public function test_signed_out_pages_have_no_phone_menu(): void
    {
        $this->get(route('login'))->assertOk()->assertDontSee('mm-bar', false);
    }
}
