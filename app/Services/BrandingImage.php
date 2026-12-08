<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * An optional branding image set in Settings (the login page photo, the home
 * page hero image).
 *
 * The file lives on the private local disk and is served by a public route,
 * so it works without a storage symlink. Every upload gets a new random file
 * name, which doubles as the cache-busting version in the URL.
 */
abstract class BrandingImage
{
    private const DIRECTORY = 'branding';

    /** The settings key that holds the stored file path. */
    abstract protected function settingKey(): string;

    /** The named route that serves the image. */
    abstract protected function routeName(): string;

    /** Extra route parameters, for images that come in several kinds. */
    protected function routeParameters(): array
    {
        return [];
    }

    public function path(): ?string
    {
        $path = Setting::value($this->settingKey());

        return $path !== null && Storage::disk('local')->exists($path) ? $path : null;
    }

    /** Public URL of the current image, or null when none is set. */
    public function url(): ?string
    {
        $path = $this->path();

        return $path === null ? null : route($this->routeName(), [...$this->routeParameters(), 'v' => pathinfo($path, PATHINFO_FILENAME)]);
    }

    /** Store a new image and delete the one it replaces. */
    public function replace(UploadedFile $file): string
    {
        $previous = Setting::value($this->settingKey());
        $path = $file->store(self::DIRECTORY, 'local');
        Setting::put($this->settingKey(), $path);
        $this->delete($previous);

        return $path;
    }

    /** Go back to the default (no image). */
    public function remove(): void
    {
        $this->delete(Setting::value($this->settingKey()));
        Setting::put($this->settingKey(), null);
    }

    private function delete(?string $path): void
    {
        // Only ever delete inside the branding folder.
        if ($path !== null && str_starts_with($path, self::DIRECTORY.'/')) {
            Storage::disk('local')->delete($path);
        }
    }
}
