<?php

namespace App\Http\Controllers;

use App\Models\Coaching;
use App\Models\CoachingMedia;
use App\Services\RolePreviewContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CoachingMediaController extends Controller
{
    private function authorizeManager(Request $request): int
    {
        abort_unless($request->user()?->is_active && $request->user()->canViewAllStaffActivity()
            && ! app(RolePreviewContext::class)->isActive(), 403);

        return (int) $request->user()->id;
    }

    private function drafts(int $user, string $batch)
    {
        return CoachingMedia::query()->where('uploader_id', $user)->where('batch', $batch)->whereNull('coaching_id');
    }

    private function listing(int $user, string $batch): array
    {
        return $this->drafts($user, $batch)->orderBy('id')->get()->map(fn ($media) => [
            'id' => $media->id, 'name' => $media->original_name, 'mime' => $media->mime,
            'complete' => $media->complete(),
            'url' => $media->complete() ? route('coaching-media.draft.show', [$batch, $media->id], false) : null,
            'delete_url' => route('coaching-media.draft.destroy', [$batch, $media->id], false),
        ])->all();
    }

    public function index(Request $request, string $batch)
    {
        $user = $this->authorizeManager($request);

        return response()->json(['media' => $this->listing($user, $batch)])->header('Cache-Control', 'private, no-store');
    }

    public function chunk(Request $request, string $batch, string $upload, int $index)
    {
        $user = $this->authorizeManager($request);
        $chunk = 512 * 1024;
        $total = filter_var($request->header('X-Upload-Size'), FILTER_VALIDATE_INT);
        abort_unless($total !== false && $total >= 1 && $total <= 32 * 1024 * 1024
            && $index >= 0 && $index < (int) ceil($total / $chunk), 422);
        abort_if((int) $request->header('Content-Length', 0) > $chunk, 413);
        $bytes = $request->getContent();
        abort_unless(strlen($bytes) === min($chunk, $total - $index * $chunk), 422);
        $disk = Storage::disk('local');

        $complete = DB::transaction(function () use ($user, $batch, $upload, $index, $chunk, $total, $bytes, $request, $disk) {
            // Same lock as the form's save: attachments cannot be claimed while writing.
            DB::table('users')->where('id', $user)->lockForUpdate()->first();
            $media = $this->drafts($user, $batch)->where('upload_id', $upload)->first();
            if (! $media) {
                abort_unless($index === 0, 409);
                // Old abandoned forms are never published. Remove only this uploader's stale drafts.
                foreach (CoachingMedia::query()->where('uploader_id', $user)->whereNull('coaching_id')
                    ->where('updated_at', '<', now()->subDay())->get() as $stale) {
                    $disk->delete($stale->path);
                    $stale->delete();
                }
                if ($this->drafts($user, $batch)->count() >= 10
                    || CoachingMedia::query()->where('uploader_id', $user)->whereNull('coaching_id')->count() >= 40) {
                    throw ValidationException::withMessages(['file' => 'Достигнут лимит вложений. Удалите лишние материалы.']);
                }
                $media = CoachingMedia::query()->create([
                    'uploader_id' => $user, 'batch' => $batch, 'upload_id' => $upload,
                    'path' => 'coaching-media/'.$user.'/'.$batch.'/'.$upload.'.bin',
                    'original_name' => mb_substr(basename(str_replace('\\', '/', rawurldecode((string) $request->header('X-Upload-Name', 'Материал')))), 0, 240),
                    'size' => $total, 'received_size' => 0,
                ]);
            }
            abort_unless((int) $media->size === $total, 409);
            $path = $disk->path($media->path);
            $offset = $index * $chunk;
            // Accept identical replay when the previous acknowledgement was lost.
            if ((int) $media->received_size >= $offset + strlen($bytes)) {
                abort_unless(is_file($path) && file_get_contents($path, false, null, $offset, strlen($bytes)) === $bytes, 409);
                return $media->complete();
            }
            abort_unless((int) $media->received_size === $offset, 409);
            $disk->makeDirectory(dirname($media->path));
            clearstatcache(true, $path);
            if ($offset === 0 && is_file($path)) {
                $disk->delete($media->path);
            }
            abort_unless($offset === 0 || (is_file($path) && filesize($path) === $offset), 409);
            if (file_put_contents($path, $bytes, FILE_APPEND | LOCK_EX) !== strlen($bytes)) {
                throw ValidationException::withMessages(['file' => 'Не удалось сохранить файл.']);
            }
            $received = $offset + strlen($bytes);
            $mime = null;
            if ($received === $total) {
                $mime = (new \Symfony\Component\HttpFoundation\File\File($path))->getMimeType();
                if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'video/mp4', 'video/quicktime', 'video/webm'], true)) {
                    // Persist the failed item so it can be removed from the form.
                    $media->update(['received_size' => $received]);
                    return false;
                }
            }
            $media->update(['received_size' => $received, 'mime' => $mime]);
            return $media->complete();
        });
        if ($index === (int) ceil($total / $chunk) - 1 && ! $complete) {
            throw ValidationException::withMessages(['file' => 'Неподдерживаемый формат. Удалите файл и выберите другой.']);
        }

        return response()->json(['complete' => $complete, 'media' => $complete ? $this->listing($user, $batch) : []])
            ->header('Cache-Control', 'private, no-store');
    }

    public function draftShow(Request $request, string $batch, int $media)
    {
        $user = $this->authorizeManager($request);
        return $this->file($this->drafts($user, $batch)->findOrFail($media), $request->boolean('download'));
    }

    public function destroy(Request $request, string $batch, int $media)
    {
        $user = $this->authorizeManager($request);
        DB::transaction(function () use ($user, $batch, $media): void {
            DB::table('users')->where('id', $user)->lockForUpdate()->first();
            $record = $this->drafts($user, $batch)->findOrFail($media);
            Storage::disk('local')->delete($record->path);
            $record->delete();
        });
        return response()->json(['media' => $this->listing($user, $batch)])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, Coaching $coaching, CoachingMedia $media)
    {
        $this->authorizeManager($request);
        abort_unless((int) $media->coaching_id === (int) $coaching->id, 404);
        return $this->file($media, $request->boolean('download'));
    }

    private function file(CoachingMedia $media, bool $download)
    {
        $disk = Storage::disk('local');
        abort_unless($media->complete() && str_starts_with($media->path, 'coaching-media/') && $disk->exists($media->path), 404);
        if ($download) {
            $name = basename(str_replace(chr(92), '/', (string) $media->original_name));
            $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?: 'attachment';

            return response()->download($disk->path($media->path), $name, [
                'Content-Type' => $media->mime,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return response()->file($disk->path($media->path), [
            'Content-Type' => $media->mime, 'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
