<?php

namespace App\Http\Controllers;

use App\Models\ControlDraftRecommendationMedia;
use App\Models\ControlResponseDraft;
use App\Models\User;
use App\Services\RolePreviewContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ControlDraftRecommendationMediaController extends Controller
{
    private function canEdit(?User $actor, ControlResponseDraft $draft): bool
    {
        return $actor && $actor->is_active && $actor->isApproved()
            && in_array($actor->role, ['admin', 'supervisor'], true)
            && (int) $actor->id === (int) $draft->supervisor_id
            && $draft->state === 'active'
            && ! app(RolePreviewContext::class)->isActive();
    }

    private function media(ControlResponseDraft $draft): array
    {
        return ControlDraftRecommendationMedia::query()->where('draft_id', $draft->id)->orderBy('id')->get()->map(fn ($media) => [
            'id' => $media->id, 'name' => $media->original_name, 'mime' => $media->mime,
            'url' => route('control-draft-recommendations.media.show', [$draft->id, $media->id], false),
            'delete_url' => route('control-draft-recommendations.media.destroy', [$draft->id, $media->id], false),
        ])->all();
    }

    public function index(Request $request, ControlResponseDraft $draft)
    {
        abort_unless($this->canEdit($request->user(), $draft), 403);

        return response()->json(['media' => $this->media($draft),
            'partial' => count(Storage::disk('local')->files('control-recommendations-draft-staging/'.$draft->id.'/'.$request->user()->id)) > 0])
            ->header('Cache-Control', 'private, no-store');
    }

    public function chunk(Request $request, ControlResponseDraft $draft, string $upload, int $index)
    {
        $actor = $request->user();
        abort_unless($this->canEdit($actor, $draft), 403);
        $chunkSize = 512 * 1024;
        $total = filter_var($request->header('X-Upload-Size'), FILTER_VALIDATE_INT);
        abort_unless($total !== false && $total >= 1 && $total <= 256 * 1024 * 1024
            && $index >= 0 && $index < (int) ceil($total / $chunkSize), 422);
        $expected = min($chunkSize, $total - $index * $chunkSize);
        abort_if((int) $request->header('Content-Length', 0) > $chunkSize, 413);
        $bytes = $request->getContent();
        abort_unless(strlen($bytes) === $expected, 422);
        $disk = Storage::disk('local');
        $directory = 'control-recommendations-draft-staging/'.$draft->id.'/'.$actor->id;
        $staging = $directory.'/'.$upload.'.part';
        $final = null;

        try {
            $complete = DB::transaction(function () use ($actor, $draft, $request, $index, $chunkSize, $total, $bytes, $disk, $directory, $staging, &$final): bool {
                $locked = ControlResponseDraft::query()->lockForUpdate()->findOrFail($draft->id);
                abort_unless($this->canEdit($actor, $locked), 403);
                if (ControlDraftRecommendationMedia::query()->where('draft_id', $locked->id)->count() >= 10) {
                    throw ValidationException::withMessages(['file' => 'Не более 10 материалов на контроль.']);
                }
                if ($index === 0) {
                    $disk->deleteDirectory($directory);
                    $disk->makeDirectory($directory);
                }
                $path = $disk->path($staging);
                clearstatcache(true, $path);
                abort_unless(($index === 0 && ! is_file($path)) || (is_file($path) && filesize($path) === $index * $chunkSize), 409);
                if (file_put_contents($path, $bytes, FILE_APPEND | LOCK_EX) !== strlen($bytes)) {
                    $disk->delete($staging);
                    throw ValidationException::withMessages(['file' => 'Не удалось сохранить файл.']);
                }
                clearstatcache(true, $path);
                if (filesize($path) < $total) {
                    return false;
                }
                $mime = (new \Symfony\Component\HttpFoundation\File\File($path))->getMimeType();
                if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'video/mp4', 'video/quicktime', 'video/webm'], true)) {
                    $disk->delete($staging);
                    throw ValidationException::withMessages(['file' => 'Неподдерживаемый формат фото или видео.']);
                }
                $final = 'control-recommendations/draft-'.$locked->id.'/'.Str::uuid();
                $disk->makeDirectory(dirname($final));
                if (! $disk->move($staging, $final)) {
                    throw ValidationException::withMessages(['file' => 'Не удалось сохранить файл.']);
                }
                ControlDraftRecommendationMedia::query()->create([
                    'draft_id' => $locked->id,
                    'path' => $final,
                    'original_name' => mb_substr(basename(str_replace('\\', '/', rawurldecode((string) $request->header('X-Upload-Name', 'Материал')))), 0, 240),
                    'mime' => $mime,
                    'size' => $total,
                ]);

                return true;
            });
        } catch (\Throwable $e) {
            if ($final !== null) {
                $disk->delete($final);
            }
            throw $e;
        }

        return response()->json(['complete' => $complete, 'media' => $complete ? $this->media($draft) : []])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, ControlResponseDraft $draft, ControlDraftRecommendationMedia $media)
    {
        abort_unless($this->canEdit($request->user(), $draft), 403);
        abort_unless((int) $media->draft_id === (int) $draft->id, 404);
        $disk = Storage::disk('local');
        abort_unless(str_starts_with($media->path, 'control-recommendations/draft-'.$draft->id.'/') && $disk->exists($media->path), 404);

        if ($request->boolean('download')) {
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

    public function destroy(Request $request, ControlResponseDraft $draft, ControlDraftRecommendationMedia $media)
    {
        $path = DB::transaction(function () use ($request, $draft, $media) {
            $locked = ControlResponseDraft::query()->lockForUpdate()->findOrFail($draft->id);
            abort_unless($this->canEdit($request->user(), $locked), 403);
            $record = ControlDraftRecommendationMedia::query()->where('draft_id', $locked->id)->findOrFail($media->id);
            $path = $record->path;
            $record->delete();
            return $path;
        });
        Storage::disk('local')->delete($path);
        return response()->json(['media' => $this->media($draft)])->header('Cache-Control', 'private, no-store');
    }

    public function discardPartial(Request $request, ControlResponseDraft $draft)
    {
        DB::transaction(function () use ($request, $draft) {
            $locked = ControlResponseDraft::query()->lockForUpdate()->findOrFail($draft->id);
            abort_unless($this->canEdit($request->user(), $locked), 403);
            Storage::disk('local')->deleteDirectory('control-recommendations-draft-staging/'.$draft->id.'/'.$request->user()->id);
        });
        return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
    }
}
