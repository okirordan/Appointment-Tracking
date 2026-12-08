<?php

namespace App\Http\Controllers;

use App\Services\HeroImage;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the home page hero image to signed-in users. The URL carries the
 * file's random name as a version, so the response can be cached for a long
 * time.
 */
class HeroImageController extends Controller
{
    public function __invoke(HeroImage $image): StreamedResponse
    {
        $path = $image->path();
        abort_if($path === null, 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
