<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\LoginPhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LoginPhotoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_login_page_shows_the_plain_panel_until_a_photo_is_set(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('loginPhotoUrl', null));

        $this->get(route('branding.login-photo'))->assertNotFound();
    }

    public function test_admin_uploads_a_photo_that_guests_see_on_the_login_page(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();

        $this->actingAs($admin)
            ->post(route('admin.settings.login-photo.update'), ['photo' => UploadedFile::fake()->image('ministry.jpg', 1600, 1000)])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $path = Setting::value(LoginPhoto::SETTING);
        Storage::disk('local')->assertExists($path);
        $this->assertDatabaseHas('audit_logs', ['category' => 'settings', 'action' => 'Changed the login page photo']);

        auth()->logout();
        $url = null;
        $this->get(route('login'))
            ->assertInertia(function (Assert $page) use (&$url) {
                $page->where('loginPhotoUrl', function ($value) use (&$url) {
                    $url = $value;

                    return is_string($value) && str_contains($value, '/branding/login-photo?v=');
                });
            });

        $this->get($url)
            ->assertOk()
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
    }

    public function test_replacing_the_photo_deletes_the_old_file_and_removing_it_restores_the_default(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();
        $this->actingAs($admin)->post(route('admin.settings.login-photo.update'), ['photo' => UploadedFile::fake()->image('first.jpg', 1200, 800)]);
        $first = Setting::value(LoginPhoto::SETTING);

        $this->actingAs($admin)->post(route('admin.settings.login-photo.update'), ['photo' => UploadedFile::fake()->image('second.png', 1200, 800)]);
        $second = Setting::value(LoginPhoto::SETTING);

        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);

        $this->actingAs($admin)->delete(route('admin.settings.login-photo.destroy'))->assertSessionHas('success');

        Storage::disk('local')->assertMissing($second);
        $this->assertNull(Setting::value(LoginPhoto::SETTING));
        $this->assertNull(app(LoginPhoto::class)->url());
    }

    public function test_only_suitable_images_are_accepted(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();

        $this->actingAs($admin)
            ->post(route('admin.settings.login-photo.update'), ['photo' => UploadedFile::fake()->image('tiny.jpg', 400, 300)])
            ->assertSessionHasErrors(['photo' => 'The photo must be at least 800 × 600 pixels.']);

        $this->actingAs($admin)
            ->post(route('admin.settings.login-photo.update'), ['photo' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml')])
            ->assertSessionHasErrors('photo');

        $this->actingAs($admin)
            ->post(route('admin.settings.login-photo.update'), ['photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('photo');

        $this->assertNull(Setting::value(LoginPhoto::SETTING));
    }

    public function test_non_admins_cannot_change_the_photo(): void
    {
        $officer = User::factory()->role(Role::Officer)->create();

        $this->actingAs($officer)
            ->post(route('admin.settings.login-photo.update'), ['photo' => UploadedFile::fake()->image('ministry.jpg', 1600, 1000)])
            ->assertForbidden();
        $this->actingAs($officer)->delete(route('admin.settings.login-photo.destroy'))->assertForbidden();

        $this->assertNull(Setting::value(LoginPhoto::SETTING));
    }

    public function test_settings_page_receives_the_current_photo(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();

        $this->actingAs($admin)->get(route('admin.settings.index'))
            ->assertInertia(fn (Assert $page) => $page->component('admin/settings')->where('loginPhotoUrl', null));
    }
}
