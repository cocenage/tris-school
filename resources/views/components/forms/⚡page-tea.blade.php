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
        <section class="rounded-[24px] bg-white p-1">
            @foreach(['employeeId'=>['Сотрудник',$employees,$row?->cleaner?->name], 'hostId'=>['Ведущий',$hosts,$row?->supervisor?->name ?? auth()->user()->name]] as $field=>[$label,$choices,$text])
                <label class="mx-3 flex min-h-14 items-center justify-between gap-3 border-b border-[#EEEEEE] text-[15px] font-medium">
                    <span class="text-[#777]">{{ $label }}</span>
                    @if($row || (!$planning && $field==='hostId'))
                        {{ $text }}
                    @else
                        <select required wire:model.live="{{ $field }}" class="min-w-0 flex-1 border-0 bg-transparent text-right">
                            <option value="">Выбрать</option>
                            @foreach($choices as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach
                        </select>
                    @endif
                </label>
            @endforeach
            <label class="mx-3 flex min-h-14 items-center justify-between border-b border-[#EEEEEE] text-[15px] font-medium">
                <span class="text-[#777]">Дата</span>
                @if($row){{ implode('.',array_reverse(explode('-',$row->held_on))) }}
                @else<input type="date" required wire:model="date" @unless($planning) max="{{ now('Europe/Rome')->toDateString() }}" @endunless class="border-0 bg-transparent">@endif
            </label>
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
            @else
                <label class="mx-3 flex min-h-14 items-center justify-between gap-3 text-[15px] font-medium">
                    <span class="text-[#777]">Категория</span>
                    @if($row?->submitted_at){{ $row->category }}
                    @else
                        <select required wire:model.live="categoryId" class="min-w-0 flex-1 border-0 bg-transparent text-right">
                            <option value="">{{ $categories->isEmpty() ? 'Нет категорий' : 'Выбрать' }}</option>
                            @foreach($categories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach
                        </select>
                    @endif
                </label>
                @foreach($row?->answers ?? $questions as $i=>$question)
                    <div wire:key="tea-{{ $categoryId }}-{{ $i }}" class="mx-3 h-px bg-[#EEEEEE]"></div>
                    <div wire:key="answer-{{ $categoryId }}-{{ $i }}" class="rounded-[18px] px-3 py-3">
                        <label class="block text-[12px] leading-5 text-[#777]">{{ $row?->submitted_at ? $question['question'] : $question }}
                            @if($row?->submitted_at)
                                <span class="block whitespace-pre-wrap break-words pt-1 text-[16px] text-[#2A1F1A]">{{ $question['answer'] }}</span>
                            @else
                                <textarea required wire:model="answers.{{ $i }}" rows="3" maxlength="10000" class="block w-full resize-none rounded-none border-0 bg-transparent p-0 pt-1 text-[16px] leading-5 text-[#2A1F1A] outline-none placeholder:text-[#858585] focus:ring-0" placeholder="Написать ответ…"></textarea>
                            @endif
                        </label>
                    </div>
                @endforeach
            @endif
        </section>
        @if($errors->any())<p role="alert" class="mt-3 text-sm text-[#C53B32]">{{ $errors->first() }}</p>@endif
        @unless($row?->submitted_at)
            <div class="mt-5"><button type="submit" class="tris-action-primary" wire:loading.attr="disabled">{{ $planning ? 'Создать задачу' : 'Отправить' }}</button></div>
        @endunless
    </form>
</div>
