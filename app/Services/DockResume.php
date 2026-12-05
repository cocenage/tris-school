<?php

namespace App\Services;

use App\Models\Control;
use App\Models\ControlResponseDraft;
use App\Models\InstructionCategory;
use App\Models\User;
use App\Services\Controls\ControlSchema;

final class DockResume
{
    /** Read the existing authoritative draft; never create or modify one. */
    public function control(User $user): ?array
    {
        if (! $user->canViewAllStaffActivity()) {
            return null;
        }
        $control = Control::query()->where('is_active', true)->latest()->first();
        if (! $control) {
            return null;
        }
        $draft = ControlResponseDraft::query()
            ->where('control_id', $control->id)
            ->where('supervisor_id', $user->getKey())
            ->where('state', 'active')->latest('updated_at')->first();
        if (! $draft) {
            return null;
        }
        $schema = new ControlSchema((int) $control->id, array_values((array) $control->main));
        $version = $draft->schema_version;
        if (! $version && is_array($draft->schema_snapshot)) {
            $version = (new ControlSchema((int) $control->id, $draft->schema_snapshot))->version();
        }
        $filled = 0;
        $total = 0;
        $matches = is_string($version) && hash_equals($schema->version(), $version);
        foreach ($schema->questionIds() as $room => $questions) {
            foreach ($questions as $question => $id) {
                $total++;
                $answer = $draft->responses[$room][$question] ?? [];
                if (isset($answer['question_id']) && $answer['question_id'] !== $id) {
                    $matches = false;
                }
                if (trim((string) ($answer['selected'] ?? '')) !== '' || trim((string) ($answer['custom'] ?? '')) !== '') {
                    $filled++;
                }
            }
        }
        return [
            'url' => route(config('focus-v2.enabled') ? 'page-checks.control.focus-v2' : 'page-checks.control.focus'),
            'label' => $matches && $total ? "$filled из $total вопросов" : 'Сохранённый черновик',
            'percent' => $matches && $total ? (int) round($filled * 100 / $total) : null,
        ];
    }

    /** Only advertise request state the existing form actually restores. */
    public function requests(User $user): array
    {
        $items = [];
        foreach ([
            ['day_off_request_draft_', 'page-applications.weekend', 'Запрос выходного', 'day_off'],
            ['vacation_request_draft_', 'page-applications.vacation', 'Заявка на отпуск', 'vacation'],
            ['inventory_request_draft_', 'page-applications.inventory', 'Запрос инвентаря', 'inventory'],
        ] as [$key, $route, $label, $type]) {
            $draft = session()->get($key.$user->getKey());
            if (! is_array($draft)) {
                continue;
            }
            $hasContent = $type === 'inventory'
                ? collect($draft['selected'] ?? [])->contains(fn ($item) => (int) ($item['requested_qty'] ?? 0) > 0)
                : (trim((string) ($draft['comment'] ?? '')) !== ''
                    || ($type === 'day_off' && ! empty($draft['ranges']))
                    || ($type === 'vacation' && ! empty($draft['draftStartDate'])));
            if ($hasContent) {
                $items[] = ['url' => route($route), 'label' => $label, 'type' => $type];
            }
        }
        return $items;
    }

    /** Root collections with published content, in the existing knowledge-base order. */
    public function categories()
    {
        $visible = app(AcademySearch::class)->instructions()->reorder();
        return InstructionCategory::query()->whereNull('parent_id')->where('is_active', true)
            ->with(['children' => fn ($query) => $query->where('is_active', true)])
            ->orderBy('sort_order')->orderBy('id')->get()
            ->filter(function ($category) use ($visible) {
                $ids = $category->children->pluck('id')->push($category->id);
                return (clone $visible)->where(fn ($query) => $query
                    ->whereIn('instruction_category_id', $ids)
                    ->orWhereHas('additionalCategories', fn ($query) => $query->whereIn('instruction_categories.id', $ids)))->exists();
            })->take(4)->values();
    }
}
