<?php

namespace App\Http\Controllers;

use App\Models\ControlRecommendationDraft;
use App\Models\ControlRecommendationMedia;
use App\Models\ControlResponse;
use App\Services\Controls\ControlRecommendations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ControlRecommendationMediaController extends Controller
{
    public function index(Request $request, ControlResponse $controlResponse, ControlRecommendations $service)
    {
        abort_unless($service->canEdit($request->user(), $controlResponse), 403);

        return response()->json([
            'media' => $service->media($controlResponse, true),
            'body' => $service->draft($request->user(), $controlResponse)?->body ?? (string) $controlResponse->comment,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, ControlResponse $controlResponse, ControlRecommendations $service)
    {
        abort_unless($service->canEdit($request->user(), $controlResponse), 403);
        $request->validate(['file' => ['required', 'file', 'max:262144',
            'mimetypes:image/jpeg,image/png,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm']]);
        $file = $request->file('file');
        $mime = $file->getMimeType();
        $path = 'control-recommendations/'.$controlResponse->id.'/'.Str::uuid();
        $disk = Storage::disk('local');
        try {
            DB::transaction(function () use ($request, $controlResponse, $service, $file, $mime, $path, $disk): void {
                $locked = ControlResponse::query()->lockForUpdate()->findOrFail($controlResponse->id);
                abort_unless($service->canEdit($request->user(), $locked), 403);
                if (ControlRecommendationMedia::query()->where('control_response_id', $locked->id)->count() >= 10) {
                    throw ValidationException::withMessages(['file' => 'Не более 10 материалов на контроль.']);
                }
                abort_unless(ControlRecommendationDraft::query()->where('control_response_id', $locked->id)->exists(), 409, 'Сначала сохраните черновик.');
                if (! $disk->putFileAs(dirname($path), $file, basename($path))) {
                    throw ValidationException::withMessages(['file' => 'Не удалось сохранить файл.']);
                }
                ControlRecommendationMedia::query()->create([
                    'control_response_id' => $locked->id,
                    'path' => $path,
                    'original_name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 240),
                    'mime' => $mime,
                    'size' => $file->getSize(),
                ]);
            });
        } catch (\Throwable $e) {
            $disk->delete($path);
            throw $e;
        }

        return response()->json(['media' => $service->media($controlResponse, true)])->header('Cache-Control', 'private, no-store');
    }

    // Keep requests below typical reverse-proxy and PHP multipart limits.
    // One staging file per actor/control prevents unbounded concurrent sessions.
    public function chunk(Request $request, ControlResponse $controlResponse, string $upload, int $index, ControlRecommendations $service)
    {
        $actor = $request->user();
        abort_unless($service->canEdit($actor, $controlResponse), 403);
        $chunkSize = 512 * 1024;
        $total = filter_var($request->header('X-Upload-Size'), FILTER_VALIDATE_INT);
        abort_unless($total !== false && $total >= 1 && $total <= 256 * 1024 * 1024
            && $index >= 0 && $index < (int) ceil($total / $chunkSize), 422);
        $expected = min($chunkSize, $total - $index * $chunkSize);
        abort_if((int) $request->header('Content-Length', 0) > $chunkSize, 413);
        $bytes = $request->getContent();
        abort_unless(strlen($bytes) === $expected, 422);
        $disk = Storage::disk('local');
        $directory = 'control-recommendations-staging/'.$controlResponse->id.'/'.$actor->id;
        $staging = $directory.'/'.$upload.'.part';
        $final = null;

        try {
            $complete = DB::transaction(function () use ($actor, $controlResponse, $service, $request, $index, $chunkSize, $total, $bytes, $disk, $directory, $staging, &$final): bool {
                $locked = ControlResponse::query()->lockForUpdate()->findOrFail($controlResponse->id);
                abort_unless($service->canEdit($actor, $locked), 403);
                abort_unless(ControlRecommendationDraft::query()->where('control_response_id', $locked->id)->exists(), 409);
                if (ControlRecommendationMedia::query()->where('control_response_id', $locked->id)->count() >= 10) {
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
                $final = 'control-recommendations/'.$locked->id.'/'.Str::uuid();
                $disk->makeDirectory(dirname($final));
                if (! $disk->move($staging, $final)) {
                    throw ValidationException::withMessages(['file' => 'Не удалось сохранить файл.']);
                }
                ControlRecommendationMedia::query()->create([
                    'control_response_id' => $locked->id,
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

        return response()->json(['complete' => $complete, 'media' => $complete ? $service->media($controlResponse, true) : []])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, ControlResponse $controlResponse, ControlRecommendationMedia $media, ControlRecommendations $service)
    {
        abort_unless((int) $media->control_response_id === (int) $controlResponse->id, 404);
        $actor = $request->user();
        abort_unless($service->canEdit($actor, $controlResponse)
            || ($media->published_at && $actor?->isApproved() && $actor->is_active
                && $controlResponse->status === ControlResponse::STATUS_SENT
                && ((int) $actor->id === (int) $controlResponse->cleaner_id || $actor->canViewAllStaffActivity())), 403);
        $disk = Storage::disk('local');
        abort_unless((str_starts_with($media->path, 'control-recommendations/'.$controlResponse->id.'/') || preg_match('~^control-recommendations/draft-[0-9]+/[a-f0-9-]{36}$~D', $media->path)) && $disk->exists($media->path), 404);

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
            'Content-Type' => $media->mime,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, ControlResponse $controlResponse, ControlRecommendationMedia $media, ControlRecommendations $service)
    {
        abort_unless($service->canEdit($request->user(), $controlResponse), 403);
        abort_unless((int) $media->control_response_id === (int) $controlResponse->id, 404);
        $path = DB::transaction(function () use ($request, $controlResponse, $media, $service) {
            $locked = ControlResponse::query()->lockForUpdate()->findOrFail($controlResponse->id);
            abort_unless($service->canEdit($request->user(), $locked), 403);
            $record = ControlRecommendationMedia::query()->where('control_response_id', $locked->id)->lockForUpdate()->findOrFail($media->id);
            abort_if($record->published_at, 409);
            $path = $record->path;
            $record->delete();

            return $path;
        });
        Storage::disk('local')->delete($path);

        return response()->json(['media' => $service->media($controlResponse, true)])->header('Cache-Control', 'private, no-store');
    }
}
