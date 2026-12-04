<?php

use App\Models\Coaching;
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

    public function mount(): void
    {
        $this->authorizeCreation();
        $this->conductedDate = today()->toDateString();
        $sourceId = request()->query('control_response');
        if ($sourceId !== null) {
            abort_unless((is_string($sourceId) || is_int($sourceId)) && filter_var($sourceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 404);
            $source = ControlResponse::query()->findOrFail((int) $sourceId);
            abort_unless(app(CoachingControlLinks::class)->canCreateFrom(Auth::user(), $source), 403);
            $this->fromControl = true;
            $this->sourceControlId = $source->id;
            $this->cleanerId = $source->cleaner_id;
        }
    }

    protected function authorizeCreation(): void
    {
        abort_unless(Auth::user()?->canViewAllStaffActivity(), 403);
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
        return User::query()->activeStaff()->where('role', 'cleaner')->orderBy('name')->get(['id', 'name']);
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
            $this->redirectRoute('page-coachings.show', ['coaching' => $this->createdCoachingId] + ($this->sourceControlId ? ['from_control' => $this->sourceControlId] : []));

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

        $record = Coaching::create([
            'user_id' => $data['cleanerId'],
            'supervisor_id' => Auth::id(),
            'inspection_date' => $data['conductedDate'],
            'reason' => $data['description'],
            'control_response_ids' => $source ? json_encode([(int) $source->id], JSON_THROW_ON_ERROR) : null,
            'control_id' => $source?->control_id,
            'apartment_id' => $source?->apartment_id,
        ]);
        $this->createdCoachingId = $record->id;
        $this->redirectRoute('page-coachings.show', ['coaching' => $record->id] + ($this->sourceControlId ? ['from_control' => $this->sourceControlId] : []));
    }
};
?>

