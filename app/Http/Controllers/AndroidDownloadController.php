<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class AndroidDownloadController extends Controller
{
    private function publishedApk(): ?string
    {
        if (! config('android_download.enabled')) {
            return null;
        }

        $path = config('android_download.path');
        if (! is_string($path) || ! is_file($path) || ! is_readable($path)) {
            return null;
        }

        clearstatcache(true, $path);

        return filesize($path) > 0 ? $path : null;
    }

    public function show(): Response
    {
        $path = $this->publishedApk();

        return response()->view('downloads.academy', [
            'available' => $path !== null,
            'sizeMb' => $path !== null ? round(filesize($path) / 1048576, 1) : null,
            'version' => (string) config('android_download.version'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function download(): BinaryFileResponse
    {
        $path = $this->publishedApk();
        abort_unless($path !== null, 404);

        return response()->download($path, 'TRIS-Academy.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
