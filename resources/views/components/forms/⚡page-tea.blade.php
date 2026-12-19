<?php

use App\Models\TeaMeeting;
use App\Models\TeaCategory;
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
        abort_if($this->planning || $this->record()?->submitted_at, 403);
        if ($this->categoryId !== $id) {
            $this->categoryId = $id;
            $this->updatedCategoryId();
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
        $this->questions = TeaCategory::find($this->categoryId)?->questions ?? [];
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
                abort_if($planning || $row->submitted_at || $row->employee_id != $this->employeeId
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
                $this->validate(['categoryId'=>'required|integer']);
                $category = TeaCategory::lockForUpdate()->find($this->categoryId);
                if (!$category || !$this->questions || $category->questions !== $this->questions) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['categoryId'=>'Вопросы изменились. Выберите категорию заново.']);
                }
                $snapshot = [];
                foreach ($this->questions as $i=>$question) {
                    $this->validate(["answers.$i"=>'required|string|max:10000'],["answers.$i.required"=>'Введите ответ.']);
                    $snapshot[] = ['question'=>$question,'answer'=>trim($this->answers[$i])];
                }
                $row->fill(['category_id'=>$category->id,'category'=>$category->name,'answers'=>$snapshot,'submitted_at'=>now()]);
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
            'categories'=>$this->planning || $row?->submitted_at ? collect() : TeaCategory::orderBy('name')->get(),
        ];
    }
};
?>
<div class="tris-request-form min-h-full bg-[#F5F5F5] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif]">
    <form wire:submit="save" class="mx-auto max-w-2xl px-5 pb-8 pt-[42px] sm:px-6">
        <h1 class="mb-4 text-[32px] font-semibold leading-tight tracking-[-0.045em]">Чаепитие</h1>
        @php
            $sent = (bool) $row?->submitted_at;
            $people = fn ($list) => $list->map(fn ($person) => [
                'id'=>$person->id, 'name'=>$person->name, 'thumbnail'=>$person->avatar_url,
            ])->values()->all();
            $fields = [
                'employeeId'=>['Сотрудник','selectEmployee',$people($row ? collect([$row->cleaner]) : $employees),$employeeId,(bool)$row],
                'hostId'=>['Ведущий','selectHost',$people($planning ? $hosts : collect([$row?->supervisor ?? auth()->user()])),$hostId,!$planning],
            ];
            $categoryOptions = $sent ? [['id'=>1,'name'=>$row->category]] : $categories->map->only(['id','name'])->values()->all();
        @endphp
        <section class="rounded-[24px] bg-white p-1" aria-label="Данные чаепития">
            @foreach($fields as $field=>[$label,$action,$items,$value,$locked])
                <div wire:key="tea-{{ $field }}" x-data="trisFocusField" data-focus-field="search" data-focus-action="{{ $action }}"
                    data-focus-props="{{ json_encode(['id'=>'tea-'.$field,'label'=>$label,'placeholder'=>'Поиск по имени','kind'=>'person','items'=>$items,'modelValue'=>$value,'disabled'=>$locked,'error'=>$errors->first($field)], JSON_INVALID_UTF8_SUBSTITUTE) }}">
                    <div wire:ignore data-focus-field-mount></div>
                </div>
                <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            @endforeach
            <div wire:key="tea-date" x-data="trisFocusField" data-focus-field="date" data-focus-action="date"
                data-focus-props="{{ json_encode(['id'=>'tea-date','label'=>'Дата чаепития','modelValue'=>$date,'disabled'=>(bool)$row,'maxDate'=>$planning ? '' : now('Europe/Rome')->toDateString(),'error'=>$errors->first('date')]) }}">
                <div wire:ignore data-focus-field-mount></div>
            </div>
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
            @elseif($categoryOptions)
                <div wire:key="tea-category" x-data="trisFocusField" data-focus-field="search" data-focus-action="selectCategory"
                    data-focus-props="{{ json_encode(['id'=>'tea-category','label'=>'Категория','placeholder'=>'Выбрать категорию','kind'=>'control','items'=>$categoryOptions,'modelValue'=>$sent ? 1 : $categoryId,'disabled'=>$sent,'error'=>$errors->first('categoryId')], JSON_INVALID_UTF8_SUBSTITUTE) }}">
                    <div wire:ignore data-focus-field-mount></div>
                </div>
            @else
                <p class="px-3 py-4 text-[14px] text-[#777]">Категорий пока нет. Их можно добавить в админке в разделе «Чаепития».</p>
            @endif
        </section>
        @unless($planning)
            <div class="mt-4 space-y-4">
                @foreach($row?->answers ?? $questions as $i=>$question)
                    <article wire:key="tea-answer-{{ $categoryId }}-{{ $i }}" class="scroll-mt-24 rounded-[24px] bg-white px-3.5 py-3 @error('answers.'.$i) ring-1 ring-[#F0CACA] @enderror">
                        <h3 id="tea-label-{{ $i }}" class="px-1 text-[16px] font-semibold leading-[1.4] tracking-[-0.02em]">{{ $sent ? $question['question'] : $question }}</h3>
                        @if($sent)
                            <p class="whitespace-pre-wrap break-words px-1 pt-3 text-[16px] leading-5">{{ $question['answer'] }}</p>
                        @else
                            <textarea wire:model="answers.{{ $i }}" aria-labelledby="tea-label-{{ $i }}" required rows="1" maxlength="10000" placeholder="Написать ответ…"
                                class="focus-comment block min-h-11 w-full resize-none rounded-none border-0 bg-transparent px-1 py-3 text-[16px] leading-5 text-[#2A1F1A] outline-none placeholder:text-[#858585] focus:border-0 focus:ring-0" style="field-sizing:content;max-height:12rem;box-shadow:none"></textarea>
                        @endif
                    </article>
                @endforeach
            </div>
        @endunless
        @if($errors->any())<p role="alert" class="mt-3 text-sm text-[#C53B32]">{{ $errors->first() }}</p>@endif
        <x-mobile.page-action-bar class="tris-shift-actions" :back="$planning || ($row && !$sent) ? route('page-home',['planner'=>1]) : route('page-checks')">
            @unless($sent)
                <button type="submit" class="tris-action-primary" wire:loading.attr="disabled" @disabled(!$planning && !$questions)>
                    <span wire:loading.remove wire:target="save">{{ $planning ? 'Создать задачу' : 'Отправить' }}</span>
                    <span wire:loading wire:target="save">Отправляем…</span>
                </button>
            @endunless
        </x-mobile.page-action-bar>
    </form>
</div>
