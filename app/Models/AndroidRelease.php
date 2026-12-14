<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AndroidRelease extends Model
{
    protected $fillable = ['version', 'build', 'released_on', 'notes', 'status', 'apk', 'bytes', 'sha256', 'images'];

    protected function casts(): array
    {
        return ['released_on' => 'date', 'images' => 'array'];
    }

    public static function current(): ?self
    {
        return self::query()->where('status', 'published')
            ->whereDate('released_on', '<=', today())
            ->orderByDesc('build')->first();
    }

    public function apkResponse(): BinaryFileResponse
    {
        $path = Storage::disk('local')->path($this->apk);
        abort_unless(is_file($path) && is_readable($path) && filesize($path) === (int) $this->bytes, 404);

        return response()->download($path, 'TRIS-Academy.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
