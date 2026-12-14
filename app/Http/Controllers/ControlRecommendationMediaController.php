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

        return response()->json(['media' => $service->media($controlResponse, true)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, ControlResponse $controlResponse, ControlRecommendations $service)
    {
        abort_unless($service->canEdit($request->user(), $controlResponse), 403);
        $request->validate(['file' => ['required', 'file', 'max:32768',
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

    public function show(Request $request, ControlResponse $controlResponse, ControlRecommendationMedia $media, ControlRecommendations $service)
    {
        abort_unless((int) $media->control_response_id === (int) $controlResponse->id, 404);
        $actor = $request->user();
        abort_unless($service->canEdit($actor, $controlResponse)
            || ($media->published_at && $actor?->isApproved() && $actor->is_active
                && $controlResponse->status === ControlResponse::STATUS_SENT
                && ((int) $actor->id === (int) $controlResponse->cleaner_id || $actor->canViewAllStaffActivity())), 403);
        $disk = Storage::disk('local');
        abort_unless(str_starts_with($media->path, 'control-recommendations/'.$controlResponse->id.'/') && $disk->exists($media->path), 404);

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
