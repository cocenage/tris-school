<?php

namespace App\Http\Controllers;

use App\Models\StaffFormAttachmentSync;
use App\Services\Forms\StaffFormAttachmentSyncService as Sync;
use App\Services\RolePreviewContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ManageStaffFormAttachmentsController extends Controller
{
    private function authorizeAdmin(Request $request): void
    {
        $actor = $request->user();
        abort_unless($actor && $actor->is_active === true && $actor->isApproved() && $actor->isAdmin(), 403);
        app(RolePreviewContext::class)->assertWritable();
    }

    public function show(Request $request, string $kind, int $questionId)
    {
        $this->authorizeAdmin($request);
        $model = Sync::model($kind);
        $record = $model::query()->findOrFail($questionId);
        $sync = Sync::find($kind, $questionId);
        abort_unless($sync, 409, 'Старая карточка не поддерживает безопасную синхронизацию вложений.');
        $files = array_values($record->attachments ?? []);
        $resource = match ($kind) {
            'salary' => 'salary-questions', 'schedule' => 'schedule-questions', 'feedback' => 'feedback-suggestions',
        };
        return response()->view('telegram.manage-staff-form-attachments', [
            'kind' => $kind, 'record' => $record, 'sync' => $sync, 'files' => $files,
            'hash' => Sync::manifestHash($files), 'back' => url('/admin/'.$resource.'/'.$record->id.'/edit'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function retry(Request $request, string $kind, int $questionId)
    {
        $this->authorizeAdmin($request);
        $model = Sync::model($kind);
        $model::query()->findOrFail($questionId);
        $sync = Cache::lock(Sync::lockKey($kind, $questionId), 120)->block(5, function () use ($kind, $questionId): StaffFormAttachmentSync {
            $sync = Sync::find($kind, $questionId);
            abort_unless($sync, 409);
            if ($sync->state === 'attention') {
                $sync->update(['state' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'last_error' => null]);
            }
            return $sync;
        });
        app(Sync::class)->schedule($sync);
        return redirect()->route('staff-form.attachments.manage', [$kind, $questionId])
            ->with('status', 'Повторная сверка поставлена в очередь. Неопределённые отправки не повторяются.');
    }

    public function store(Request $request, string $kind, int $questionId)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'hash' => ['required', 'string', 'size:64'],
            'remove' => ['nullable', 'array'],
            'remove.*' => ['integer', 'min:0', 'distinct'],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => ['file', 'max:10240'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        if (mb_strlen(trim($data['reason'])) < 3) {
            throw ValidationException::withMessages(['reason' => 'Укажите причину изменения.']);
        }
        $sync = Cache::lock(Sync::lockKey($kind, $questionId), 120)->block(5, function () use ($request, $data, $kind, $questionId): StaffFormAttachmentSync {
            $stored = [];
            try {
                $sync = DB::transaction(function () use ($request, $data, $kind, $questionId, &$stored): StaffFormAttachmentSync {
                    $model = Sync::model($kind);
                    $record = $model::query()->lockForUpdate()->findOrFail($questionId);
                    $sync = Sync::find($kind, $questionId);
                    abort_unless($sync, 409);
                    $before = array_values($record->attachments ?? []);
                    if (! hash_equals(Sync::manifestHash($before), $data['hash'])) {
                        throw ValidationException::withMessages(['files' => 'Вложения уже изменились. Обновите страницу.']);
                    }
                    $remove = array_map('intval', $data['remove'] ?? []);
                    foreach ($remove as $index) {
                        if (! array_key_exists($index, $before)) {
                            throw ValidationException::withMessages(['files' => 'Неизвестное вложение.']);
                        }
                    }
                    $after = array_values(array_filter($before, fn ($index) => ! in_array($index, $remove, true), ARRAY_FILTER_USE_KEY));
                    foreach ((array) $request->file('files', []) as $file) {
                        $path = $file->store('staff-forms/'.$kind, 'public');
                        if (! is_string($path) || $path === '') {
                            throw new \RuntimeException('Attachment storage failed.');
                        }
                        $stored[] = $path;
                        $after[] = ['name' => $file->getClientOriginalName(), 'path' => $path,
                            'mime' => $file->getMimeType(), 'size' => $file->getSize()];
                    }
                    if ($before === $after) {
                        throw ValidationException::withMessages(['files' => 'Выберите файлы для добавления или удаления.']);
                    }
                    DB::table('staff_form_attachment_changes')->insert([
                        'kind' => $kind, 'request_id' => $questionId, 'actor_id' => $request->user()->id,
                        'reason' => trim($data['reason']), 'before' => json_encode($before, JSON_THROW_ON_ERROR),
                        'after' => json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $record->forceFill(['attachments' => $after])->saveQuietly();
                    $sync->update(['state' => 'pending', 'card_dirty' => true, 'attempts' => 0,
                        'last_error' => null, 'next_attempt_at' => now()]);
                    return $sync;
                });
            } catch (\Throwable $exception) {
                Storage::disk('public')->delete($stored);
                throw $exception;
            }
            return $sync;
        });
        // Originals of removed files are retained for audit. Telegram deletion is separate.
        app(Sync::class)->schedule($sync);

        return redirect()->route('staff-form.attachments.manage', [$kind, $questionId])
            ->with('status', 'Вложения сохранены в Academy. Telegram синхронизируется отдельно.');
    }
}
