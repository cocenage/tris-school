<?php

namespace App\Console\Commands;

use App\Models\ControlResponseDraft;
use App\Models\FocusV2MediaUpload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class PruneFocusV2MediaUploads extends Command
{
    protected $signature = 'focus-v2:prune-media {--hours=48} {--limit=200}';

    protected $description = 'Remove abandoned Focus V2 upload chunks and unattached media';

    public function handle(): int
    {
        $production = app()->environment('production');
        if (! config('focus-v2.enabled', false)
            || ($production && ! config('focus-v2.production_media_prune', false))) {
            $this->info('Focus V2 cleanup skipped (preview disabled).');

            return self::SUCCESS;
        }

        if ($production && (! Schema::hasTable('focus_v2_media_uploads') || ! Schema::hasTable('control_response_drafts'))) {
            $this->warn('Focus V2 cleanup skipped: migrations are missing.');

            return self::FAILURE;
        }

        $hours = max(24, (int) $this->option('hours'));
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $threshold = now()->subHours($hours);

        $ids = FocusV2MediaUpload::query()
            // Finalized inspections retain their evidence manifest, including
            // failed or cancelled uploads, until an explicit retention policy
            // and review workflow can safely account for every file.
            ->whereNull('control_response_id')
            // In production never expire recoverable active drafts or orphan evidence.
            ->when($production, fn ($query) => $query->whereIn('draft_id', ControlResponseDraft::query()
                ->where('state', 'discarded')->select('id'))
                ->whereIn('status', ['pending', 'ready', 'cancelled']))
            // Sandbox sessions use a seven-day retention policy and are
            // exclusively cleaned by focus-v2:prune-sandbox.
            ->whereNotIn('draft_id', ControlResponseDraft::query()
                ->whereIn('state', ['sandbox', 'sandbox_complete'])->select('id'))
            ->where(function ($query): void {
                $query->whereIn('status', ['pending', 'ready', 'cancelled'])
                    ->orWhere(function ($nested): void {
                        $nested->where('status', 'attached')
                            ->whereNotIn('draft_id', ControlResponseDraft::query()->select('id'));
                    });
            })
            ->where('updated_at', '<', $threshold)
            ->orderBy('updated_at')
            ->limit($limit)
            ->pluck('id');
        $deleted = 0;

        foreach ($ids as $id) {
            try {
                DB::transaction(function () use ($id, $threshold, $production, &$deleted): void {
                    $upload = FocusV2MediaUpload::query()->whereKey($id)->lockForUpdate()->first();
                    if (! $upload || ! in_array($upload->status, ['pending', 'ready', 'cancelled', 'attached'], true)
                        || ! $upload->updated_at?->lt($threshold)) {
                        return;
                    }
                    // Never prune a manifest tied to a completed result.
                    if ($upload->control_response_id !== null) {
                        return;
                    }
                    // Recheck the draft after locking the upload, before deleting files.
                    if ($production && ($upload->status === 'attached'
                        || ControlResponseDraft::query()->whereKey($upload->draft_id)->value('state') !== 'discarded')) {
                        return;
                    }
                    if ($upload->status === 'attached'
                        && ControlResponseDraft::query()->whereKey($upload->draft_id)->exists()) {
                        return;
                    }

                    $disk = Storage::disk('local');
                    $disk->deleteDirectory('focus-v2/uploads/'.$upload->id);
                    $path = (string) $upload->stored_path;
                    if ($upload->status !== 'attached' && $path !== ''
                        && str_starts_with($path, 'controls/'.$upload->control_id.'/')
                        && ! str_contains($path, '..') && ! str_contains($path, '\\')) {
                        $disk->delete($path);
                    }
                    $upload->delete();
                    $deleted++;
                });
            } catch (Throwable $exception) {
                report($exception);
                $this->warn("Could not prune upload {$id}.");
            }
        }

        $this->info("Pruned {$deleted} abandoned Focus V2 upload(s).");

        return self::SUCCESS;
    }
}
