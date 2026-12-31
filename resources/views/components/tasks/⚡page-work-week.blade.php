<?php

use App\Models\PersonalWorkBlock;
use App\Services\Calendar\PersonalWorkWeek;
use App\Services\RolePreviewContext;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    public ?int $blockId = null;
    public int $weekday = 1;
    public string $title = '';
    public string $startsAt = '09:00';
    public string $endsAt = '10:00';
    public bool $editing = false;
    public array $repeatDays = [];

    public function getBlocksProperty()
    {
        return PersonalWorkBlock::query()->where('user_id', Auth::id())->orderBy('weekday')->orderBy('starts_at')->get();
    }

    public function editSlot(int $day, int $hour = 9): void
    {
        abort_unless($day >= 1 && $day <= 7 && $hour >= 0 && $hour <= 23, 422);
        $this->resetValidation();
        $this->blockId = null;
        $this->repeatDays = [];
        $this->weekday = $day;
        $this->title = 'Работа';
        $this->startsAt = sprintf('%02d:00', $hour);
        $this->endsAt = $hour === 23 ? '23:59' : sprintf('%02d:00', $hour + 1);
        $this->editing = true;
    }

    public function editBlock(int $id): void
    {
        $block = PersonalWorkBlock::query()->where('user_id', Auth::id())->findOrFail($id);
        $this->resetValidation();
        $this->blockId = $block->id;
        $this->repeatDays = [];
        $this->weekday = $block->weekday;
        $this->title = $block->title;
        $this->startsAt = substr($block->starts_at, 0, 5);
        $this->endsAt = substr($block->ends_at, 0, 5);
        $this->editing = true;
    }

    public function save(PersonalWorkWeek $week): void
    {
        app(RolePreviewContext::class)->assertWritable();
        $data = $this->validate([
            'weekday' => ['required', 'integer', 'between:1,7'],
            'title' => ['required', 'string', 'max:120'],
            'startsAt' => ['required', 'date_format:H:i'],
            'endsAt' => ['required', 'date_format:H:i'],
            'repeatDays' => ['array', 'max:6'],
            'repeatDays.*' => ['integer', 'between:1,7', 'distinct'],
        ]);
        $attributes = [
            'weekday' => $data['weekday'], 'title' => trim($data['title']),
            'starts_at' => $data['startsAt'].':00', 'ends_at' => $data['endsAt'].':00',
        ];
        \Illuminate\Support\Facades\DB::transaction(function () use ($week, $attributes, $data): void {
            $week->save(Auth::user(), $attributes, $this->blockId);
            if (! $this->blockId) {
                foreach (array_diff($data['repeatDays'], [$data['weekday']]) as $day) {
                    $week->save(Auth::user(), array_merge($attributes, ['weekday' => $day]));
                }
            }
        });
        $this->editing = false;
        unset($this->blocks);
    }

    public function remove(): void
    {
        app(RolePreviewContext::class)->assertWritable();
        abort_unless($this->blockId, 404);
        PersonalWorkBlock::query()->where('user_id', Auth::id())->findOrFail($this->blockId)->delete();
        $this->editing = false;
        unset($this->blocks);
    }

    public function cancel(): void
    {
        $this->editing = false;
        $this->resetValidation();
    }
};
?>

<x-slot:header>
    <div class="flex items-center justify-between gap-3">
        <h1 class="text-xl font-semibold">Моя рабочая неделя</h1>
        <a href="{{ route('page-home') }}" wire:navigate class="min-h-11 px-3 text-sm text-[#315B9A]">Назад</a>
    </div>
</x-slot:header>

