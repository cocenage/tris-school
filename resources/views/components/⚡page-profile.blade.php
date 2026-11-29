<?php

use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use App\Services\UserApplicationBadgeService;
use App\Services\EmployeeProfileStatistics;
use App\Models\CalendarEvent;
use App\Models\DayOffRequestDay;
use App\Models\VacationRequest;
use App\Services\RolePreviewContext;
use App\Services\Authorization\SupervisorPanelAccess;
use App\Services\Calendar\EmployeeWorkCalendarManagementService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

new class extends Component
{
    public bool $profileEditOpen = false;
public bool $profileRequired = false;
    public ?string $profileName = null;
    public ?string $profileBirthday = null;
    public ?string $profileWorkStartedAt = null;
    public ?string $profileWorkStartedReason = null;

    public ?string $calendarBadge = null;
    public ?string $applicationsBadge = null;

    protected function toast(
        string $type,
        string $title,
        string $message = '',
        int $duration = 3500,
    ): void {
        $this->dispatch(
            'toast',
            type: $type,
            title: $title,
            message: $message,
            duration: $duration,
        );
    }

    public function mount(UserApplicationBadgeService $badgeService): void
    {
        $user = auth()->user();

        $this->applicationsBadge = $badgeService->label($user->id);
        $this->calendarBadge = $this->buildCalendarBadge();

        $this->fillProfileForm();

        $this->profileRequired = ! $this->isProfileComplete();

if ($this->profileRequired) {
    $this->profileEditOpen = true;
}
    }

protected function isProfileComplete(): bool
{
    $user = auth()->user();

    return filled($user->name)
        && filled($user->birthday)
        && filled($user->work_started_at);
}

    public function openProfileEdit(): void
    {
        $this->fillProfileForm();

        $this->profileEditOpen = true;
    }

    protected function fillProfileForm(): void
    {
        $user = auth()->user();

        $this->profileName = $user->name;
        $this->profileBirthday = $user->birthday?->format('Y-m-d');
        $this->profileWorkStartedAt = $user->work_started_at?->format('Y-m-d');
        $this->profileWorkStartedReason = null;
    }

    public function saveProfile(EmployeeWorkCalendarManagementService $calendarManagement): void
    {
        $workStartedChanged = ($this->profileWorkStartedAt ?: null) !== auth()->user()->work_started_at?->toDateString();
        $this->validate([
            'profileName' => ['required', 'string', 'max:255'],
            'profileBirthday' => ['required', 'date'],
            'profileWorkStartedAt' => ['required', 'date'],
            'profileWorkStartedReason' => $workStartedChanged
                ? ['required', 'string', 'max:1000']
                : ['nullable', 'string', 'max:1000'],
        ], [
            'profileName.required' => 'Введите имя.',
            'profileName.max' => 'Имя слишком длинное.',
            'profileBirthday.date' => 'Некорректная дата рождения.',
            'profileWorkStartedAt.date' => 'Некорректная дата начала работы.',
            'profileWorkStartedReason.required' => 'Укажите причину изменения даты начала работы.',
            'profileWorkStartedReason.max' => 'Причина не должна превышать 1000 символов.',
        ]);

        $user = auth()->user();
        $oldWorkStartedAt = $user->work_started_at;
        $newWorkStartedAt = Carbon::parse($this->profileWorkStartedAt, config('app.timezone', 'Europe/Rome'));

        DB::transaction(function () use ($user, $calendarManagement, $workStartedChanged, $oldWorkStartedAt, $newWorkStartedAt): void {
            $user->forceFill([
                'name' => trim($this->profileName),
                'birthday' => $this->profileBirthday ?: null,
            ])->save();

            if ($workStartedChanged) {
                $calendarManagement->recordProfileStartDateChange(
                    $user,
                    $oldWorkStartedAt,
                    $newWorkStartedAt,
                    $user,
                    (string) $this->profileWorkStartedReason,
                );
            }
        });

$this->profileRequired = false;
        $this->profileEditOpen = false;

        $this->toast(
            'success',
            'Профиль обновлён',
            'Данные успешно сохранены'
        );
        $this->profileWorkStartedReason = null;
    }

    protected function buildCalendarBadge(): ?string
    {
        Carbon::setLocale('ru');

        $startOffset = now()->hour >= 20 ? 1 : 0;

        for ($i = $startOffset; $i <= 7; $i++) {
            $day = now()->copy()->addDays($i)->startOfDay();
            $events = $this->eventsForDay($day);

            if ($events->isEmpty()) {
                continue;
            }

            $prefix = match (true) {
                $day->isToday() => 'Сегодня',
                $day->isTomorrow() => 'Завтра',
                default => $day->translatedFormat('j M'),
            };

            if ($events->count() === 1) {
                return $prefix . ': ' . $this->shortCalendarTitle($events->first()['title']);
            }

            return $prefix . ': ' . $events->count() . ' ' . $this->pluralEvents($events->count());
        }

        return 'Нет событий';
    }

    protected function shortCalendarTitle(string $title): string
    {
        $title = str_replace(' — ', ': ', $title);

        return mb_strimwidth($title, 0, 28, '...');
    }

    protected function pluralEvents(int $count): string
    {
        $mod10 = $count % 10;
        $mod100 = $count % 100;

        if ($mod10 === 1 && $mod100 !== 11) {
            return 'событие';
        }

        if ($mod10 >= 2 && $mod10 <= 4 && ! in_array($mod100, [12, 13, 14], true)) {
            return 'события';
        }

        return 'событий';
    }

    protected function eventsForDay(Carbon $day): Collection
    {
        $events = collect();

        $start = $day->copy()->startOfDay();
        $end = $day->copy()->endOfDay();

        CalendarEvent::query()
            ->where('is_active', true)
            ->get()
            ->each(function (CalendarEvent $event) use ($events, $start, $end) {
                $eventStart = Carbon::parse($event->start_date)->startOfDay();

                $eventEnd = $event->end_date
                    ? Carbon::parse($event->end_date)->startOfDay()
                    : $eventStart->copy();

                if ($eventEnd->lt($eventStart)) {
                    $eventEnd = $eventStart->copy();
                }

                if ($event->repeat_type === 'none') {
                    if ($eventStart->lte($end) && $eventEnd->gte($start)) {
                        $events->push([
                            'title' => $event->title,
                            'priority' => (int) ($event->priority ?? 0),
                        ]);
                    }

                    return;
                }

                if ($event->repeat_type === 'weekly' && $eventStart->dayOfWeek === $start->dayOfWeek) {
                    $events->push([
                        'title' => $event->title,
                        'priority' => (int) ($event->priority ?? 0),
                    ]);

                    return;
                }

                if ($event->repeat_type === 'monthly' && $eventStart->day === $start->day) {
                    $events->push([
                        'title' => $event->title,
                        'priority' => (int) ($event->priority ?? 0),
                    ]);

                    return;
                }

                if ($event->repeat_type === 'yearly' && $eventStart->month === $start->month && $eventStart->day === $start->day) {
                    $events->push([
                        'title' => $event->title,
                        'priority' => (int) ($event->priority ?? 0),
                    ]);
                }
            });

        DayOffRequestDay::query()
            ->with(['user', 'request'])
            ->whereDate('date', $start)
            ->whereHas('request', fn ($query) => $query->where('status', 'approved'))
            ->get()
            ->each(function ($dayOffDay) use ($events) {
                $events->push([
                    'title' => ($dayOffDay->user?->name ?? 'Сотрудник') . ' — выходной',
                    'priority' => 85,
                ]);
            });

        VacationRequest::query()
            ->with(['user', 'days'])
            ->where('status', 'approved')
            ->whereHas('days', fn ($query) => $query->whereDate('date', $start))
            ->get()
            ->each(function ($vacation) use ($events) {
                $events->push([
                    'title' => ($vacation->user?->name ?? 'Сотрудник') . ' — отпуск',
                    'priority' => 80,
                ]);
            });

        return $events
            ->sortByDesc('priority')
            ->values();
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>

@php
    $user = auth()->user();
    $rolePreview = app(RolePreviewContext::class);
    $effectiveUiRole = $rolePreview->effectiveUiRole();
    $preview = $rolePreview->isActive();
    $summary = app(\App\Services\MobileProfileSummary::class)->forEmployee($user);
    $staff = EmployeeProfileStatistics::canView($user);
    $canSeeGeneralCalendar = !$preview && app(SupervisorPanelAccess::class)->hasGeneralCalendarAccess($user);
    $canSeeStaffHistory = !$preview && $user->canViewAllStaffActivity();
    $canSeeSupervisorPanel = !$preview && $user->canAccessPanel(\Filament\Facades\Filament::getPanel('education'));
@endphp

<div x-data="{ profileTab: 0, profileSheetOpen: @entangle('profileEditOpen').live }"
    x-on:open-profile-edit.window="$wire.openProfileEdit()"
    class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pb-8 pt-[42px] text-[#171717]">
    <div class="mb-5 flex items-center justify-between gap-3">
        <x-mobile.page-header title="Профиль" />
        @unless($preview)
            <button type="button" wire:click="openProfileEdit" aria-label="Настройки профиля" class="tris-mobile-press grid size-11 shrink-0 place-items-center rounded-full bg-white text-[#555555]"><x-heroicon-o-cog-6-tooth class="size-6" /></button>
        @endunless
    </div>
    <x-mobile.profile-identity :employee="$user" :status="$summary['status']" :role="$effectiveUiRole" :preview="$preview" />

    <div id="profile-panel-0" role="tabpanel" aria-labelledby="profile-tab-0" x-show="profileTab === 0" x-transition:enter="transition ease-out duration-200 motion-reduce:transition-none" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0" class="mt-5">
        <x-mobile.profile-quality :summary="$summary" :antigoccia-history="$staff ? route('antigoccia.index') : ''" :staff="$staff" :history="$staff ? route('page-profile.checks') : ''" />
        @if($canSeeStaffHistory)
            <div class="mt-3 rounded-[24px] bg-white px-4"><x-mobile.profile-link :href="route('page-profile.all-checks')" icon="clipboard-document-check" label="Все контроли" /></div>
        @endif
    </div>

    <div id="profile-panel-1" role="tabpanel" aria-labelledby="profile-tab-1" x-show="profileTab === 1" style="display:none" x-transition:enter="transition ease-out duration-200 motion-reduce:transition-none" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0" class="mt-5">
        <x-mobile.profile-growth :summary="$summary" />
    </div>

    <div id="profile-panel-2" role="tabpanel" aria-labelledby="profile-tab-2" x-show="profileTab === 2" style="display:none" x-transition:enter="transition ease-out duration-200 motion-reduce:transition-none" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0" class="mt-5 space-y-3">
        @unless($preview)
            <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4">
                <button type="button" wire:click="openProfileEdit" class="tris-mobile-press flex min-h-14 w-full items-center gap-3 py-3 text-left text-[15px]"><x-heroicon-o-identification class="size-5 text-[#777777]" /><span class="flex-1">Личные данные</span><x-heroicon-o-chevron-right class="size-4 text-[#999999]" /></button>
                <x-mobile.profile-link :href="route('profile.devices')" icon="device-phone-mobile" label="Подключение устройств" :navigate="false" />
                @if(\App\Services\MobilePush\PushService::enabled())
                    <x-mobile.profile-link :href="route('mobile.push')" icon="bell" label="Уведомления" :navigate="false" />
                @endif
            </div>
        @endunless

        <h2 class="px-1 pt-2 text-[13px] text-[#777777]">Рабочие инструменты</h2>
        <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4">
            <x-mobile.profile-link :href="route('page-applications')" icon="clipboard-document-list" label="Мои заявки" :badge="$preview ? '' : ($this->applicationsBadge ?? '')" />
            <x-mobile.profile-link :href="route('page-apartments')" icon="home-modern" label="Квартиры" />
            @if(in_array($effectiveUiRole, ['cleaner','supervisor'], true))
                <x-mobile.profile-link :href="route('page-profile.calendar')" icon="calendar-days" label="Мой календарь" />
            @endif
            @if(!$preview)
                @can('view-employee-calendars')
                    <x-mobile.profile-link :href="route('page-profile.employee-calendars')" icon="calendar-days" label="Календари сотрудников" />
                @endcan
            @endif
            @if($canSeeGeneralCalendar)
                <x-mobile.profile-link :href="route('page-tasks.calendar')" icon="calendar" label="Рабочий календарь" />
            @endif
        </div>

        @if($canSeeStaffHistory || (!$preview && $user->isAdmin()) || $canSeeSupervisorPanel)
            <h2 class="px-1 pt-2 text-[13px] text-[#777777]">Администрирование</h2>
            <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4">
                @if($canSeeStaffHistory)
                    <x-mobile.profile-link :href="route('page-users')" icon="users" label="Пользователи" />
                @endif
                @if(!$preview && $user->isAdmin())
                    <x-mobile.profile-link href="/admin" icon="cog-6-tooth" label="Админ-панель" :navigate="false" />
                @endif
                @if($canSeeSupervisorPanel)
                    <x-mobile.profile-link href="/admin/supervisor" icon="academic-cap" label="Панель супервайзера" :navigate="false" />
                @endif
            </div>
        @endif
        @if($user->isAdmin())
        <section class="mb-3 rounded-[24px] bg-white p-4">
            <h2 class="text-[16px] font-semibold text-[#213259]">Режим просмотра</h2>
            <p class="mt-1 text-[13px] leading-[1.4] text-black/55">Показывает клиентский интерфейс выбранной роли. Данные и права администратора не меняются.</p>
            <form method="POST" action="{{ route('role-preview.store') }}" class="mt-3 flex items-center gap-2">
                @csrf
                <label for="ui-role-preview" class="sr-only">Роль для предпросмотра</label>
                <select id="ui-role-preview" name="role" class="min-w-0 flex-1 rounded-xl border border-[#D8DEE8] bg-white px-3 py-2 text-[14px] text-[#213259]">
                    <option value="admin" @selected($rolePreview->effectiveUiRole() === 'admin')>Администратор</option>
                    <option value="supervisor" @selected($rolePreview->effectiveUiRole() === 'supervisor')>Супервайзер</option>
                    <option value="cleaner" @selected($rolePreview->effectiveUiRole() === 'cleaner')>Клинер</option>
                </select>
                <button type="submit" class="shrink-0 rounded-xl bg-[#213259] px-4 py-2 text-[14px] font-semibold text-white">Показать</button>
            </form>
        </section>
        @endif

        <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4">
            <x-mobile.profile-link href="https://t.me/cocenage" icon="chat-bubble-left-right" label="Чат с разработчиком" :navigate="false" target="_blank" rel="noopener" />
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="tris-mobile-press flex min-h-14 w-full items-center gap-3 py-3 text-left text-[15px]"><x-heroicon-o-arrow-right-on-rectangle class="size-5 text-[#777777]" /><span>Выйти из аккаунта</span></button>
            </form>
        </div>
    </div>

<x-ui.bottom-sheet x-model="profileSheetOpen">
    <form wire:submit="saveProfile" class="p-[20px]">
        <div class="mb-[20px]">
            <h2 class="text-[24px]  leading-none tracking-[-0.03em]">
                Данные профиля
            </h2>

            <p class="mt-[8px] text-[14px] leading-[1.4] text-black/50">
                Измените имя, дату рождения и дату начала работы
            </p>
        </div>

        <div class="space-y-[12px]">
            <div>
                <label class="mb-[7px] block text-[14px] text-black/50">
                    Имя
                </label>

                <input
                    type="text"
                    wire:model="profileName"
                    class="h-[54px] w-full rounded-[22px] border border-[#E7E7E7] bg-[#F8F8F8] px-[16px] text-[16px] outline-none focus:border-[#213259]"
                    placeholder="Ваше имя"
                >

                @error('profileName')
                    <div class="mt-[6px] text-[13px] text-red-500">
                        {{ $message }}
                    </div>
                @enderror
            </div>

            <div>
                <label class="mb-[7px] block text-[14px] text-black/50">
                    Дата рождения
                </label>

                <input
                    type="date"
                    wire:model="profileBirthday"
                    class="h-[54px] w-full rounded-[22px] border border-[#E7E7E7] bg-[#F8F8F8] px-[16px] text-[16px] outline-none focus:border-[#213259]"
                >

                @error('profileBirthday')
                    <div class="mt-[6px] text-[13px] text-red-500">
                        {{ $message }}
                    </div>
                @enderror
            </div>

            <div>
                <label class="mb-[7px] block text-[14px] text-black/50">
                    Дата начала работы
                </label>

                <input
                    type="date"
                    wire:model="profileWorkStartedAt"
                    class="h-[54px] w-full rounded-[22px] border border-[#E7E7E7] bg-[#F8F8F8] px-[16px] text-[16px] outline-none focus:border-[#213259]"
                >

                @error('profileWorkStartedAt')
                    <div class="mt-[6px] text-[13px] text-red-500">
                        {{ $message }}
                    </div>
                @enderror
            </div>

            @if(($profileWorkStartedAt ?: null) !== auth()->user()->work_started_at?->toDateString())
                <div>
                    <label class="mb-[7px] block text-[14px] text-black/50">
                        Причина изменения даты начала работы
                    </label>
                    <textarea
                        wire:model="profileWorkStartedReason"
                        rows="3"
                        maxlength="1000"
                        required
                        class="w-full rounded-[22px] border border-[#E7E7E7] bg-[#F8F8F8] px-[16px] py-[12px] text-[16px] outline-none focus:border-[#213259]"
                        placeholder="Например, уточнена дата по документам"
                    ></textarea>
                    @error('profileWorkStartedReason')
                        <div class="mt-[6px] text-[13px] text-red-500">{{ $message }}</div>
                    @enderror
                </div>
            @endif
        </div>

        <div class="mt-[20px] grid {{ $profileRequired ? 'grid-cols-1' : 'grid-cols-2' }} gap-[10px]">
           @if(! $profileRequired)
    <x-ui.button
        type="button"
        variant="secondary"
        @click="profileSheetOpen = false"
    >
        Отмена
    </x-ui.button>
@endif

            <x-ui.button
                type="submit"
                variant="primary"
                wire:loading.attr="disabled"
                wire:target="saveProfile"
            >
                <span wire:loading.remove wire:target="saveProfile">
                    Сохранить
                </span>

                <span wire:loading wire:target="saveProfile">
                    Сохраняем...
                </span>
            </x-ui.button>
        </div>
    </form>
</x-ui.bottom-sheet>
</div>
