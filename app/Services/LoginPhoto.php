<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The optional photo shown beside the sign-in form (Settings → Login page).
 *
 * The file lives on the private local disk and is served by a public route,
 * so it works without a storage symlink. Every upload gets a new random file
 * name, which doubles as the cache-busting version in the URL.
 */
class LoginPhoto
{
    public const SETTING = 'login_photo_path';

    private const DIRECTORY = 'branding';

    public function path(): ?string
    {
        $path = Setting::value(self::SETTING);

        return $path !== null && Storage::disk('local')->exists($path) ? $path : null;
    }

    /** Public URL of the current photo, or null when none is set. */
    public function url(): ?string
    {
        $path = $this->path();

        return $path === null ? null : route('branding.login-photo', ['v' => pathinfo($path, PATHINFO_FILENAME)]);
    }

    /** Store a new photo and delete the one it replaces. */
    public function replace(UploadedFile $file): string
    {
        $previous = Setting::value(self::SETTING);
        $path = $file->store(self::DIRECTORY, 'local');
        Setting::put(self::SETTING, $path);
        $this->delete($previous);

        return $path;
    }

    /** Go back to the default (no photo). */
    public function remove(): void
    {
        $this->delete(Setting::value(self::SETTING));
        Setting::put(self::SETTING, null);
    }

    private function delete(?string $path): void
    {
        // Only ever delete inside the branding folder.
        if ($path !== null && str_starts_with($path, self::DIRECTORY.'/')) {
            Storage::disk('local')->delete($path);
        }
    }
}
