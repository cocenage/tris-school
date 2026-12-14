<?php

namespace App\Http\Controllers;

use App\Models\AndroidRelease;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class AndroidDownloadController extends Controller
{
    private function legacyApk(): ?string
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
        $release = AndroidRelease::current();
        $path = $release ? Storage::disk('local')->path($release->apk) : $this->legacyApk();
        $size = $path && is_file($path) && is_readable($path) ? filesize($path) : false;
        $available = $size > 0 && (! $release || $size === (int) $release->bytes);

        return response()->view($release ? 'downloads.published' : 'downloads.academy', [
            'available' => $available,
            'sizeMb' => $available ? round($size / 1048576, 1) : null,
            'version' => $release?->version ?? (string) config('android_download.version'),
            'release' => $available ? $release : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function download(): BinaryFileResponse
    {
        if ($release = AndroidRelease::current()) {
            return $release->apkResponse();
        }

        $path = $this->legacyApk();
        abort_unless($path !== null, 404);

        return response()->download($path, 'TRIS-Academy.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function image(int $index): BinaryFileResponse
    {
        $release = AndroidRelease::current();
        $image = $release?->images[$index] ?? null;
        abort_unless(is_string($image), 404);
        $path = Storage::disk('local')->path($image);
        abort_unless(is_file($path) && is_readable($path), 404);

        return response()->file($path, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
