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

    public function selectAnswer(string $key, string $value): void
    {
        abort_unless(isset(ShiftCloseService::QUESTIONS[$key][1][$value]), 422);
        abort_if($this->report?->submitted_at, 409);
        $this->answers[$key] = $value;
        $this->resetValidation('answers.'.$key);
        $this->resetValidation('notes.'.$key);
        $this->persistDraft();
    }

    public function updatedNotes(): void
    {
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

<div class="tris-request-form min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#2A1F1A]" x-data="{}">
    <form wire:submit="submit" class="mx-auto max-w-[640px] space-y-6">
        <header class="space-y-2">
            <x-mobile.page-header title="Закрытие смены" />
            <p class="text-[15px] leading-5 text-[#777777]">{{ CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru')->translatedFormat('j F · l') }}</p>
            @if($this->districts)
                <p class="text-[14px] leading-5 text-[#777777]">{{ implode(' · ', $this->districts) }}</p>
            @endif
        </header>

        @if($errors->any())
            <div role="alert" class="space-y-1 rounded-[24px] bg-white p-4 text-[14px] text-[#A83C3C]">
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif

        @if($this->report?->submitted_at)
            <section class="space-y-3">
                <div class="flex items-center justify-between gap-2 px-1">
                    <h2 class="text-[14px] font-medium text-[#777777]">Итоговый отчёт</h2>
                    <span class="flex items-center gap-1 text-[12px] text-[#417850]"><x-heroicon-o-check-circle class="size-4"/>Сохранено</span>
                </div>
                <div class="whitespace-pre-wrap break-words rounded-[24px] bg-white p-4 text-[14px] leading-6">{{ ShiftCloseService::formatTelegram($date, auth()->user()->name, $this->districts, $answers, $notes) }}</div>
            </section>
            <button type="button" x-data="{copied:false}" x-on:click="try { await navigator.clipboard.writeText(@js(ShiftCloseService::formatTelegram($date, auth()->user()->name, $this->districts, $answers, $notes))); copied=true } catch { copied=false }" class="tris-action-primary tris-mobile-press w-full"><x-heroicon-o-document-duplicate class="size-5"/><span x-text="copied?'Скопировано':'Копировать для Telegram'"></span></button>
            <x-mobile.page-action-bar class="tris-shift-actions" :back="route('page-home')" />
        @else
            @foreach([
                'Доплаты и постельное бельё' => ['extra', 'linen', 'both'],
                'Закрытие уборок' => ['cleaning', 'exit_video', 'trash_video'],
                'График и качество' => ['schedule', 'dossier'],
                'Итоги дня' => ['thanks', 'problems', 'paper'],
            ] as $heading => $keys)
                <section class="space-y-3">
                    <div class="flex items-center justify-between gap-2 px-1">
                        <h2 class="text-[14px] font-medium text-[#777777]">{{ $heading }}</h2>
                        <span class="text-[13px] tabular-nums text-[#777777]">{{ count(array_intersect($keys, array_keys($answers))) }}/{{ count($keys) }}</span>
                    </div>
                    <div class="divide-y divide-[#EAEAEA] rounded-[24px] bg-white px-4">
                        @foreach($keys as $key)
                            @php
                                [$label, $options] = ShiftCloseService::QUESTIONS[$key];
                                $selected = $answers[$key] ?? null;
                            @endphp
                            <div wire:key="close-field-{{ $key }}" class="space-y-3 py-4">
                                <p id="shift-close-label-{{ $key }}" class="text-[16px] font-semibold leading-[22px]">{{ $label }}</p>
                                <div role="group" aria-labelledby="shift-close-label-{{ $key }}" class="flex flex-wrap gap-[5px]">
                                    @foreach($options as $value => $option)
                                        <button type="button" wire:click="selectAnswer('{{ $key }}', '{{ $value }}')" aria-pressed="{{ $selected === $value ? 'true' : 'false' }}" @class(['tris-mobile-press inline-flex min-h-9 items-center rounded-full px-[14px] py-2 text-left text-[14px] font-medium leading-tight', 'bg-[#2A1F1A] text-white' => $selected === $value, 'bg-[#EAEAEA] text-[#666666]' => $selected !== $value])>{{ $option }}</button>
                                    @endforeach
                                </div>
                                @if(ShiftCloseService::noteVisible($key, $selected))
                                    <label class="block space-y-2">
                                        <span class="text-[13px] font-medium text-[#777777]">{{ ShiftCloseService::noteRequired($key, $selected) ? 'Подробности' : 'Комментарий (необязательно)' }}</span>
                                        <textarea wire:model.blur="notes.{{ $key }}" maxlength="2000" rows="3" placeholder="{{ ShiftCloseService::notePlaceholder($key) }}" class="w-full resize-none rounded-[20px] border-0 bg-[#F5F5F5] p-4 text-[15px] leading-6"></textarea>
                                    </label>
                                @endif
                                @if($key === 'problems' && $selected === 'issue')
                                    <label class="block space-y-2">
                                        <span class="text-[13px] font-medium text-[#777777]">Предлагаемые и принятые решения</span>
                                        <textarea wire:model.blur="notes.solutions" maxlength="2000" rows="3" placeholder="Что сделали или планируете сделать…" class="w-full resize-none rounded-[20px] border-0 bg-[#F5F5F5] p-4 text-[15px] leading-6"></textarea>
                                    </label>
                                @endif
                                @if($key === 'thanks' && config('shift-close.thanks_url'))
                                    <a href="{{ config('shift-close.thanks_url') }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 text-[14px] font-medium text-[#213259]">Чат благодарностей <x-heroicon-o-arrow-top-right-on-square class="size-4"/></a>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </section>
            @endforeach
            @if($this->report)
                <p class="text-center text-[13px] text-[#777777]">Черновик сохранён</p>
            @endif
            <x-mobile.page-action-bar class="tris-shift-actions" :back="route('page-home')">
                <button type="submit" class="tris-action-primary" wire:loading.attr="disabled" wire:target="submit" wire:confirm="Сохранить итоговый отчёт за смену?">
                    <span wire:loading.remove wire:target="submit">Закрыть смену</span>
                    <span wire:loading wire:target="submit">Сохраняем…</span>
                </button>
            </x-mobile.page-action-bar>
        @endif
    </form>
</div>