<div x-data="{ picker: null, query: '', openPicker(name) { this.query = ''; this.picker = name; this.$nextTick(() => this.$refs.search?.focus()); } }"
    class="min-h-full bg-[#F5F5F5] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif]">
    @php
        $source = $this->sourceControl;
        $selectedCleaner = $this->cleaners->firstWhere('id', $cleanerId);
    @endphp
    <form wire:submit="save" class="mx-auto max-w-2xl px-5 pb-28 pt-[42px] sm:px-6">
        <h1 class="mb-4 text-[32px] font-semibold leading-tight tracking-[-0.045em]">Коучинг</h1>
        <section class="rounded-[24px] bg-white p-1" aria-label="Данные коучинга">
            <button type="button" @disabled($fromControl) @click="openPicker('cleaner')" class="flex min-h-[80px] w-full items-center gap-3 rounded-[18px] px-3 py-3 text-left @error('cleanerId') bg-[#FFF1F0] ring-2 ring-inset ring-[#C53B32] @enderror">
                <span class="grid size-12 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-[#777]">
                    @if($selectedCleaner)<span class="text-[17px]">{{ mb_substr($selectedCleaner->name, 0, 1) }}</span>@else<x-heroicon-o-user class="size-6" />@endif
                </span>
                <span class="min-w-0 flex-1"><span class="block text-[12px] leading-5 text-[#777]">Сотрудник</span><span class="block break-words text-[15px] font-medium {{ $selectedCleaner ? 'text-[#2A1F1A]' : 'text-[#777]' }}">{{ $selectedCleaner?->name ?? 'Выбрать сотрудника' }}</span>
                    @error('cleanerId')<span role="alert" class="block text-xs text-[#C53B32]">{{ $message }}</span>@enderror
                </span>
                @unless($fromControl)<x-heroicon-o-chevron-right class="size-[18px] text-[#999]" />@endunless
            </button>
            <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            <button type="button" @disabled($fromControl || ! $cleanerId) @click="openPicker('control')" class="flex min-h-[80px] w-full items-center gap-3 rounded-[18px] px-3 py-3 text-left disabled:opacity-60">
                <span class="grid size-12 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-[#777]"><x-heroicon-o-clipboard-document-check class="size-6" /></span>
                <span class="min-w-0 flex-1"><span class="block text-[12px] leading-5 text-[#777]">Контроль</span><span class="block break-words text-[15px] font-medium {{ $source ? 'text-[#2A1F1A]' : 'text-[#777]' }}">{{ $source ? ($source->apartment?->name ?? 'Контроль').' · '.($source->inspection_date ?? $source->created_at)?->format('d.m.Y') : 'Выбрать контроль' }}</span></span>
                @unless($fromControl)<x-heroicon-o-chevron-right class="size-[18px] text-[#999]" />@endunless
            </button>
            <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            <div class="rounded-[18px] px-3 py-3 @error('conductedDate') bg-[#FFF1F0] ring-2 ring-inset ring-[#C53B32] @enderror">
                <label for="coaching-date" class="block text-[12px] leading-5 text-[#777]">Дата проверки</label>
                <input id="coaching-date" type="date" wire:model="conductedDate" max="{{ today()->toDateString() }}" class="min-h-8 w-full min-w-0 border-0 bg-transparent p-0 text-[15px] font-medium text-[#2A1F1A] focus:ring-0">
                @error('conductedDate')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
            </div>
            <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            <div class="rounded-[18px] px-3 py-3 @error('description') bg-[#FFF1F0] ring-2 ring-inset ring-[#C53B32] @enderror">
                <label for="coaching-description" class="block text-[12px] leading-5 text-[#777]">Комментарий</label>
                <textarea id="coaching-description" wire:model="description" rows="5" maxlength="10000" class="w-full resize-none border-0 bg-transparent p-0 pt-1 text-[15px] leading-relaxed placeholder:text-[#999] focus:ring-0" placeholder="Написать комментарий"></textarea>
                @error('description')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
            </div>
        </section>
        <div class="tris-page-actions" data-tris-page-actions>
            <div class="tris-page-actions-inner">
                <a href="{{ $fromControl && $source ? route('page-profile.checks.result', $source) : route('page-checks') }}" class="tris-action-back" aria-label="Назад"><x-heroicon-o-arrow-left class="size-5" /></a>
                <div class="tris-page-actions-content">
                    <button type="submit" wire:loading.attr="disabled" wire:target="save" class="tris-action-primary bg-[radial-gradient(ellipse_at_50%_-22%,#78b3f5_0%,#b9dcfb_58%,#e6f4ff_100%)] text-[#183c61] disabled:opacity-50">
                        <span wire:loading.remove wire:target="save">Завершить</span>
                        <span wire:loading wire:target="save">Сохраняем…</span>
                    </button>
                </div>
            </div>
        </div>
    </form>
    <template x-teleport="body">
        <div x-cloak x-show="picker !== null" @keydown.escape.window="picker = null" role="dialog" aria-modal="true" aria-label="Выбор" class="fixed inset-0 z-[1000] mx-auto flex max-w-[768px] flex-col bg-white text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif]">
            <div class="px-5 pb-3 pt-[max(42px,calc(env(safe-area-inset-top)+10px))]">
                <div class="flex min-h-12 items-center gap-2 rounded-full bg-[#F5F5F5] px-4">
                    <x-heroicon-o-magnifying-glass class="size-5 text-[#777]" />
                    <input x-ref="search" x-model="query" type="search" autocomplete="off" placeholder="Поиск" aria-label="Поиск" class="min-w-0 flex-1 border-0 bg-transparent py-3 text-base focus:ring-0">
                    <button x-show="query" type="button" @click="query = ''; $refs.search.focus()" class="grid size-8 place-items-center rounded-full bg-[#E4E4E4] text-[#777]" aria-label="Очистить"><x-heroicon-o-x-mark class="size-4" /></button>
                </div>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto px-5 pb-24">
                <div x-show="picker === 'cleaner'">
                    @foreach($this->cleaners as $cleaner)
                        <button wire:key="coach-picker-cleaner-{{ $cleaner->id }}" type="button" x-show="$el.textContent.toLowerCase().includes(query.trim().toLowerCase())" @click="picker = null; $wire.selectCleaner({{ $cleaner->id }})" class="flex min-h-16 w-full items-center gap-3 rounded-[18px] px-3 text-left">
                            <span class="grid size-10 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-[#777]">{{ mb_substr($cleaner->name, 0, 1) }}</span><span class="flex-1 text-[15px] font-medium">{{ $cleaner->name }}</span>
                            @if((int) $cleanerId === (int) $cleaner->id)<x-heroicon-o-check class="size-5" />@endif
                        </button>
                    @endforeach
                </div>
                <div x-show="picker === 'control'">
                    @forelse($this->availableControls as $control)
                        <button wire:key="coach-picker-control-{{ $control->id }}" type="button" x-show="$el.textContent.toLowerCase().includes(query.trim().toLowerCase())" @click="picker = null; $wire.selectControl({{ $control->id }})" class="flex min-h-16 w-full items-center gap-3 rounded-[18px] px-3 text-left">
                            <span class="grid size-10 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-[#777]"><x-heroicon-o-clipboard-document-check class="size-5" /></span>
                            <span class="min-w-0 flex-1 text-[15px] font-medium">{{ $control->apartment?->name ?? 'Контроль' }}<span class="block text-xs text-[#777]">{{ ($control->inspection_date ?? $control->created_at)?->format('d.m.Y') }}</span></span>
                            @if((int) $sourceControlId === (int) $control->id)<x-heroicon-o-check class="size-5" />@endif
                        </button>
                    @empty
                        <p class="py-12 text-center text-sm text-[#777]">Нет проведённых контролей</p>
                    @endforelse
                </div>
            </div>
            <div class="absolute inset-x-0 bottom-[max(12px,env(safe-area-inset-bottom))] flex justify-center">
                <button type="button" @click="picker = null" class="grid h-[50px] w-[56px] place-items-center rounded-full bg-[#F5F5F5]" aria-label="Закрыть"><x-heroicon-o-x-mark class="size-6" /></button>
            </div>
        </div>
    </template>
</div>
