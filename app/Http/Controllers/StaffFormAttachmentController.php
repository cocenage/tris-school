<?php

namespace App\Http\Controllers;

use App\Models\FeedbackSuggestion;
use App\Models\SalaryQuestion;
use App\Models\ScheduleQuestion;
use App\Services\Forms\FeedbackSuggestionDecisionService;
use App\Services\Forms\SalaryQuestionDecisionService;
use App\Services\Forms\ScheduleQuestionDecisionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StaffFormAttachmentController extends Controller
{
    public function __invoke(Request $request, string $kind, int $questionId, int $index): StreamedResponse
    {
        [$model, $service] = match ($kind) {
            'salary' => [SalaryQuestion::class, SalaryQuestionDecisionService::class],
            'schedule' => [ScheduleQuestion::class, ScheduleQuestionDecisionService::class],
            'feedback' => [FeedbackSuggestion::class, FeedbackSuggestionDecisionService::class],
            default => abort(404),
        };
        $question = $model::query()->findOrFail($questionId);
        $actor = $request->user();
        abort_unless($actor && $actor->is_active === true && $actor->isApproved()
            && ((int) $actor->id === (int) $question->user_id || app($service)->canReview($actor)), 403);
        $file = $question->attachments[$index] ?? null;
        $path = (string) ($file['path'] ?? '');
        abort_unless($file && str_starts_with($path, 'staff-forms/'.$kind.'/')
            && ! str_contains($path, '..') && ! str_contains($path, '\\') && Storage::disk('public')->exists($path), 404);
        $name = basename(str_replace('\\', '/', (string) ($file['name'] ?? basename($path))));
        $name = preg_replace('/[\x00-\x1f\x7f]/', '', $name) ?: 'attachment';
        return Storage::disk('public')->download($path, $name, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
