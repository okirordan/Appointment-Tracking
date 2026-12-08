<?php

namespace App\Http\Controllers;

use App\Services\DashboardImage;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a dashboard hero picture to signed-in users. The URL carries the
 * file's random name as a version, so the response can be cached for a long
 * time.
 */
class DashboardImageController extends Controller
{
    public function __invoke(string $dashboard): StreamedResponse
    {
        $path = DashboardImage::for($dashboard)->path();
        abort_if($path === null, 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
