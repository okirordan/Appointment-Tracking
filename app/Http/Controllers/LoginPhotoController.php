<?php

namespace App\Http\Controllers;

use App\Services\LoginPhoto;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the sign-in page photo to guests. The URL carries the file's random
 * name as a version, so the response can be cached for a long time.
 */
class LoginPhotoController extends Controller
{
    public function __invoke(LoginPhoto $photo): StreamedResponse
    {
        $path = $photo->path();
        abort_if($path === null, 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
