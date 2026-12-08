<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\DashboardImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function picture(string $name = 'office.jpg', int $width = 1200, int $height = 600): UploadedFile
    {
        return UploadedFile::fake()->image($name, $width, $height);
    }

    private function admin(): User
    {
        return User::factory()->role(Role::Sysadmin)->create();
    }

    public function test_every_dashboard_keeps_its_drawing_until_a_picture_is_set(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('branding.dashboard_images', array_fill_keys(array_keys(DashboardImage::DASHBOARDS), null)));
        $this->actingAs($admin)->get(route('branding.dashboard-image', 'admin'))->assertNotFound();
    }

    public function test_admin_uploads_a_picture_for_one_dashboard_only(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.settings.dashboard-image.update', 'admin'), ['image' => $this->picture()])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Admin Dashboard picture updated.');

        $path = Setting::value('dashboard_image_path.admin');
        Storage::disk('local')->assertExists($path);
        $this->assertDatabaseHas('audit_logs', ['category' => 'settings', 'action' => 'Changed the Admin Dashboard picture']);

        $url = null;
        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertInertia(function (Assert $page) use (&$url) {
                $page->where('branding.dashboard_images.admin', function ($value) use (&$url) {
                    $url = $value;

                    return is_string($value) && str_contains($value, '/branding/dashboard-image/admin?v=');
                })->where('branding.dashboard_images.officer', null);
            });

        $this->actingAs($admin)->get($url)
            ->assertOk()
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, private');
    }

    public function test_replacing_deletes_the_old_file_and_removing_restores_the_drawing(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.settings.dashboard-image.update', 'executive'), ['image' => $this->picture('first.jpg')]);
        $first = Setting::value('dashboard_image_path.executive');
        $this->actingAs($admin)->post(route('admin.settings.dashboard-image.update', 'executive'), ['image' => $this->picture('second.png')]);
        $second = Setting::value('dashboard_image_path.executive');

        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);

        $this->actingAs($admin)->delete(route('admin.settings.dashboard-image.destroy', 'executive'))
            ->assertSessionHas('success', 'Executive Dashboard picture removed.');

        Storage::disk('local')->assertMissing($second);
        $this->assertNull(DashboardImage::for('executive')->url());
        $this->assertDatabaseHas('audit_logs', ['category' => 'settings', 'action' => 'Removed the Executive Dashboard picture']);
    }

    public function test_only_suitable_pictures_and_known_dashboards_are_accepted(): void
    {
        $admin = $this->admin();
        $update = route('admin.settings.dashboard-image.update', 'officer');

        $this->actingAs($admin)->post($update, ['image' => $this->picture('small.jpg', 400, 200)])
            ->assertSessionHasErrors(['image' => 'The picture must be at least 600 × 300 pixels.']);
        $this->actingAs($admin)->post($update, ['image' => UploadedFile::fake()->create('art.svg', 10, 'image/svg+xml')])
            ->assertSessionHasErrors('image');
        $this->actingAs($admin)->post($update, ['image' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('image');
        $this->actingAs($admin)->post($update, ['image' => $this->picture()->size(6000)])
            ->assertSessionHasErrors(['image' => 'The picture must be 5 MB or smaller.']);
        $this->assertNull(Setting::value('dashboard_image_path.officer'));

        $this->actingAs($admin)->post('/admin/settings/dashboard-images/unknown', ['image' => $this->picture()])->assertNotFound();
        $this->actingAs($admin)->get('/branding/dashboard-image/unknown')->assertNotFound();
    }

    public function test_non_admins_cannot_change_pictures_and_guests_cannot_fetch_them(): void
    {
        $this->actingAs($this->admin())->post(route('admin.settings.dashboard-image.update', 'officer'), ['image' => $this->picture()]);
        $officer = User::factory()->role(Role::Officer)->create();

        $this->actingAs($officer)->post(route('admin.settings.dashboard-image.update', 'officer'), ['image' => $this->picture('mine.jpg')])->assertForbidden();
        $this->actingAs($officer)->delete(route('admin.settings.dashboard-image.destroy', 'officer'))->assertForbidden();
        $this->assertNotNull(DashboardImage::for('officer')->url());

        // Signed-in staff see the picture; guests are sent to sign in.
        $this->actingAs($officer)->get(route('branding.dashboard-image', 'officer'))->assertOk();
        auth()->logout();
        $this->get(route('branding.dashboard-image', 'officer'))->assertRedirect(route('login'));
    }

    public function test_settings_page_lists_every_dashboard_with_its_current_picture(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.settings.dashboard-image.update', 'department'), ['image' => $this->picture()]);

        $this->actingAs($admin)->get(route('admin.settings.index'))
            ->assertInertia(fn (Assert $page) => $page->component('admin/settings')
                ->has('dashboardImages', 5)
                ->where('dashboardImages.0', ['key' => 'secretary-office', 'label' => 'Secretary Office', 'url' => null])
                ->where('dashboardImages.3.key', 'department')
                ->where('dashboardImages.3.url', fn ($value) => is_string($value) && str_contains($value, '/branding/dashboard-image/department?v=')));
    }
}