<div class="h-full overflow-y-auto rounded-t-[32px] bg-white px-4 pb-24 pt-5 text-[#222]">
    @php
        $days = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
        $minutes = fn ($time) => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    @endphp
    <p class="mb-4 text-sm text-black/60">Интервалы повторяются каждую неделю в часовом поясе Europe/Rome.</p>
    <button type="button" wire:click="editSlot({{ now('Europe/Rome')->dayOfWeekIso }}, 9)" class="mb-4 min-h-11 rounded-full bg-[#DCEBFC] px-5 text-sm font-semibold text-[#25476C]">Добавить интервал</button>

    <div x-data x-init="$nextTick(() => { $el.scrollTop = 470 })" class="max-h-[65dvh] overflow-auto rounded-2xl border border-black/10">
        <div class="work-week-grid">
            <div class="work-week-heading"><span></span>
                @foreach($days as $day => $label)<strong>{{ $label }}</strong>@endforeach
            </div>
            <div class="work-week-body">
                <div class="work-week-hours">
                    @for($hour = 0; $hour < 24; $hour++)
                        <span>{{ sprintf('%02d:00', $hour) }}</span>
                    @endfor
                </div>
                @foreach($days as $day => $label)
                    <div class="work-week-column" wire:key="work-day-{{ $day }}">
                        @for($hour = 0; $hour < 24; $hour++)
                            <button type="button" class="work-week-slot" wire:click="editSlot({{ $day }}, {{ $hour }})" aria-label="Добавить {{ $label }} в {{ sprintf('%02d:00', $hour) }}"></button>
                        @endfor
                        @foreach($this->blocks->where('weekday', $day) as $block)
                            <button type="button" wire:key="work-block-{{ $block->id }}" wire:click="editBlock({{ $block->id }})"
                                class="work-week-block" style="top:{{ $minutes($block->starts_at) }}px;height:{{ max(24, $minutes($block->ends_at) - $minutes($block->starts_at)) }}px">
                                <strong>{{ $block->title }}</strong>
                                <span>{{ substr($block->starts_at, 0, 5) }}–{{ substr($block->ends_at, 0, 5) }}</span>
                            </button>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>
    </div>
    @if($editing)
        <div class="fixed inset-0 z-[60] flex items-end justify-center bg-black/35" role="dialog" aria-modal="true" aria-label="Редактирование интервала" wire:key="work-block-editor">
            <div class="max-h-[90dvh] w-full max-w-[540px] overflow-y-auto rounded-t-2xl bg-[#F7F9FC] p-5 pb-[max(20px,env(safe-area-inset-bottom))]">
            <form wire:submit="save" class="space-y-3">
                <h2 class="text-lg font-semibold">{{ $blockId ? 'Изменить интервал' : 'Новый интервал' }}</h2>
                <label class="block text-sm">Название
                    <input wire:model="title" maxlength="120" class="mt-1 min-h-11 w-full rounded-xl border border-black/10 bg-white px-3">
                </label>
                @error('title')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <label class="block text-sm">День
                    <select wire:model.live="weekday" class="mt-1 min-h-11 w-full rounded-xl border border-black/10 bg-white px-3">
                        @foreach($days as $day => $label)<option value="{{ $day }}">{{ $label }}</option>@endforeach
                    </select>
                </label>
                @unless($blockId)
                    <fieldset>
                        <legend class="mb-2 text-sm">Добавить в другие дни</legend>
                        <div class="flex flex-wrap gap-1">
                            @foreach($days as $day => $label)
                                @if($day !== (int) $weekday)
                                    <label class="flex min-h-11 items-center gap-1 rounded-full bg-white px-3 text-sm">
                                        <input type="checkbox" wire:model="repeatDays" value="{{ $day }}">{{ $label }}
                                    </label>
                                @endif
                            @endforeach
                        </div>
                    </fieldset>
                @endunless
                <div class="grid grid-cols-2 gap-3">
                    <label class="text-sm">Начало
                        <input type="time" wire:model="startsAt" required class="mt-1 min-h-11 w-full rounded-xl border border-black/10 bg-white px-3">
                    </label>
                    <label class="text-sm">Конец
                        <input type="time" wire:model="endsAt" required class="mt-1 min-h-11 w-full rounded-xl border border-black/10 bg-white px-3">
                    </label>
                </div>
                @error('startsAt')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                @error('endsAt')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <div class="flex flex-wrap gap-2">
                    <button type="submit" class="tris-action-primary min-h-11 rounded-full px-5">Сохранить</button>
                    <button type="button" wire:click="cancel" class="min-h-11 px-3">Отмена</button>
                    @if($blockId)<button type="button" wire:click="remove" wire:confirm="Удалить этот еженедельный интервал?" class="min-h-11 px-3 text-red-700">Удалить</button>@endif
                </div>
            </form>
            </div>
        </div>
    @endif
</div>

<style>
.work-week-grid{min-width:660px}
.work-week-heading,.work-week-body{display:grid;grid-template-columns:52px repeat(7,minmax(0,1fr))}
.work-week-heading{position:sticky;top:0;z-index:2;background:#f7f9fc;text-align:center;padding:12px 0;font-size:14px}
.work-week-hours span{display:block;height:60px;font-size:11px;color:#777;padding:3px}
.work-week-column{position:relative;border-left:1px solid #e5e7eb}
.work-week-slot{display:block;width:100%;height:60px;border-bottom:1px solid #e5e7eb;background:transparent}
.work-week-block{position:absolute;left:2px;right:2px;z-index:1;overflow:hidden;border-radius:8px;background:#dcebfC;color:#25476c;text-align:left;padding:3px;font-size:11px;line-height:1.2}
.work-week-block strong,.work-week-block span{display:block;overflow:hidden;text-overflow:ellipsis}
</style>
