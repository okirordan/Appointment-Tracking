<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BasicNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_routes_without_a_mode_parameter_open_in_basic_mode(): void
    {
        $user = User::factory()->role(Role::Secretary)->create();

        foreach (['/home', '/incoming-mail', '/outgoing-mail'] as $url) {
            $this->actingAs($user)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('mail/index')
                ->where('mailMode', 'basic'));
        }
    }

    public function test_legacy_full_mode_still_works_when_requested(): void
    {
        $user = User::factory()->role(Role::Ps)->create();

        $this->actingAs($user)->get('/incoming-mail?mode=full')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('mailMode', 'full'));
        $this->get('/incoming-mail?mode=basic')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('mailMode', 'basic'));
    }

    public function test_ememo_items_open_coming_soon_pages(): void
    {
        $this->withoutVite();
        $user = User::factory()->role(Role::Secretary)->create();
        $pages = [
            'ememo.create' => ['/ememo/create', 'create', 'Create Memo'],
            'ememo.dashboard' => ['/ememo/dashboard', 'dashboard', 'Memo Dashboard'],
        ];

        foreach ($pages as $name => [$path, $page, $title]) {
            $this->assertSame(url($path), route($name));
            $this->actingAs($user)->get(route($name, ['mode' => 'basic']))->assertOk()
                ->assertInertia(fn (Assert $inertia) => $inertia
                    ->component('ememo/coming-soon')
                    ->where('page', $page)
                    ->where('title', $title));
        }
    }

    public function test_ememo_pages_require_sign_in(): void
    {
        $this->get('/ememo/dashboard')->assertRedirect(route('login'));
        // The retired placeholders are gone; nothing links to them.
        $this->actingAs(User::factory()->role(Role::Secretary)->create())->get('/ememo/inbox')->assertNotFound();
    }

    public function test_officers_without_mail_access_get_the_same_basic_home_without_mail_features(): void
    {
        $this->withoutVite();
        $officer = User::factory()->role(Role::Officer)->create();

        $this->actingAs($officer)->get('/home')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('basic-home')
            ->where('mailMode', 'basic')
            ->where('basicFeatures.mail', false)
            ->where('basicFeatures.ememo', true));

        // Their search still runs, scoped to what they may see.
        $this->get('/home?type=all&q=curriculum')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('basic-home')
            ->where('q', 'curriculum')
            ->has('results'));

        // The legacy Full home stays reachable only when asked for.
        $this->get('/home?mode=full')->assertOk()->assertInertia(fn (Assert $page) => $page->component('home'));
    }

    public function test_secretaries_keep_the_mail_home_with_mail_features(): void
    {
        $secretary = User::factory()->role(Role::Secretary)->create();

        $this->actingAs($secretary)->get('/home')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('mail/index')
            ->where('basicFeatures.mail', true)
            ->where('basicFeatures.ememo', true));
    }

    public function test_memo_search_from_home_lands_on_the_memo_dashboard(): void
    {
        $this->withoutVite();
        $officer = User::factory()->role(Role::Officer)->create();

        $this->actingAs($officer)->get(route('ememo.dashboard', ['q' => '  budget circular  ', 'mode' => 'basic']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ememo/coming-soon')
                ->where('page', 'dashboard')
                ->where('query', 'budget circular'));
        $this->get(route('ememo.dashboard'))->assertInertia(fn (Assert $page) => $page->where('query', null));
    }
}
