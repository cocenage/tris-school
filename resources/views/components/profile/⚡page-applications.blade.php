<?php

use App\Models\DayOffRequest;
use App\Models\ApartmentAccessRequest;
use App\Services\Apartments\ApartmentAccessRequests;
use App\Models\FeedbackSuggestion;
use App\Models\InventoryRequest;
use App\Models\SalaryQuestion;
use App\Models\ScheduleQuestion;
use App\Models\VacationRequest;
use App\Models\RequestWorkflow;
use App\Services\Forms\RequestLifecycle;
use App\Services\Forms\RequestWorkflowService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Livewire\Component;
use Livewire\WithPagination;
use App\Support\CollectionPagination;
use Livewire\Attributes\Locked;

new class extends Component
{
    use WithPagination;

    public string $search = '';
    public string $tab = 'all';
    public array $categories = [];

    #[Locked]
    public ?string $openRequest = null;

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'tab', 'categories'], true)) {
            $this->resetPage();
        }
    }

    public function mount(): void
    {
        $target = request()->query('request');
        if (! is_string($target) || ! preg_match('/^(inventory|salary|day_off|vacation|schedule|feedback|apartment_access):([1-9][0-9]{0,17})$/D', $target, $matches)) {
            return;
        }
        if ($this->requests->contains(fn ($record) => $record->request_type.':'.$record->id === $target)) {
            $this->openRequest = $target;
            $index = $this->requests->search(fn ($record) => $record->request_type.':'.$record->id === $target);
            if ($index !== false) {
                $this->setPage(intdiv($index, 20) + 1);
            }
        }
    }

    #[On('request-workflow-changed')]
    public function refreshRequests(): void
    {
        unset($this->workflowCards);
    }

    #[Computed]
    public function workflowCards(): Collection
    {
        if (!RequestWorkflowService::available() || app(\App\Services\RolePreviewContext::class)->isActive()) return collect();
        $actor = auth()->user();
        $service = app(RequestWorkflowService::class);
        $flows = RequestWorkflow::where('employee_id', $actor->id)->with('responsible')->get()
            ->concat($service->staffQueue($actor)->with(['responsible', 'employee'])->get());
        return $flows->keyBy(fn ($flow) => $flow->kind.':'.$flow->request_id);
    }

    public function markRequestSeen(string $kind, int $id): void
    {
        app(\App\Services\RolePreviewContext::class)->assertWritable();
        if ($kind === 'apartment_access' && ApartmentAccessRequests::available()) {
            $model = ApartmentAccessRequest::class;
        } elseif (isset(RequestLifecycle::TYPES[$kind])) {
            $model = RequestLifecycle::TYPES[$kind][0];
        } else {
            return;
        }
        $seenAt = now();
        $owned = $model::query()->whereKey($id)->where('user_id', auth()->id());
        if (! (clone $owned)->exists()) return;
        (clone $owned)->whereNull('answer_seen_at')
            ->where(function ($query) {
                $query->whereNotNull('answered_at')->orWhereNotNull('admin_comment')
                    ->orWhereIn('status', ['in_progress', 'approved', 'rejected', 'partially_approved', 'issued', 'partially_issued', 'cancelled', 'reviewed', 'closed']);
            })->toBase()->update(['answer_seen_at' => $seenAt]);
        \App\Services\Journal\JournalService::markRequestRead((int) auth()->id(), $kind, $id, $seenAt);
        $this->dispatch('tris-notifications-changed');
    }

    public function hasUnreadAnswer(object $request): bool
    {
        return $request->answer_seen_at === null && (
            filled($request->answered_at) || filled($request->admin_comment)
            || in_array($request->status, ['in_progress', 'approved', 'rejected', 'partially_approved', 'issued', 'partially_issued', 'cancelled', 'reviewed', 'closed'], true)
        );
    }

    public function getRequestsProperty(): Collection
    {
        $dayOffs = DayOffRequest::query()
            ->with(['days'])
            ->where('user_id', auth()->id())
            ->latest()
            ->get()
            ->map(function ($request) {
                $request->request_type = 'day_off';
                $request->request_type_label = 'Выходной';
                return $request;
            });

        $vacations = VacationRequest::query()
            ->with(['days'])
            ->where('user_id', auth()->id())
            ->latest()
            ->get()
            ->map(function ($request) {
                $request->request_type = 'vacation';
                $request->request_type_label = 'Отпуск';
                return $request;
            });

        $inventories = InventoryRequest::query()
            ->with(['lines'])
            ->where('user_id', auth()->id())
            ->latest()
            ->get()
            ->map(function ($request) {
                $request->request_type = 'inventory';
                $request->request_type_label = 'Инвентарь';
                return $request;
            });

        $salaryQuestions = SalaryQuestion::query()
            ->with('decisions')
            ->where('user_id', auth()->id())
            ->latest()
            ->get()
            ->map(function ($request) {
                $request->request_type = 'salary';
                $request->request_type_label = 'Зарплата';
                return $request;
            });

        $scheduleQuestions = ScheduleQuestion::query()
            ->with('decisions')
            ->where('user_id', auth()->id())
            ->latest()
            ->get()
            ->map(function ($request) {
                $request->request_type = 'schedule';
                $request->request_type_label = 'График';
                return $request;
            });

        $feedbackSuggestions = FeedbackSuggestion::query()
            ->with('decisions')
            ->where('user_id', auth()->id())
            ->latest()
            ->get()
            ->map(function ($request) {
                $request->request_type = 'feedback';
                $request->request_type_label = 'Отзыв';
                return $request;
            });

        $accessRequests = ApartmentAccessRequests::available() ? ApartmentAccessRequest::query()->where('user_id', auth()->id())->get()->each(function ($record) {
            $record->request_type = 'apartment_access';
            $record->request_type_label = 'Доступ к квартире';
        }) : collect();

        $staffRequests = collect();
        $actor = auth()->user();
        foreach ($this->workflowCards->where('employee_id', '!=', $actor->id)->groupBy('kind') as $kind => $flows) {
            $staffRequests = $staffRequests->concat(RequestLifecycle::TYPES[$kind][0]::query()
                ->whereKey($flows->pluck('request_id')->all())->with(RequestLifecycle::relations($kind))->get()
                ->each(fn ($record) => $record->request_type = $kind));
        }

        return $dayOffs
            ->concat($staffRequests)
            ->concat($accessRequests)
            ->concat($vacations)
            ->concat($inventories)
            ->concat($salaryQuestions)
            ->concat($scheduleQuestions)
            ->concat($feedbackSuggestions)
            ->each(fn ($request) => $request->request_lifecycle = app(RequestLifecycle::class)->describe($request, $request->request_type))
            ->sortByDesc(fn ($request) => $request->request_lifecycle['submitted_at'])
            ->values();
    }

    public function statusLabel(?string $status, ?string $requestType = null): string
    {
        return match ($status) {
            'approved' => 'одобрено',
            'rejected' => in_array($requestType, ['salary','schedule','inventory'], true) ? 'отказано' : 'отклонено',
            'partially_approved' => 'частично',
            'issued' => 'выдано',
            'partially_issued' => 'частично',
            'cancelled' => 'отменено',
            'in_progress' => 'в работе',
            'reviewed' => 'рассмотрено',
            'closed' => 'закрыто',
            default => 'на рассмотрении',
        };
    }

    public function statusBadgeClasses(?string $status): string
    {
        return match ($status) {
            'approved', 'issued', 'reviewed' => 'bg-[#EAF7EF] text-[#1F7A45]',
            'rejected', 'cancelled', 'closed' => 'bg-[#FDEDEC] text-[#C53B32]',
            'partially_approved', 'partially_issued' => 'bg-[#FFF4E5] text-[#B76A16]',
            default => 'bg-[#EEF4FF] text-[#2457A5]',
        };
    }

    public function dayStatusLabel(?string $status): string
    {
        return match ($status) {
            'approved' => 'одобрено',
            'rejected' => 'отказ',
            default => 'ожидает',
        };
    }

    public function dayStatusClasses(?string $status): string
    {
        return match ($status) {
            'approved' => 'text-[#1F7A45]',
            'rejected' => 'text-[#C53B32]',
            default => 'text-[#2457A5]',
        };
    }

    public function itemStatusLabel(?string $status): string
    {
        return match ($status) {
            'approved' => 'одобрено',
            'partially_approved' => 'частично одобрено',
            'rejected' => 'отказано',
            'issued' => 'выдано',
            'partially_issued' => 'частично',
            'cancelled' => 'не выдано',
            default => 'ожидает',
        };
    }

    public function itemStatusClasses(?string $status): string
    {
        return match ($status) {
            'approved', 'issued' => 'text-[#1F7A45]',
            'rejected', 'cancelled' => 'text-[#C53B32]',
            'partially_approved', 'partially_issued' => 'text-[#B76A16]',
            default => 'text-[#2457A5]',
        };
    }

    public function typeLabel(string $type): string
    {
        return match ($type) {
            'vacation' => 'Отпуск',
            'inventory' => 'Инвентарь',
            'salary' => 'Зарплата',
            'schedule' => 'График',
            'feedback' => 'Отзыв',
            default => 'Выходной',
        };
    }

    public function typeIcon(string $type): string
    {
        return match ($type) {
            'vacation' => '🏖',
            'inventory' => '📦',
            'salary' => '💰',
            'schedule' => '📅',
            'feedback' => '💡',
            default => '🌿',
        };
    }

    public function plusUrl(): string
    {
        return route('page-profile.applications');
    }

    public function daysWord(int $count): string
    {
        return match (true) {
            $count % 10 === 1 && $count % 100 !== 11 => 'день',
            in_array($count % 10, [2, 3, 4]) && ! in_array($count % 100, [12, 13, 14]) => 'дня',
            default => 'дней',
        };
    }

    public function positionsWord(int $count): string
    {
        return match (true) {
            $count % 10 === 1 && $count % 100 !== 11 => 'позиция',
            in_array($count % 10, [2, 3, 4]) && ! in_array($count % 100, [12, 13, 14]) => 'позиции',
            default => 'позиций',
        };
    }

    public function filesWord(int $count): string
    {
        return match (true) {
            $count % 10 === 1 && $count % 100 !== 11 => 'файл',
            in_array($count % 10, [2, 3, 4]) && ! in_array($count % 100, [12, 13, 14]) => 'файла',
            default => 'файлов',
        };
    }

    public function requestRange(object $request): string
    {
        $days = $request->days->sortBy('date')->values();

        if ($days->isEmpty()) {
            return 'Даты не указаны';
        }

        $first = Carbon::parse($days->first()->date);
        $last = Carbon::parse($days->last()->date);

        if ($first->isSameDay($last)) {
            return $first->translatedFormat('d F');
        }

        if ($first->isSameMonth($last)) {
            return $first->translatedFormat('d') . '–' . $last->translatedFormat('d F');
        }

        return $first->translatedFormat('d F') . ' – ' . $last->translatedFormat('d F');
    }
    public function categoryLabels(): array
    {
        return [
            'inventory' => 'Инвентарь',
            'salary' => 'Зарплата',
            'day_off' => 'Выходной',
            'vacation' => 'Отпуск',
            'schedule' => 'График',
            'feedback' => 'Обратная связь',
            'apartment_access' => 'Доступ к квартире',
        ];
    }

    public function titleFor(string $type): string
    {
        return match ($type) {
            'inventory' => 'Запрос инвентаря',
            'salary' => 'Вопрос по зарплате',
            'day_off' => 'Запрос выходного',
            'vacation' => 'Заявка на отпуск',
            'schedule' => 'Вопрос по графику работы',
            'feedback' => 'Обратная связь',
            'apartment_access' => 'Запрос доступа к квартире',
            default => 'Заявка',
        };
    }

    public function subtitleFor(object $request): string
    {
        return match ($request->request_type) {
            'inventory' => $request->lines->count().' '.$this->positionsWord($request->lines->count()),
            'day_off', 'vacation' => $this->requestRange($request).' · '.$request->days->count().' '.$this->daysWord($request->days->count()),
            'apartment_access' => $request->apartment_name,
            default => $request->type ?: 'Без категории',
        };
    }

    public function statusGroup(?string $status): string
    {
        return match ($status) {
            'partially_approved', 'partially_issued' => 'partial',
            'approved', 'issued', 'reviewed', 'rejected', 'cancelled', 'closed', 'in_progress' => $status,
            default => 'pending',
        };
    }

    public function tone(?string $status): string
    {
        return match ($this->statusGroup($status)) {
            'approved', 'issued', 'reviewed' => 'green',
            'rejected' => 'red',
            'partial' => 'orange',
            'cancelled', 'closed' => 'neutral',
            default => 'blue',
        };
    }

    public function label(string $value): string
    {
        return mb_strtoupper(mb_substr($value, 0, 1)).mb_substr($value, 1);
    }

    public function isActive(object $request): bool
    {
        return ! $request->request_lifecycle['completed'];
    }

    public function toggleCategory(string $category): void
    {
        if (! array_key_exists($category, $this->categoryLabels())) {
            return;
        }

        $selected = array_values(array_intersect(array_keys($this->categoryLabels()), $this->categories));
        $this->categories = in_array($category, $selected, true)
            ? array_values(array_diff($selected, [$category]))
            : [...$selected, $category];

        if (count($this->categories) === count($this->categoryLabels())) {
            $this->categories = [];
        }
        $this->resetPage();
    }

    public function resetCategories(): void
    {
        $this->reset('categories');
        $this->resetPage();
    }

    public function resetListFilters(): void
    {
        $this->reset('search', 'categories');
        $this->resetPage();
    }

    public function searchText(object $request): string
    {
        $parts = [
            $this->titleFor($request->request_type), $this->subtitleFor($request),
            $this->statusLabel($request->status, $request->request_type), $request->request_lifecycle['label'],
            $request->comment, $request->reason, $request->admin_comment,
            $request->created_at?->translatedFormat('d F Y H:i'),
            $request->created_at?->format('d.m.Y'),
        ];

        if ($request->request_type === 'inventory') {
            foreach ($request->lines as $line) {
                array_push($parts, $line->item_name, $line->variant_label, $line->admin_comment, $this->itemStatusLabel($line->status));
            }
        } elseif (in_array($request->request_type, ['day_off', 'vacation'], true)) {
            foreach ($request->days as $day) {
                array_push($parts, Carbon::parse($day->date)->translatedFormat('d F Y'), Carbon::parse($day->date)->format('d.m.Y'), $day->admin_comment, $this->dayStatusLabel($day->status));
            }
        }

        return mb_strtolower(implode(' ', array_filter($parts, fn ($part) => is_scalar($part))));
    }

    public function filteredRequests(Collection $requests): Collection
    {
        $words = preg_split('/\s+/u', mb_strtolower(trim($this->search)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $items = $requests->filter(function ($request) use ($words) {
            if ($this->tab === 'active' && ! $this->isActive($request)) return false;
            if ($this->tab === 'completed' && $this->isActive($request)) return false;
            if ($this->categories && ! in_array($request->request_type, $this->categories, true)) return false;
            if (! $words) return true;
            $haystack = $this->searchText($request);
            foreach ($words as $word) {
                if (! str_contains($haystack, $word)) return false;
            }
            return true;
        });

        return $items->values();
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>

@php
    $requests = $this->requests;
    $visible = $this->filteredRequests($requests);
    $requestPage = CollectionPagination::make($visible, $this->getPage(), 20);
    $today = Carbon::now('Europe/Rome')->startOfDay();
    $previousRequestDay = null;
    $requestFlows = $this->workflowCards;
    $filterCount = count($categories);
@endphp

<div class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#171717]">
    <div x-data x-init="$nextTick(() => {
        try {
            const raw = sessionStorage.getItem('tris-request-success');
            if (!raw) return;
            sessionStorage.removeItem('tris-request-success');
            const notice = JSON.parse(raw);
            if (notice?.type === 'success') window.dispatchEvent(new CustomEvent('toast', { detail: notice }));
        } catch (e) {}
    })" hidden></div>
    @php
        $total = $visible->count();
        $totalLabel = $total.' '.match(true) {
            $total % 10 === 1 && $total % 100 !== 11 => 'запись',
            in_array($total % 10, [2,3,4]) && !in_array($total % 100, [12,13,14]) => 'записи',
            default => 'записей',
        };
    @endphp
    <x-mobile.page-header title="Заявки" :subtitle="$totalLabel" class="mb-5" />
    <div class="flex items-center gap-2.5">
        <x-mobile.search-bar wire:model.live.debounce.250ms="search" placeholder="Поиск заявок" />
        <x-mobile.filter-button data-sheet-open="tris-sheet-requestFilters" onclick="document.getElementById('tris-sheet-requestFilters').showModal(); this.setAttribute('aria-expanded', 'true')" aria-expanded="false" aria-controls="tris-sheet-requestFilters" aria-haspopup="dialog" :count="$filterCount" label="Категории заявок" />
    </div>
    <x-mobile.segmented-tabs :options="['all' => 'Все', 'active' => 'Активные', 'completed' => 'Завершённые']"
        :selected="$tab" model="tab" label="Раздел заявок" class="mt-[15px] mb-[26px]" />

    <x-mobile.applied-filters :options="$this->categoryLabels()" :selected="$categories" reset-action="resetCategories" class="-mt-3 mb-4" />

    <div wire:key="request-tab-{{ $tab }}" class="tris-mobile-tab-panel space-y-[12px]" aria-live="polite">
        @forelse($requestPage as $request)
            @php
                $activeWorkflow = $requestFlows->get($request->request_type.':'.$request->id);
                $ownRequest = (int) $request->user_id === (int) auth()->id();
                $subtitle = $ownRequest ? $this->subtitleFor($request) : $activeWorkflow?->employee?->name;
                $submitted = $request->request_lifecycle['submitted_at']?->copy()->timezone('Europe/Rome');
                $requestDay = $submitted?->toDateString() ?? 'unknown';
                $showDayHeading = $requestDay !== $previousRequestDay;
                $previousRequestDay = $requestDay;
                $dayHeading = match (true) {
                    $submitted === null => 'Дата не указана',
                    $submitted->isSameDay($today) => 'Сегодня',
                    $submitted->isSameDay($today->copy()->subDay()) => 'Вчера',
                    default => $submitted->translatedFormat($submitted->year === $today->year ? 'j F' : 'j F Y'),
                };
            @endphp
            @if($showDayHeading)
                <h2 wire:key="request-day-{{ $requestDay }}" class="{{ $loop->first ? 'pt-0' : 'pt-3' }} px-1 text-[14px] font-medium text-[#777777]">{{ $dayHeading }}</h2>
            @endif
            <x-mobile.expandable-card wire:key="request-{{ $request->request_type }}-{{ $request->id }}"
                :initially-expanded="$openRequest === $request->request_type.':'.$request->id" :unread="$ownRequest && $this->hasUnreadAnswer($request)"
                x-on:tris-card-opened="$wire.markRequestSeen('{{ $request->request_type }}', {{ $request->id }})"
                :title="$this->titleFor($request->request_type)" :subtitle="$subtitle"
                :status="$activeWorkflow && $activeWorkflow->stage !== 'closed' ? $activeWorkflow->stageLabel().($activeWorkflow->due_at?->isPast() ? ' · Просрочено' : '') : $request->request_lifecycle['label']"
                :tone="$request->request_lifecycle['tone']" :date="$submitted?->format('H:i')">
                <x-slot:icon><x-mobile.request-icon :type="$request->request_type" /></x-slot:icon>
                @if($request->request_type === 'apartment_access')
                    <p class="text-sm break-words">{{ $request->comment }}</p>
                    @if($request->status === 'approved')
                        <p class="text-sm text-[#777777]">{{ $request->expires_at ? 'Доступ до '.$request->expires_at->timezone('Europe/Rome')->format('d.m.Y H:i') : 'Бессрочный доступ' }}</p>
                        @if(AppModelsApartment::find($request->apartment_id) && app(AppServicesApartmentsApartmentAccessService::class)->visibleQuery(auth()->user())->whereKey($request->apartment_id)->exists())
                            <a href="{{ route('page-apartments.show', $request->apartment_id) }}" wire:navigate class="block text-sm font-semibold">Открыть квартиру →</a>
                        @endif
                    @endif
                @elseif($request->request_type === 'inventory')
                    @if(filled($request->comment))
                        <div class="text-sm"><div class="mb-1 text-xs text-[#737373]">Комментарий</div><div class="whitespace-pre-wrap break-words">{{ $request->comment }}</div></div>
                    @endif
                    <div class="divide-y divide-[#EAEAEA]">
                        @foreach($request->lines as $item)
                            <x-mobile.decision-row
                                :title="$item->item_name.($item->variant_label ? ' · '.$item->variant_label : '')"
                                :status="$this->label($this->itemStatusLabel($item->status))"
                                :tone="$item->status === 'cancelled' ? 'red' : $this->tone($item->status)"
                                :description="'Запрошено: '.$item->requested_qty.' · '.($request->telegram_review_version !== null ? 'Согласовано: '.($item->approved_qty ?? '—') : 'Выдано: '.$item->issued_qty)"
                                :comment="$item->admin_comment" />
                        @endforeach
                    </div>
                @elseif(in_array($request->request_type, ['day_off','vacation'], true))
                    @if(filled($request->reason))
                        <div class="text-sm"><div class="mb-1 text-xs text-[#737373]">Причина</div><div class="whitespace-pre-wrap break-words">{{ $request->reason }}</div></div>
                    @endif
                    <div class="divide-y divide-[#EAEAEA]">
                        @foreach($request->days->sortBy('date') as $day)
                            <x-mobile.decision-row
                                :title="Carbon::parse($day->date)->translatedFormat('j F Y')"
                                :status="$this->label($this->dayStatusLabel($day->status))"
                                :tone="$this->tone($day->status)" :comment="$day->admin_comment" />
                        @endforeach
                    </div>
                @else
                    @if(filled($request->comment))
                        <div class="text-sm"><div class="mb-1 text-xs text-[#737373]">Обращение</div><div class="whitespace-pre-wrap break-words leading-relaxed">{{ $request->comment }}</div></div>
                    @endif
                    @if(!empty($request->attachments))
                        <x-mobile.request-attachments :kind="$request->request_type" :request-id="$request->id" :attachments="$request->attachments" />
                    @endif
                @endif
                @if($flow = $requestFlows->get($request->request_type.':'.$request->id))
                    <livewire:request-workflow-chat :workflow-id="$flow->id" :key="'employee-chat-'.$flow->id" />
                @endif
                <x-mobile.request-result :lifecycle="$request->request_lifecycle" :comment="$request->admin_comment" />
            </x-mobile.expandable-card>
        @empty
            @php
                $hasFilters = filled(trim($search)) || $filterCount > 0;
                [$emptyTitle, $emptyDescription] = match (true) {
                    $requests->isEmpty() => ['Пока нет заявок', 'Здесь появится история ваших обращений.'],
                    $hasFilters => ['Ничего не найдено', 'Попробуйте другой запрос или измените фильтры.'],
                    $tab === 'active' => ['Всё рассмотрено', 'Новых заявок в работе пока нет.'],
                    $tab === 'completed' => ['Пока без решений', 'Рассмотренные заявки появятся здесь.'],
                    default => ['Ничего не найдено', 'Попробуйте изменить условия поиска.'],
                };
            @endphp
            <x-mobile.empty-state :title="$emptyTitle" :description="$emptyDescription">
                @if($requests->isNotEmpty() && $hasFilters)
                    <button type="button" wire:click="resetListFilters" class="tris-mobile-press rounded-full bg-white px-4 py-2.5 text-[13px] font-semibold text-[#2A1F1A]">Сбросить фильтры</button>
                @endif
            </x-mobile.empty-state>
        @endforelse
    </div>

    <x-mobile.pagination :paginator="$requestPage" class="mt-5" />

    @if(auth()->user()?->isApproved() && auth()->user()->is_active && in_array(auth()->user()->role, ['cleaner', 'supervisor', 'admin'], true) && !app(\App\Services\RolePreviewContext::class)->isActive())
        <x-mobile.page-action-bar class="tris-request-actions">
            <button type="button" class="tris-action-primary" data-sheet-open="tris-sheet-requestCreate"
                aria-controls="tris-sheet-requestCreate" aria-expanded="false" aria-haspopup="dialog">
                Новая заявка
            </button>
        </x-mobile.page-action-bar>
    @endif

    <x-mobile.bottom-sheet title="Новая заявка" ref="requestCreate" wire:ignore.self>
        <div class="divide-y divide-[#EAEAEA]">
            @foreach([
                ['day_off', 'page-applications.weekend', 'Запрос выходного'],
                ['vacation', 'page-applications.vacation', 'Заявка на отпуск'],
                ['salary', 'page-applications.salary', 'Вопрос по зарплате'],
                ['schedule', 'page-applications.schedule', 'Вопрос по графику работы'],
                ['inventory', 'page-applications.inventory', 'Запрос инвентаря'],
                ['feedback', 'page-applications.feedback', 'Обратная связь'],
            ] as [$type, $route, $label])
                <a href="{{ route($route) }}" class="tris-mobile-press flex min-h-16 items-center gap-3 py-3 text-[#2A1F1A]">
                    <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-[#F5F5F5]">
                        <x-mobile.request-icon :type="$type" />
                    </span>
                    <span class="flex-1 text-[15px] font-medium">{{ $label }}</span>
                    <x-heroicon-o-chevron-right class="size-4 text-[#777777]" />
                </a>
            @endforeach
        </div>
    </x-mobile.bottom-sheet>

    <x-mobile.bottom-sheet title="Фильтры" ref="requestFilters" compact-typography wire:ignore.self>
        <div class="mb-2.5 text-[13px] font-medium leading-5 text-[#777777]">Категории</div>
        <x-mobile.category-filter compact :options="$this->categoryLabels()" :selected="$categories" class="pb-[max(12px,env(safe-area-inset-bottom))]" />
    </x-mobile.bottom-sheet>
</div>
