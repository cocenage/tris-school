<?php

use App\Models\TeaMeeting;
use App\Models\TeaCategory;
use App\Filament\Resources\TeaCategories\TeaCategoryResource;
use App\Models\User;
use App\Services\EmployeeDossier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked] public bool $planning = false;
    #[Locked] public ?int $meetingId = null;
    #[Locked] public string $submission;
    #[Locked] public array $questions = [];
    #[Locked] public bool $editing = false;
    public ?int $employeeId = null;
    public ?int $hostId = null;
    public ?int $categoryId = null;
    public string $date = '';
    public string $time = '';
    public string $description = '';
    public string $map = '';
    public array $answers = [];

    public function boot(): void
    {
        abort_unless(TeaMeeting::manager(auth()->user()),403);
    }

    public function mount(?int $meeting = null): void
    {
        $this->planning = request()->routeIs('tea.plan');
        $this->submission = (string) Str::uuid();
        $this->meetingId = $meeting;
        $row = $this->record();
        $this->hostId = $row?->host_id ?? auth()->id();
        $this->employeeId = $row?->employee_id;
        $this->date = $row?->held_on ?? ($this->planning ? request()->string('date')->toString() : '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$this->date)) {
            $this->date = now('Europe/Rome')->toDateString();
        }
    }

    private function record(): ?TeaMeeting
    {
        if (!$this->meetingId) return null;
        $row = TeaMeeting::with(['cleaner','supervisor'])->findOrFail($this->meetingId);
        $row->authorizeReader(auth()->user());
        return $row;
    }

    public function selectEmployee(int $id): void
    {
        abort_if($this->meetingId, 403);
        $this->employeeId = $id;
        $this->updatedEmployeeId();
    }

    public function selectHost(int $id): void
    {
        abort_unless($this->planning, 403);
        $this->hostId = $id;
    }

    public function selectCategory(int $id): void
    {
        $row = $this->record();
        abort_if($this->planning || ($row?->submitted_at && (! $this->editing || ! $row->canEditSubmitted(auth()->user()))), 403);
        if ($this->categoryId !== $id) {
            $this->categoryId = $id;
            $this->updatedCategoryId();
        }
    }

    public function startEditing(): void
    {
        $row = $this->record();
        abort_unless($row?->canEditSubmitted(auth()->user()), 403);
        $this->editing = true;
        $this->categoryId = $row->category_id;
        $this->questions = TeaCategory::blocks($row->answers);
        $this->answers = [];
        foreach ($row->answers ?? [] as $i => $block) {
            if (isset($block['answer'])) {
                $this->answers[$i] = $block['answer'];
            }
        }
    }

    public function updatedEmployeeId(): void
    {
        if ($this->planning && $this->employeeId) {
            $person = User::find($this->employeeId);
            if ($person && !EmployeeDossier::canView(User::find($this->hostId),$person)) {
                $this->hostId = auth()->id();
            }
        }
    }

    public function updatedCategoryId(): void
    {
        $this->reset('answers');
        $this->resetValidation();
        $this->questions = TeaCategory::where('is_active', true)->find($this->categoryId)?->questions ?? [];
        $this->questions = TeaCategory::blocks($this->questions);
    }

    public function save()
    {
        $actor = auth()->user();
        $planning = $this->planning;
        $this->validate([
            'date'=>['required','date_format:Y-m-d',...($planning ? [] : ['before_or_equal:'.now('Europe/Rome')->toDateString()])],
            'employeeId'=>'required|integer',
            'hostId'=>'required|integer|different:employeeId',
        ],['hostId.different'=>'Выберите другого ведущего.','date.before_or_equal'=>'Встреча ещё не состоялась.']);
        DB::transaction(function () use ($actor,$planning) {
            $row = $this->meetingId ? TeaMeeting::lockForUpdate()->findOrFail($this->meetingId)
                : new TeaMeeting(['creator_id'=>$actor->id,'submission'=>$this->submission]);
            if ($row->exists) {
                $row->authorizeReader($actor);
                abort_if($planning || ($row->submitted_at && (! $this->editing || ! $row->canEditSubmitted($actor)))
                    || $row->employee_id != $this->employeeId
                    || $row->host_id != $this->hostId || $row->held_on !== $this->date,403);
            }
            $people = User::activeStaff()->whereIn('id',[$this->hostId,$this->employeeId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $host = $people->get($this->hostId);
            $guest = $people->get($this->employeeId);
            abort_unless($host && $guest && TeaMeeting::allowed($actor,$guest,$this->date)
                && TeaMeeting::allowed($host,$guest,$this->date) && ($planning || $actor->is($host)),403);
            // Planned identity and date are immutable after scheduling.
            $row->fill(['host_id'=>$host->id,'employee_id'=>$guest->id,'held_on'=>$this->date]);
            if ($planning) {
                $this->validate(['time'=>'required|date_format:H:i','description'=>'nullable|string|max:4000','map'=>'nullable|url:https|max:2048']);
                $row->fill(['time'=>$this->time,'description'=>trim($this->description),'map_url'=>trim($this->map) ?: null]);
            } else {
                $sameCategory = $row->submitted_at && $this->editing && $this->categoryId === $row->category_id;
                if ($sameCategory) {
                    $expected = TeaCategory::blocks($row->answers);
                    $categoryName = $row->category;
                    $categoryId = $row->category_id;
                } else {
                    $this->validate(['categoryId'=>'required|integer']);
                    $category = TeaCategory::lockForUpdate()->find($this->categoryId);
                    $expected = TeaCategory::blocks($category?->questions);
                    $categoryName = $category?->name;
                    $categoryId = $category?->id;
                }
                if ((! $sameCategory && (! $category || ! $category->is_active)) || ! $this->questions || $expected !== $this->questions) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['categoryId'=>'Вопросы изменились. Выберите категорию заново.']);
                }
                $snapshot = [];
                foreach ($this->questions as $i=>$block) {
                    if ($block['type'] !== 'question') {
                        $snapshot[] = $block;
                        continue;
                    }
                    $this->validate(["answers.$i"=>'required|string|max:10000'],["answers.$i.required"=>'Введите ответ.']);
                    $snapshot[] = ['question'=>$block['text'],'answer'=>trim($this->answers[$i])];
                }
                $row->fill(['category_id'=>$categoryId,'category'=>$categoryName,'answers'=>$snapshot]);
                if (! $row->submitted_at) $row->submitted_at = now();
            }
            $row->save();
        });

        return redirect()->route($planning ? 'page-home' : 'page-checks',$planning ? ['planner'=>1,'date'=>$this->date] : []);
    }

    public function with(): array
    {
        $row = $this->record();
        $actor = auth()->user();
        $staff = $row ? collect() : User::activeStaff()->orderBy('name')->get();
        return [
            'row'=>$row,
            'employees'=>$staff->filter(fn($person)=>EmployeeDossier::canView($actor,$person)),
            'hosts'=>$staff->filter(fn($person)=>TeaMeeting::manager($person) && $person->id !== $this->employeeId
                && ($staff->firstWhere('id',$this->employeeId)?->role !== 'supervisor' || $person->isAdmin())),
            'categories'=>$this->planning || ($row?->submitted_at && ! $this->editing) ? collect() : TeaCategory::where('is_active', true)->orderBy('name')->get(),
        ];
    }
};
?>
<x-slot:header><div class="hidden"></div></x-slot:header>

