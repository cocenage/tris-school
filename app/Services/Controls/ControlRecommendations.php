<?php

namespace App\Services\Controls;

use App\Models\ControlRecommendationDraft;
use App\Models\ControlResponse;
use App\Models\ControlRecommendationMedia;
use App\Models\User;
use App\Services\RolePreviewContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class ControlRecommendations
{
    public function canEdit(?User $actor, ControlResponse $response): bool
    {
        return $actor !== null && $actor->isApproved() && $actor->is_active
            && ! app(RolePreviewContext::class)->isActive()
            && $response->status === ControlResponse::STATUS_SENT
            && ($actor->role === 'admin'
                || ($actor->role === 'supervisor' && (int) $actor->id === (int) $response->supervisor_id));
    }

    /** Called only by a successful control submission, inside its transaction. */
    public function deferOnCompletion(ControlResponse $response, string $body): void
    {
        ControlRecommendationDraft::query()->firstOrCreate(
            ['control_response_id' => $response->id],
            ['body' => trim($body)],
        );
    }

    public function notifyPublished(ControlResponse $response): void
    {
        if (filled($response->comment)
            && Schema::hasColumn('control_completion_notifications', 'kind')) {
            app(ControlCompletionNotificationService::class)->queueFor($response, 'recommendations');
        }
    }

    public function pending(User $actor): Collection
    {
        if (! $actor->isApproved() || ! $actor->is_active
            || ! in_array($actor->role, ['supervisor', 'admin'], true)
            || app(RolePreviewContext::class)->isActive()
            || ! Schema::hasTable('control_recommendation_drafts')) {
            return collect();
        }

        return ControlRecommendationDraft::query()
            ->whereHas('response', fn ($query) => $query
                ->where('supervisor_id', $actor->id)
                ->where('status', ControlResponse::STATUS_SENT))
            ->with(['response.cleaner', 'response.apartment'])
            ->orderBy('created_at')->orderBy('id')->get();
    }

    public function draft(User $actor, ControlResponse $response): ?ControlRecommendationDraft
    {
        abort_unless($this->canEdit($actor, $response), 403);

        return ControlRecommendationDraft::query()
            ->where('control_response_id', $response->id)->first();
    }

    public function media(ControlResponse $response, bool $includeDraft = false): array
    {
        if (! Schema::hasTable('control_recommendation_media')) {
            return [];
        }

        return ControlRecommendationMedia::query()->where('control_response_id', $response->id)
            ->when(! $includeDraft, fn ($query) => $query->whereNotNull('published_at'))
            ->orderBy('id')->get()->map(fn ($media) => [
                'id' => $media->id,
                'name' => $media->original_name,
                'mime' => $media->mime,
                'published' => $media->published_at !== null,
                'url' => route('control-recommendations.media.show', [$response->id, $media->id], false),
                'delete_url' => $media->published_at ? null : route('control-recommendations.media.destroy', [$response->id, $media->id], false),
            ])->all();
    }

    public function save(User $actor, ControlResponse $response, string $body, bool $publish): void
    {
        $body = trim($body);
        if (mb_strlen($body) > 2000 || ($publish && $body === '')) {
            throw ValidationException::withMessages([
                'recommendations' => 'Для публикации заполните рекомендации (до 2000 символов).',
            ]);
        }

        DB::transaction(function () use ($actor, $response, $body, $publish): void {
            $locked = ControlResponse::query()->whereKey($response->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canEdit($actor, $locked), 403);
            if ($publish) {
                // Keep the published value in the existing result field. A private draft
                // never replaces this value until explicit publication.
                $locked->forceFill(['comment' => $body])->save();
                if (Schema::hasTable('control_recommendation_media')) {
                    ControlRecommendationMedia::query()->where('control_response_id', $locked->id)->whereNull('published_at')
                        ->update(['published_at' => now()]);
                }
                ControlRecommendationDraft::query()->where('control_response_id', $locked->id)->delete();
                $this->notifyPublished($locked);
            } else {
                ControlRecommendationDraft::query()->updateOrCreate(
                    ['control_response_id' => $locked->id],
                    ['body' => $body],
                );
            }
        });
    }
}
