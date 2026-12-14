<?php

use App\Models\Coaching;
use App\Models\CoachingMedia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Models\ControlResponse;
use App\Models\User;
use App\Services\Controls\CoachingControlLinks;
use App\Services\RolePreviewContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    public ?int $cleanerId = null;

    #[Locked]
    public ?int $sourceControlId = null;

    #[Locked]
    public bool $fromControl = false;

    public string $conductedDate = '';

    public string $description = '';

    #[Locked]
    public ?int $createdCoachingId = null;

    #[Locked]
    public string $mediaBatch = '';

    public function mount(): void
    {
        $this->authorizeCreation();
        $this->conductedDate = today()->toDateString();
        $this->mediaBatch = (string) Str::uuid();
        $sourceId = request()->query('control_response');
        if ($sourceId !== null) {
            abort_unless((is_string($sourceId) || is_int($sourceId)) && filter_var($sourceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 404);
            $source = ControlResponse::query()->findOrFail((int) $sourceId);
            abort_unless(app(CoachingControlLinks::class)->canCreateFrom(Auth::user(), $source), 403);
            $this->fromControl = true;
            $this->sourceControlId = $source->id;
            $this->cleanerId = $source->cleaner_id;
        } elseif (request()->filled('task')) {
            $suggestions = \App\Services\Tasks\TaskActionContext::resolve(Auth::user(), request()->query('task'), 'coaching');
            $this->cleanerId = $suggestions['cleaner_id'] ?? null;
        }
    }

    protected function authorizeCreation(): void
    {
        abort_unless(Auth::user()?->is_active && Auth::user()->canViewAllStaffActivity(), 403);
        app(RolePreviewContext::class)->assertWritable();
    }

    public function getSourceControlProperty(): ?ControlResponse
    {
        if ($this->sourceControlId === null) {
            return null;
        }
        $source = ControlResponse::query()->with(['cleaner', 'apartment'])->findOrFail($this->sourceControlId);
        abort_unless(app(CoachingControlLinks::class)->canCreateFrom(Auth::user(), $source), 403);

        return $source;
    }

    public function getCleanersProperty()
    {
        return User::query()->activeStaff()->where('role', 'cleaner')->orderBy('name')->get();
    }

    public function updatedCleanerId(): void
    {
        if (! $this->fromControl) {
            $this->sourceControlId = null;
        }
    }

    public function selectCleaner(int $id): void
    {
        $this->authorizeCreation();
        abort_if($this->fromControl, 403);
        abort_unless($this->cleaners->contains('id', $id), 422);
        $this->cleanerId = $id;
        $this->sourceControlId = null;
        $this->resetValidation('cleanerId');
    }

    public function getAvailableControlsProperty()
    {
        if (! $this->cleanerId || ! Schema::hasTable('control_responses')) {
            return collect();
        }

        return ControlResponse::query()->with(['cleaner', 'apartment'])
            ->where('cleaner_id', $this->cleanerId)
            ->where('status', ControlResponse::STATUS_SENT)
            ->orderByDesc('inspection_date')->orderByDesc('id')->get()
            ->filter(fn (ControlResponse $control) => app(CoachingControlLinks::class)->canCreateFrom(Auth::user(), $control));
    }

    public function selectControl(int $id): void
    {
        $this->authorizeCreation();
        abort_if($this->fromControl, 403);
        $source = ControlResponse::query()->findOrFail($id);
        abort_unless((int) $source->cleaner_id === (int) $this->cleanerId
            && app(CoachingControlLinks::class)->canCreateFrom(Auth::user(), $source), 403);
        $this->sourceControlId = $source->id;
    }

    public function save(): void
    {
        $this->authorizeCreation();

        if ($this->createdCoachingId !== null) {
            $this->redirectRoute('page-checks', ['type' => 'coaching']);

            return;
        }

        $this->description = trim($this->description);
        $data = $this->validate([
            'cleanerId' => ['required', 'integer', Rule::exists('users', 'id')->where('role', 'cleaner')->where('status', 'approved')->where('is_active', true)],
            'conductedDate' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'description' => ['required', 'string', 'max:10000'],
        ], [
            'cleanerId.required' => 'Выберите сотрудника.',
            'cleanerId.exists' => 'Выберите действующего клинера из списка.',
            'conductedDate.required' => 'Укажите дату проведённого коучинга.',
            'conductedDate.date_format' => 'Укажите корректную дату.',
            'conductedDate.before_or_equal' => 'Дата проведённого коучинга не может быть в будущем.',
            'description.required' => 'Опишите, что вы разобрали с сотрудником.',
            'description.max' => 'Описание должно быть не длиннее 10 000 символов.',
        ]);

        $source = $this->sourceControl;
        if ($source && (int) $data['cleanerId'] !== (int) $source->cleaner_id) {
            $this->addError('cleanerId', 'Сотрудник должен совпадать с исходным контролем.');

            return;
        }

        $record = DB::transaction(function () use ($data, $source) {
            DB::table('users')->where('id', Auth::id())->lockForUpdate()->first();
            $materials = Schema::hasTable('coaching_media')
                ? CoachingMedia::query()->where('uploader_id', Auth::id())->where('batch', $this->mediaBatch)->whereNull('coaching_id')->get()
                : collect();
            foreach ($materials as $material) {
                if (! $material->complete() || ! Storage::disk('local')->exists($material->path)) {
                    throw ValidationException::withMessages(['media' => 'Завершите или удалите незагруженные материалы.']);
                }
            }
            $record = Coaching::create([
            'user_id' => $data['cleanerId'],
            'supervisor_id' => Auth::id(),
            'inspection_date' => $data['conductedDate'],
            'reason' => $data['description'],
            'control_response_ids' => $source ? json_encode([(int) $source->id], JSON_THROW_ON_ERROR) : null,
            'control_id' => $source?->control_id,
                'apartment_id' => $source?->apartment_id,
            ]);
            if ($materials->isNotEmpty()) {
                CoachingMedia::query()->whereKey($materials->modelKeys())->update(['coaching_id' => $record->id]);
            }
            return $record;
        });
        $this->createdCoachingId = $record->id;
        $this->redirectRoute('page-checks', ['type' => 'coaching']);
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>

<div class="tris-request-form min-h-full bg-[#F5F5F5] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif]">
    @php
        $source = $this->sourceControl;
        $cleaners = $this->cleaners->map(fn ($person) => ['id' => $person->id, 'name' => (string) $person->name, 'thumbnail' => $person->avatar_url])->values()->all();
        $controls = $this->availableControls->map(fn ($control) => ['id' => $control->id, 'name' => ($control->apartment?->name ?? 'Контроль').' · '.($control->inspection_date ?? $control->created_at)?->format('d.m.Y')])->values()->all();
        if ($source && !collect($controls)->contains('id', $source->id)) {
            $controls[] = ['id' => $source->id, 'name' => ($source->apartment?->name ?? 'Контроль').' · '.($source->inspection_date ?? $source->created_at)?->format('d.m.Y')];
        }
    @endphp
    <form wire:submit="save" x-data="{ mediaBlocked: @js(Schema::hasTable('coaching_media')), get ready() { return Boolean(!this.mediaBlocked && $wire.cleanerId && $wire.conductedDate && $wire.conductedDate <= @js(today()->toDateString()) && ($wire.description || '').trim()); } }" x-on:tris-media-status="mediaBlocked = $event.detail.blocked" x-on:submit.capture="if (mediaBlocked) { $event.preventDefault(); $event.stopImmediatePropagation() }" class="mx-auto max-w-2xl px-5 pb-8 pt-[42px] sm:px-6">
        <h1 class="mb-4 text-[32px] font-semibold leading-tight tracking-[-0.045em]">Коучинг</h1>
        <section class="rounded-[24px] bg-white p-1" aria-label="Данные коучинга">
            <div wire:key="coach-focus-cleaner" x-data="trisFocusField" data-focus-field="search" data-focus-action="selectCleaner"
                data-focus-props="{{ json_encode(['id'=>'coaching-cleaner','label'=>'Сотрудник','placeholder'=>'Выбрать сотрудника','kind'=>'person','items'=>$cleaners,'modelValue'=>$cleanerId,'disabled'=>$fromControl,'error'=>$errors->first('cleanerId')], JSON_INVALID_UTF8_SUBSTITUTE) }}">
                <div wire:ignore data-focus-field-mount></div>
            </div>
            <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            <div wire:key="coach-focus-control" x-data="trisFocusField" data-focus-field="search" data-focus-action="selectControl"
                data-focus-props="{{ json_encode(['id'=>'coaching-control','label'=>'Контроль (необязательно)','placeholder'=>'Выбрать контроль','kind'=>'control','items'=>$controls,'modelValue'=>$sourceControlId,'disabled'=>$fromControl || !$cleanerId], JSON_INVALID_UTF8_SUBSTITUTE) }}">
                <div wire:ignore data-focus-field-mount></div>
            </div>
            <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            <div class="px-3 py-2.5">
                <label for="coaching-date" class="relative flex min-h-11 items-center justify-between gap-3 rounded-[15px] text-[15px] font-medium">
                    <span class="text-[#777]">Дата проверки</span>
                    <span class="flex items-center gap-2 tabular-nums text-[#2A1F1A]">
                        {{ preg_match('/^\d{4}-\d{2}-\d{2}$/D', $conductedDate) ? implode('.', array_reverse(explode('-', $conductedDate))) : 'Выбрать дату' }}
                        <x-heroicon-o-chevron-right class="size-4 text-[#999]" />
                    </span>
                    <input id="coaching-date" type="date" wire:model.live="conductedDate" max="{{ today()->toDateString() }}" aria-label="Дата проверки" class="absolute inset-0 h-full w-full cursor-pointer opacity-0" onclick="if (this.showPicker) { try { this.showPicker() } catch (_) {} }">
                </label>
                @error('conductedDate')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
            </div>
            <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            <div class="rounded-[18px] px-3 py-3 @error('description') bg-[#FFF1F0] ring-2 ring-inset ring-[#C53B32] @enderror">
                <label for="coaching-description" class="block text-[12px] leading-5 text-[#777]">Комментарий</label>
                <textarea id="coaching-description" wire:model="description" rows="5" maxlength="10000" class="block w-full resize-none rounded-none border-0 bg-transparent p-0 pt-1 text-[16px] leading-5 text-[#2A1F1A] outline-none placeholder:text-[#858585] focus:border-0 focus:ring-0" style="box-shadow:none" placeholder="Написать комментарий…"></textarea>
                @error('description')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
                @if(Schema::hasTable('coaching_media'))
                    <div class="mt-2" wire:key="coaching-media-{{ $mediaBatch }}" x-data="trisFocusField" data-focus-field="media"
                        data-focus-props="{{ json_encode(['baseUrl'=>route('coaching-media.draft.index', $mediaBatch, false)], JSON_INVALID_UTF8_SUBSTITUTE) }}">
                        <div wire:ignore data-focus-field-mount></div>
                    </div>
                    @error('media')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
                @endif
            </div>
        </section>
        <x-mobile.page-action-bar class="tris-shift-actions" :back="$fromControl && $source ? route('page-profile.checks.result', $source) : route('page-checks')">
            <button type="submit" x-bind:disabled="!ready" disabled wire:loading.attr="disabled" wire:target="save,selectCleaner,selectControl" class="tris-action-primary">
                <span wire:loading.remove wire:target="save">Отправить</span>
                <span wire:loading wire:target="save">Отправляем…</span>
            </button>
        </x-mobile.page-action-bar>
    </form>
</div>
