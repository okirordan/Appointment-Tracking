<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\HeroImage;
use App\Services\LoginPhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HeroImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function image(string $name = 'campus.jpg', int $width = 1920, int $height = 640): UploadedFile
    {
        return UploadedFile::fake()->image($name, $width, $height);
    }

    public function test_home_page_keeps_the_plain_hero_until_an_image_is_set(): void
    {
        $officer = User::factory()->role(Role::Officer)->create();

        $this->actingAs($officer)->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('branding.hero_image_url', null));

        $this->actingAs($officer)->get(route('branding.hero-image'))->assertNotFound();
    }

    public function test_admin_uploads_an_image_that_everyone_sees_on_the_home_page(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();

        $this->actingAs($admin)
            ->post(route('admin.settings.hero-image.update'), ['image' => $this->image()])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $path = Setting::value(HeroImage::SETTING);
        Storage::disk('local')->assertExists($path);
        $this->assertDatabaseHas('audit_logs', ['category' => 'settings', 'action' => 'Changed the home page hero image']);

        $officer = User::factory()->role(Role::Officer)->create();
        $url = null;
        $this->actingAs($officer)->get(route('home'))
            ->assertInertia(function (Assert $page) use (&$url) {
                $page->where('branding.hero_image_url', function ($value) use (&$url) {
                    $url = $value;

                    return is_string($value) && str_contains($value, '/branding/hero-image?v=');
                });
            });

        // The Basic layout reads the same shared prop.
        $this->actingAs($officer)->get(route('home', ['mode' => 'basic']))
            ->assertInertia(fn (Assert $page) => $page->where('branding.hero_image_url', $url));

        $this->actingAs($officer)->get($url)
            ->assertOk()
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, private');
    }

    public function test_guests_cannot_fetch_the_image(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();
        $this->actingAs($admin)->post(route('admin.settings.hero-image.update'), ['image' => $this->image()]);
        auth()->logout();

        $this->get(route('branding.hero-image'))->assertRedirect(route('login'));
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('branding.hero_image_url', null));
    }

    public function test_replacing_the_image_deletes_the_old_file_and_removing_it_restores_the_default(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();
        $this->actingAs($admin)->post(route('admin.settings.hero-image.update'), ['image' => $this->image('first.jpg')]);
        $first = Setting::value(HeroImage::SETTING);

        $this->actingAs($admin)->post(route('admin.settings.hero-image.update'), ['image' => $this->image('second.webp')]);
        $second = Setting::value(HeroImage::SETTING);

        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);

        $this->actingAs($admin)->delete(route('admin.settings.hero-image.destroy'))->assertSessionHas('success');

        Storage::disk('local')->assertMissing($second);
        $this->assertNull(Setting::value(HeroImage::SETTING));
        $this->assertNull(app(HeroImage::class)->url());
        $this->assertDatabaseHas('audit_logs', ['category' => 'settings', 'action' => 'Removed the home page hero image']);
        $this->actingAs($admin)->get(route('home'))
            ->assertInertia(fn (Assert $page) => $page->where('branding.hero_image_url', null));
    }

    public function test_the_hero_image_and_login_photo_are_independent(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();
        $this->actingAs($admin)->post(route('admin.settings.login-photo.update'), ['photo' => UploadedFile::fake()->image('login.jpg', 1600, 1000)]);
        $this->actingAs($admin)->post(route('admin.settings.hero-image.update'), ['image' => $this->image()]);

        $this->actingAs($admin)->delete(route('admin.settings.hero-image.destroy'));

        $this->assertNotNull(app(LoginPhoto::class)->url());
        $this->assertNull(app(HeroImage::class)->url());
    }

    public function test_only_suitable_images_are_accepted(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();

        $this->actingAs($admin)
            ->post(route('admin.settings.hero-image.update'), ['image' => $this->image('narrow.jpg', 800, 600)])
            ->assertSessionHasErrors(['image' => 'The image must be at least 1200 × 400 pixels.']);

        $this->actingAs($admin)
            ->post(route('admin.settings.hero-image.update'), ['image' => UploadedFile::fake()->create('banner.svg', 10, 'image/svg+xml')])
            ->assertSessionHasErrors('image');

        $this->actingAs($admin)
            ->post(route('admin.settings.hero-image.update'), ['image' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('image');

        $this->actingAs($admin)
            ->post(route('admin.settings.hero-image.update'), ['image' => UploadedFile::fake()->image('huge.jpg', 1920, 640)->size(6000)])
            ->assertSessionHasErrors(['image' => 'The image must be 5 MB or smaller.']);

        $this->assertNull(Setting::value(HeroImage::SETTING));
    }

    public function test_non_admins_cannot_change_the_image(): void
    {
        $officer = User::factory()->role(Role::Officer)->create();

        $this->actingAs($officer)
            ->post(route('admin.settings.hero-image.update'), ['image' => $this->image()])
            ->assertForbidden();
        $this->actingAs($officer)->delete(route('admin.settings.hero-image.destroy'))->assertForbidden();

        $this->assertNull(Setting::value(HeroImage::SETTING));
    }

    public function test_settings_page_receives_the_current_image(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();

        $this->actingAs($admin)->get(route('admin.settings.index'))
            ->assertInertia(fn (Assert $page) => $page->component('admin/settings')->where('heroImageUrl', null));

        $this->actingAs($admin)->post(route('admin.settings.hero-image.update'), ['image' => $this->image()]);

        $this->actingAs($admin)->get(route('admin.settings.index'))
            ->assertInertia(fn (Assert $page) => $page->where('heroImageUrl', fn ($value) => is_string($value) && str_contains($value, '/branding/hero-image?v=')));
    }
}
