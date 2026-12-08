<?php

use App\Services\RolePreviewContext;
use App\Services\ShiftCloseService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public string $date = '';

    public array $answers = [];
    public array $notes = [];

    public function boot(): void
    {
        abort_unless(auth()->user()?->isApproved() && in_array(auth()->user()->role, \App\Services\Tasks\DailyTaskSettings::roles(\App\Services\Tasks\DailyTaskSettings::CLOSE), true), 403);
        app(RolePreviewContext::class)->assertWritable();
    }

    public function mount(string $date): void
    {
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date), 404);
        [$year, $month, $day] = array_map('intval', explode('-', $date));
        abort_unless(checkdate($month, $day, $year), 404);
        abort_unless(Schema::hasTable('shift_close_reports'), 503);
        $this->date = $date;
        $report = $this->report;
        abort_unless($report?->submitted_at || ShiftCloseService::eligible(auth()->user(), $date, CarbonImmutable::now('Europe/Rome')), 403);
        $this->answers = $report?->answers ?? [];
        $this->notes = $report?->notes ?? [];
    }

    #[Computed]
    public function report()
    {
        return ShiftCloseService::report(auth()->user(), $this->date);
    }

    #[Computed]
    public function districts(): array
    {
        return $this->report?->districts ?? ShiftCloseService::districts(auth()->user(), $this->date);
    }

    #[Computed]
    public function coveredPeople(): ?array
    {
        return $this->report ? $this->report->covered_people : ShiftCloseService::coveredPeople();
    }

    public function selectAnswer(string $key, string $value): void
    {
        abort_unless(isset(ShiftCloseService::QUESTIONS[$key][1][$value]), 422);
        abort_if($this->report?->submitted_at, 409);
        $this->answers[$key] = $value;
        $this->resetValidation('answers.'.$key);
        $this->resetValidation('notes.'.$key);
        $this->persistDraft();
    }

    public function questionComplete(string $key): bool
    {
        $status = $this->answers[$key] ?? null;
        if (! is_string($status) || ! isset(ShiftCloseService::QUESTIONS[$key][1][$status])) {
            return false;
        }
        if (ShiftCloseService::noteRequired($key, $status) && ! filled($this->notes[$key] ?? null)) {
            return false;
        }

        return $key !== 'problems' || $status !== 'issue' || filled($this->notes['solutions'] ?? null);
    }

    public function finishQuestion(string $key): void
    {
        abort_unless(isset(ShiftCloseService::QUESTIONS[$key]), 422);
        abort_if($this->report?->submitted_at, 409);
        $this->resetValidation(['answers.'.$key, 'notes.'.$key, 'notes.solutions']);
        $status = $this->answers[$key] ?? null;
        if (! is_string($status) || ! isset(ShiftCloseService::QUESTIONS[$key][1][$status])) {
            $this->addError('answers.'.$key, 'Выберите ответ.');

            return;
        }
        if (ShiftCloseService::noteRequired($key, $status) && ! filled($this->notes[$key] ?? null)) {
            $this->addError('notes.'.$key, 'Укажите подробности.');

            return;
        }
        if ($key === 'problems' && $status === 'issue' && ! filled($this->notes['solutions'] ?? null)) {
            $this->addError('notes.solutions', 'Укажите решение или напишите, что решение пока не найдено.');

            return;
        }
        $this->persistDraft();
        $this->dispatch('shift-close-question-done', key: $key);
    }

    public function updatedNotes(mixed $value, ?string $key = null): void
    {
        if ($key !== null) {
            $this->resetValidation('notes.'.$key);
        }
        $this->persistDraft();
    }

    private function persistDraft(): void
    {
        if ($this->report?->submitted_at) {
            return;
        }
        app(ShiftCloseService::class)->save(auth()->user(), $this->date, $this->answers, $this->notes, false);
        unset($this->report);
    }

    public function submit(ShiftCloseService $service): void
    {
        $report = $service->save(auth()->user(), $this->date, $this->answers, $this->notes, true);
        $this->answers = $report->answers;
        $this->notes = $report->notes;
        unset($this->report);
        $this->resetValidation();
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>

<div data-tris-shift-planner data-shift-layout="v2" class="tris-shift-planner min-h-full bg-white text-[#111111] [font-family:Manrope,Akt,sans-serif]" style="--focus-gutter:clamp(16px,4vw,20px);--focus-date-top:max(clamp(42px,6.7vh,60px),env(safe-area-inset-top,0px));padding:var(--focus-date-top) var(--focus-gutter) 20px;font-synthesis:none" x-data="{}">
    <form wire:submit="submit" class="mx-auto max-w-2xl">
        @php
            $readonly = $this->report?->submitted_at !== null;
            $questions = ShiftCloseService::QUESTIONS;
            $canSubmit = collect(array_keys($questions))->every(fn ($key) => $this->questionComplete($key));
        @endphp
        <x-mobile.shift-date :date="$date" />

        <section aria-label="Итоги дня">
            <div class="flex min-h-[44px] items-center justify-between gap-2">
                <h1 class="tris-shift-title">Итоги дня</h1>
                @if($readonly)<span class="text-[12px] text-[#417850]">Сохранено</span>@endif
            </div>
            @if($this->coveredPeople !== null)
                <div class="mb-3 text-[14px] leading-5 text-[#777777]">
                    <p class="font-medium text-[#111111]">Сотрудники</p>
                    <p>{{ implode(' · ', array_column($this->coveredPeople, 'name')) ?: 'Нет активных сотрудников' }}</p>
                </div>
            @endif
            @if($this->districts)
                <p class="mb-2 text-[14px] leading-5 text-[#777777]">{{ implode(' · ', $this->districts) }}</p>
            @endif

            @if($errors->any())
                <div role="alert" class="mb-4 space-y-1 text-[14px] text-[#C53B32]">
                    @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                </div>
            @endif

            <div>
                @foreach($questions as $key => [$label, $options])
                    @php
                        $selected = $answers[$key] ?? null;
                        $complete = $this->questionComplete($key);
                        $status = $options[$selected] ?? 'Заполнить';
                        $detail = ShiftCloseService::noteVisible($key, $selected) ? ($notes[$key] ?? '') : '';
                    @endphp
                    @if($readonly)
                        <div wire:key="close-field-{{ $key }}" class="tris-shift-person flex min-h-[60px] items-center gap-[7px] border-b border-dashed border-[#D9D9D9]">
                    @else
                        <button type="button" wire:key="close-field-{{ $key }}" data-sheet-open="tris-sheet-shiftClose{{ $key }}" aria-haspopup="dialog" class="tris-shift-person tris-mobile-press flex min-h-[60px] w-full items-center gap-[7px] border-b border-dashed border-[#D9D9D9] text-left">
                    @endif
                        <span class="tris-shift-person-copy grid min-h-[60px] min-w-0 flex-1 content-center gap-1 py-3">
                            <span class="block break-words text-[clamp(14px,3.4vw,17px)] font-semibold leading-[1.25]">{{ $label }}</span>
                            <span class="block break-words text-[clamp(13px,3.2vw,15px)] font-normal leading-[1.35] text-[#777777]">{{ $status }}@if(!$readonly && $selected && !$complete) · Уточнить подробности@endif</span>
                            @if(filled($detail))
                                <span @class(['block whitespace-pre-wrap break-words text-[13px] leading-[1.35] text-[#777777]', 'line-clamp-2' => !$readonly])>{{ $detail }}</span>
                            @endif
                            @if($key === 'problems' && $selected === 'issue' && filled($notes['solutions'] ?? null))
                                <span @class(['block whitespace-pre-wrap break-words text-[13px] leading-[1.35] text-[#777777]', 'line-clamp-2' => !$readonly])>Решения: {{ $notes['solutions'] }}</span>
                            @endif
                        </span>
                        @unless($readonly)
                            <span class="grid h-11 w-[22px] shrink-0 place-items-center text-[#999999]"><x-heroicon-o-chevron-right class="size-4" /></span>
                        @endunless
                    @if($readonly)</div>@else</button>@endif
                @endforeach
            </div>
        </section>

        @if($readonly)
            <button type="button" x-data="{copied:false}" x-on:click="try { await navigator.clipboard.writeText(@js(ShiftCloseService::formatTelegram($date, auth()->user()->name, $this->districts, $answers, $notes, $this->coveredPeople))); copied=true } catch { copied=false }" class="tris-mobile-press mt-3 flex min-h-11 items-center gap-2 text-[13px] text-[#777777]">
                <x-heroicon-o-document-duplicate class="size-4"/>
                <span x-text="copied?'Скопировано':'Копировать для Telegram'"></span>
            </button>
            <x-mobile.page-action-bar class="tris-shift-actions" :back="route('page-home')" />
        @else
            @foreach($questions as $key => [$label, $options])
                @php($selected = $answers[$key] ?? null)
                <x-mobile.bottom-sheet :title="$label" :ref="'shiftClose'.$key" compact-typography wire:ignore.self wire:key="shift-close-sheet-{{ $key }}"
                    x-data="{}" x-on:shift-close-question-done.window="if ($event.detail.key === @js($key) && $el.open) $el.close()">
                    <div class="space-y-4">
                        <div role="group" aria-label="{{ $label }}">
                            @foreach($options as $value => $option)
                                @php($chosen = $selected === $value)
                                <button type="button" wire:click="selectAnswer('{{ $key }}', '{{ $value }}')" aria-pressed="{{ $chosen ? 'true' : 'false' }}" class="tris-mobile-press flex min-h-[48px] w-full items-center gap-3 border-b border-dashed border-[#D9D9D9] py-3 text-left text-[15px] {{ $chosen ? 'font-semibold text-[#111111]' : 'font-medium text-[#777777]' }}">
                                    <span class="flex-1">{{ $option }}</span>
                                    @if($chosen)<x-heroicon-o-check class="size-5 shrink-0" />@endif
                                </button>
                            @endforeach
                            @error('answers.'.$key)<p role="alert" class="mt-2 text-[13px] text-[#C53B32]">{{ $message }}</p>@enderror
                        </div>

                        @if(ShiftCloseService::noteVisible($key, $selected))
                            <label class="block space-y-2">
                                <span class="text-[13px] font-medium text-[#777777]">{{ ShiftCloseService::noteRequired($key, $selected) ? 'Подробности' : 'Комментарий (необязательно)' }}</span>
                                <textarea wire:model.live.debounce.500ms="notes.{{ $key }}" maxlength="2000" rows="3" placeholder="{{ ShiftCloseService::notePlaceholder($key) }}" class="block w-full resize-none rounded-[16px] border-0 bg-[#F5F5F5] px-3 py-3 text-[16px] leading-5 outline-none placeholder:text-[#858585] focus:ring-0" style="box-shadow:none"></textarea>
                            </label>
                            @error('notes.'.$key)<p role="alert" class="text-[13px] text-[#C53B32]">{{ $message }}</p>@enderror
                        @endif
                        @if($key === 'problems' && $selected === 'issue')
                            <label class="block space-y-2">
                                <span class="text-[13px] font-medium text-[#777777]">Предлагаемые и принятые решения</span>
                                <textarea wire:model.live.debounce.500ms="notes.solutions" maxlength="2000" rows="3" placeholder="Что сделали или планируете сделать…" class="block w-full resize-none rounded-[16px] border-0 bg-[#F5F5F5] px-3 py-3 text-[16px] leading-5 outline-none placeholder:text-[#858585] focus:ring-0" style="box-shadow:none"></textarea>
                            </label>
                            @error('notes.solutions')<p role="alert" class="text-[13px] text-[#C53B32]">{{ $message }}</p>@enderror
                        @endif
                        @if($key === 'thanks' && config('shift-close.thanks_url'))
                            <a href="{{ config('shift-close.thanks_url') }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center gap-2 text-[14px] text-[#317AB4]">Чат благодарностей <x-heroicon-o-arrow-top-right-on-square class="size-4"/></a>
                        @endif
                    </div>
                    <x-slot:footer>
                        <button type="button" wire:click="finishQuestion('{{ $key }}')" wire:loading.attr="disabled" class="tris-action-primary w-full !min-h-[50px]">Готово</button>
                    </x-slot:footer>
                </x-mobile.bottom-sheet>
            @endforeach

            <x-mobile.page-action-bar class="tris-shift-actions" :back="route('page-home')">
                <button type="submit" class="tris-action-primary" @disabled(!$canSubmit) wire:loading.attr="disabled" wire:target="submit" wire:confirm="Сохранить итоговый отчёт за смену?">
                    <span wire:loading.remove wire:target="submit">Закрыть смену</span>
                    <span wire:loading wire:target="submit">Сохраняем…</span>
                </button>
            </x-mobile.page-action-bar>
        @endif
    </form>
</div>