<div class="tris-request-form min-h-full bg-[#F5F5F5] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif]">
    <form wire:submit="save" class="mx-auto max-w-2xl px-5 pb-8 pt-[42px] sm:px-6">
        <x-mobile.page-header title="Чаепитие" class="mb-4" />
        @php
            $sent = (bool) $row?->submitted_at;
            $answering = ! $sent || $editing;
            $canEdit = $sent && $row->canEditSubmitted(auth()->user());
            $people = fn ($list) => $list->map(fn ($person) => [
                'id'=>$person->id, 'name'=>$person->name, 'thumbnail'=>$person->avatar_url,
            ])->values()->all();
            $fields = [
                'employeeId'=>['Сотрудник','selectEmployee',$people($row ? collect([$row->cleaner]) : $employees),$employeeId,(bool)$row],
            ];
            if ($planning) {
                $fields['hostId'] = ['Ведущий','selectHost',$people($hosts),$hostId,false];
            }
            $categoryOptions = $categories->map->only(['id','name'])->values()->all();
        @endphp
        <section class="rounded-[24px] bg-white p-1" aria-label="Данные чаепития">
            @foreach($fields as $field=>[$label,$action,$items,$value,$locked])
                <div wire:key="tea-{{ $field }}" x-data="trisFocusField" data-focus-field="search" data-focus-action="{{ $action }}"
                    data-focus-props="{{ json_encode(['id'=>'tea-'.$field,'label'=>$label,'placeholder'=>'Поиск по имени','kind'=>'person','items'=>$items,'modelValue'=>$value,'disabled'=>$locked,'error'=>$errors->first($field)], JSON_INVALID_UTF8_SUBSTITUTE) }}">
                    <div wire:ignore data-focus-field-mount></div>
                </div>
                <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            @endforeach
            <label class="relative mx-3 flex min-h-14 items-center justify-between gap-3 text-[15px] font-medium">
                <span class="text-[#777]">Дата</span>
                <span class="flex items-center gap-2 tabular-nums">
                    {{ implode('.', array_reverse(explode('-', $date))) }}
                    @unless($row)<x-heroicon-o-chevron-right class="size-4 text-[#999]" />@endunless
                </span>
                @unless($row)
                    <input type="date" aria-label="Дата чаепития" wire:model.live="date" required
                        @unless($planning) max="{{ now('Europe/Rome')->toDateString() }}" @endunless
                        class="absolute inset-0 h-full w-full cursor-pointer opacity-0" onclick="try { this.showPicker?.() } catch (_) {}">
                @endunless
            </label>
            <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            @if($planning)
                <label class="mx-3 flex min-h-14 items-center justify-between border-b border-[#EEEEEE] text-[15px] font-medium">
                    <span class="text-[#777]">Время</span><input type="time" required wire:model="time" class="border-0 bg-transparent">
                </label>
                <label class="block px-3 py-3 text-[12px] text-[#777]">Описание
                    <textarea wire:model="description" rows="3" maxlength="4000" class="block w-full resize-none border-0 bg-transparent p-0 pt-1 text-[16px] text-[#2A1F1A]" placeholder="Добавить описание…"></textarea>
                </label>
                <label class="block px-3 py-3 text-[12px] text-[#777]">Место проведения
                    <input type="url" wire:model="map" placeholder="Ссылка на карту" class="block w-full border-0 bg-transparent p-0 pt-1 text-[16px] text-[#2A1F1A]">
                </label>
            @elseif($sent && !$editing)
                <p class="px-3 py-4 text-[15px] font-medium">{{ $row->category }}</p>
            @else
                <fieldset class="p-3">
                    <legend class="sr-only">Категория чаепития</legend>
                    <div class="flex flex-wrap gap-2">
                        @if($sent && $editing && !in_array($categoryId, array_column($categoryOptions, 'id'), true))
                            <span class="flex min-h-11 max-w-[15rem] items-center rounded-full bg-[#2A1F1A] px-4 py-2 text-[14px] font-medium text-white" title="{{ $row->category }}">
                                <span class="min-w-0 truncate">{{ $row->category }}</span>
                            </span>
                        @endif
                        @foreach($categoryOptions as $option)
                            <button type="button" wire:key="tea-option-{{ $option['id'] }}" wire:click="selectCategory({{ $option['id'] }})"
                                aria-pressed="{{ $categoryId === $option['id'] ? 'true' : 'false' }}" aria-label="{{ $option['name'] }}" title="{{ $option['name'] }}"
                                @class(['tris-mobile-press flex min-h-11 max-w-[15rem] items-center rounded-full px-4 py-2 text-[14px] font-medium',
                                    'bg-[#2A1F1A] text-white'=>$categoryId === $option['id'],
                                    'bg-[#F2F2F2] text-[#555555]'=>$categoryId !== $option['id']])><span class="min-w-0 truncate">{{ $option['name'] }}</span></button>
                        @endforeach
                        @if(!$categoryOptions)
                            <p class="px-1 py-2 text-[14px] text-[#777]">Категорий пока нет.</p>
                        @endif
                        @if(TeaCategoryResource::canAccess())
                            <a href="{{ TeaCategoryResource::getUrl('create') }}" aria-label="Добавить категорию чаепития" title="Добавить категорию"
                                class="tris-mobile-press flex size-11 items-center justify-center rounded-full bg-[#F2F2F2] text-[#555555]">
                                <x-heroicon-o-plus class="size-5" />
                            </a>
                        @endif
                    </div>
                </fieldset>
            @endif
        </section>
        @unless($planning)
            <div class="mt-4 space-y-4">
                @foreach(($answering ? $questions : ($row->answers ?? [])) as $i=>$block)
                    @php
                        $type = is_array($block) ? ($block['type'] ?? 'question') : 'question';
                        $text = is_array($block) ? ($block['text'] ?? $block['question'] ?? '') : $block;
                    @endphp
                    @if($type === 'heading')
                        <h2 wire:key="tea-heading-{{ $categoryId }}-{{ $i }}" class="px-1 pt-3 text-[18px] font-bold leading-6 break-words">{{ $text }}</h2>
                    @elseif($type === 'note')
                        <p wire:key="tea-note-{{ $categoryId }}-{{ $i }}" class="whitespace-pre-wrap break-words px-1 text-[14px] leading-6 text-[#666]">{{ $text }}</p>
                    @else
                        <article wire:key="tea-answer-{{ $categoryId }}-{{ $i }}" class="scroll-mt-24 rounded-[24px] bg-white px-3.5 py-3 @error('answers.'.$i) ring-1 ring-[#F0CACA] @enderror">
                            <h3 id="tea-label-{{ $i }}" class="px-1 text-[16px] font-semibold leading-[1.4] tracking-[-0.02em] break-words">{{ $text }}</h3>
                            @if(!$answering)
                                <p class="whitespace-pre-wrap break-words px-1 pt-3 text-[16px] leading-5">{{ $block['answer'] }}</p>
                            @else
                                <textarea wire:model="answers.{{ $i }}" aria-labelledby="tea-label-{{ $i }}" required rows="1" maxlength="10000" placeholder="Написать ответ…"
                                    class="focus-comment block min-h-11 w-full resize-none rounded-none border-0 bg-transparent px-1 py-3 text-[16px] leading-5 text-[#2A1F1A] outline-none placeholder:text-[#858585] focus:border-0 focus:ring-0" style="field-sizing:content;max-height:12rem;box-shadow:none"></textarea>
                            @endif
                        </article>
                    @endif
                @endforeach
            </div>
        @endunless
        @if($errors->any())<p role="alert" class="mt-3 text-sm text-[#C53B32]">{{ $errors->first() }}</p>@endif
        <x-mobile.page-action-bar class="tris-shift-actions" :back="$planning || ($row && !$sent) ? route('page-home',['planner'=>1]) : route('page-checks')">
            @if($answering)
                <button type="submit" class="tris-action-primary" wire:loading.attr="disabled" @disabled(!$planning && !$questions)>
                    <span wire:loading.remove wire:target="save">{{ $planning ? 'Создать задачу' : ($editing ? 'Сохранить изменения' : 'Отправить') }}</span>
                    <span wire:loading wire:target="save">Отправляем…</span>
                </button>
            @elseif($canEdit)
                <button type="button" wire:click="startEditing" class="tris-action-primary">Редактировать</button>
            @endif
        </x-mobile.page-action-bar>
    </form>
</div>
