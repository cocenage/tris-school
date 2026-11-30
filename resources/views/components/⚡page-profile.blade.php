<?php

use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\WithFileUploads;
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
    use WithFileUploads;

    public $profileAvatar = null;
    public bool $profileEditOpen = false;
public bool $profileRequired = false;
    public ?string $profileFirstName = null;
    public ?string $profileLastName = null;
    public ?string $profileCity = null;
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
        $this->reset('profileAvatar');
        $this->resetValidation();
        $this->fillProfileForm();

        $this->profileEditOpen = true;
    }

    protected function fillProfileForm(): void
    {
        $user = auth()->user();

        $registration = $user->registration_data ?? [];
        $registeredFirst = trim((string) ($registration['first_name'] ?? ''));
        $registeredLast = trim((string) ($registration['last_name'] ?? ''));
        $currentName = trim((string) $user->name);
        if ($registeredFirst !== '' && trim($registeredFirst.' '.$registeredLast) === $currentName) {
            $this->profileFirstName = $registeredFirst;
            $this->profileLastName = $registeredLast;
        } else {
            $parts = preg_split('/\s+/u', $currentName, 2, PREG_SPLIT_NO_EMPTY) ?: [];
            $this->profileFirstName = $parts[0] ?? $user->telegram_first_name;
            $this->profileLastName = $parts[1] ?? ($currentName === '' ? $user->telegram_last_name : null);
        }
        $this->profileCity = \App\Services\StaffDirectory::city($user);
        $this->profileBirthday = $user->birthday?->format('Y-m-d');
        $this->profileWorkStartedAt = $user->work_started_at?->format('Y-m-d');
        $this->profileWorkStartedReason = null;
    }

    public function saveProfile(EmployeeWorkCalendarManagementService $calendarManagement): void
    {
        abort_unless(auth()->user()?->isApproved() && ! app(RolePreviewContext::class)->isActive(), 403);
        $workStartedChanged = ($this->profileWorkStartedAt ?: null) !== auth()->user()->work_started_at?->toDateString();
        $this->validate([
            'profileAvatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=64,min_height=64,max_width=8192,max_height=8192'],
            'profileFirstName' => ['required', 'string', 'max:100'],
            'profileLastName' => [auth()->user()->registration_submitted_at ? 'required' : 'nullable', 'string', 'max:100'],
            'profileCity' => [auth()->user()->registration_submitted_at ? 'required' : 'nullable', 'string', 'max:120'],
            'profileBirthday' => ['required', 'date_format:Y-m-d', 'before:today'],
            'profileWorkStartedAt' => ['required', 'date'],
            'profileWorkStartedReason' => $workStartedChanged
                ? ['required', 'string', 'max:1000']
                : ['nullable', 'string', 'max:1000'],
        ], [
            'profileAvatar.image' => 'Выберите фотографию.',
            'profileAvatar.mimes' => 'Допустимые форматы: JPG, PNG, WEBP.',
            'profileAvatar.max' => 'Фото должно быть не больше 5 МБ.',
            'profileAvatar.dimensions' => 'Размер фото должен быть от 64 до 8192 пикселей по каждой стороне.',
            'profileFirstName.required' => 'Введите имя.',
            'profileFirstName.max' => 'Имя слишком длинное.',
            'profileLastName.required' => 'Введите фамилию.',
            'profileLastName.max' => 'Фамилия слишком длинная.',
            'profileCity.required' => 'Укажите город проживания.',
            'profileCity.max' => 'Название города слишком длинное.',
            'profileBirthday.date_format' => 'Некорректная дата рождения.',
            'profileBirthday.before' => 'Дата рождения должна быть раньше сегодняшнего дня.',
            'profileWorkStartedAt.date' => 'Некорректная дата начала работы.',
            'profileWorkStartedReason.required' => 'Укажите причину изменения даты начала работы.',
            'profileWorkStartedReason.max' => 'Причина не должна превышать 1000 символов.',
        ]);

        $user = auth()->user();
        $oldWorkStartedAt = $user->work_started_at;
        $newWorkStartedAt = Carbon::parse($this->profileWorkStartedAt, config('app.timezone', 'Europe/Rome'));

        $oldAvatar = $user->profile_avatar_path;
        $newAvatar = $this->profileAvatar ? $this->profileAvatar->store('profile-avatars/'.$user->id, 'public') : null;
        if ($this->profileAvatar && ! $newAvatar) {
            $this->addError('profileAvatar', 'Не удалось сохранить фото. Попробуйте ещё раз.');
            return;
        }

        try {
            DB::transaction(function () use ($user, $calendarManagement, $workStartedChanged, $oldWorkStartedAt, $newWorkStartedAt, $newAvatar): void {
            $registration = $user->registration_data ?? [];
            $registration['first_name'] = trim((string) $this->profileFirstName);
            $registration['last_name'] = trim((string) $this->profileLastName);
            $registration['city'] = trim((string) $this->profileCity);
            $registration['birthday'] = $this->profileBirthday;
            $registration['work_started_at'] = $this->profileWorkStartedAt;

            // Keep the role application and supervisor declaration untouched.
            $user->forceFill([
                'name' => trim($registration['first_name'].' '.$registration['last_name']),
                'birthday' => $this->profileBirthday ?: null,
                'registration_data' => $registration,
            ]);
            if ($newAvatar) {
                $user->profile_avatar_path = $newAvatar;
            }
            $user->save();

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
        } catch (\Throwable $e) {
            if ($newAvatar) Storage::disk('public')->delete($newAvatar);
            throw $e;
        }
        if ($newAvatar && $oldAvatar && str_starts_with($oldAvatar, 'profile-avatars/'.$user->id.'/')) {
            Storage::disk('public')->delete($oldAvatar);
        }
        $this->reset('profileAvatar');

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
    $staff = $summary['available'];
    $canSeeSupervisorPanel = !$preview && $user->canAccessPanel(\Filament\Facades\Filament::getPanel('education'));
@endphp

<div x-data="{ profileTab: 0, profileSheetOpen: @entangle('profileEditOpen').live }"
    x-on:open-profile-edit.window="$wire.openProfileEdit()"
    class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pb-8 pt-[42px] text-[#171717]">
    <x-mobile.page-header title="Профиль" class="mb-5" />
    <x-mobile.profile-identity :employee="$user" :status="$summary['status']" :role="$effectiveUiRole" :preview="$preview" />

    <div id="profile-panel-0" role="tabpanel" aria-labelledby="profile-tab-0" x-show="profileTab === 0" x-transition:enter="transition ease-out duration-200 motion-reduce:transition-none" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0" class="mt-5">
        <x-mobile.profile-quality :summary="$summary" :employee-id="$user->id" :staff="$staff" />
    </div>

    <div id="profile-panel-1" role="tabpanel" aria-labelledby="profile-tab-1" x-show="profileTab === 1" style="display:none" x-transition:enter="transition ease-out duration-200 motion-reduce:transition-none" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0" class="mt-5">
        <x-mobile.profile-growth :summary="$summary" />
    </div>

    <div id="profile-panel-2" role="tabpanel" aria-labelledby="profile-tab-2" x-show="profileTab === 2" style="display:none" x-transition:enter="transition ease-out duration-200 motion-reduce:transition-none" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0" class="mt-6">
        <div class="flex flex-col gap-6">
        @unless($preview)
            <section class="flex flex-col gap-2.5"><h2 class="px-1 text-[13px] font-medium text-[#777777]">Аккаунт</h2>
            <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4 py-1">
                <button type="button" wire:click="openProfileEdit" class="tris-mobile-press flex min-h-[60px] w-full items-center gap-3 py-4 text-left text-[15px]"><x-mobile.profile-data-icon name="identification" /><span class="flex-1">Личные данные</span><x-heroicon-o-chevron-right class="size-4 text-[#999999]" /></button>
                <x-mobile.profile-link :href="route('profile.devices')" icon="device-phone-mobile" label="Подключение устройств" :navigate="false" />
                @if(\App\Services\MobilePush\PushService::enabled())
                    <x-mobile.profile-link :href="route('mobile.push')" icon="bell" label="Уведомления" :navigate="false" />
                @endif
            </div>
            </section>
        @endunless

        @if((!$preview && $user->isAdmin()) || $canSeeSupervisorPanel)
            <section class="flex flex-col gap-2.5"><h2 class="px-1 text-[13px] font-medium text-[#777777]">Доступы</h2>
            <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4 py-1">
                @if(!$preview && $user->isAdmin())
                    <x-mobile.profile-link href="/admin" icon="cog-6-tooth" label="Админ-панель" :navigate="false" />
                    <x-mobile.profile-link :href="\App\Filament\Pages\CompanyStatistics::getUrl(panel: 'admin')" icon="chart-bar-square" label="Статистика компании" :navigate="false" />
                @endif
                @if($canSeeSupervisorPanel)
                    <x-mobile.profile-link href="/admin/supervisor" icon="academic-cap" label="Панель супервайзера" :navigate="false" />
                @endif
            </div>
            </section>
        @endif
        @if($user->isAdmin())
            <section class="flex flex-col gap-2.5"><h2 class="px-1 text-[13px] font-medium text-[#777777]">Интерфейс</h2>
            <div class="rounded-[24px] bg-white px-4 py-1">
                <button type="button" data-sheet-open="tris-sheet-profileRole" onclick="document.getElementById('tris-sheet-profileRole').showModal()" aria-haspopup="dialog" aria-controls="tris-sheet-profileRole" class="tris-mobile-press flex min-h-[64px] w-full items-center gap-3 py-3 text-left">
                    <x-mobile.profile-data-icon name="eye" />
                    <span class="min-w-0 flex-1"><span class="block text-[15px] font-medium">Режим просмотра</span><span class="mt-1 block text-[12px] text-[#777777]">{{ $effectiveUiRole === 'admin' ? 'Супервайзер' : \App\Services\StaffDirectory::roleLabel($effectiveUiRole) }}</span></span>
                    <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" />
                </button>
            </div>
            </section>
        @endif

        <section class="flex flex-col gap-2.5"><h2 class="px-1 text-[13px] font-medium text-[#777777]">Поддержка</h2>
        <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4 py-1">
            <x-mobile.profile-link href="https://t.me/cocenage" icon="chat-bubble-left-right" label="Чат с разработчиком" :navigate="false" target="_blank" rel="noopener" />
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="tris-mobile-press flex min-h-[60px] w-full items-center gap-3 py-4 text-left text-[15px]"><x-mobile.profile-data-icon name="arrow-right-on-rectangle" /><span>Выйти из аккаунта</span></button>
            </form>
        </div>
        </section>
        </div>
    </div>

@if($user->isAdmin())
    <x-mobile.bottom-sheet title="Режим просмотра" ref="profileRole" wire:ignore.self>
        <p class="mb-4 text-[13px] leading-5 text-[#777777]">{{ \App\Services\MobileRolePreview::available() ? 'В DEV открывается настоящий интерфейс тестового сотрудника. Данные тестовые.' : 'В этом окружении доступен только защищённый предпросмотр.' }}</p>
        <form method="POST" action="{{ route('role-preview.store') }}" class="space-y-2">
            @csrf
            @foreach(['supervisor' => ['Супервайзер', 'Интерфейс руководителя', 'users'], 'cleaner' => ['Клинер', 'Интерфейс сотрудника', 'user']] as $role => [$label, $description, $icon])
                <button type="submit" name="role" value="{{ $role }}" @class(['tris-mobile-press flex min-h-[68px] w-full items-center gap-3 rounded-[20px] px-3 py-3 text-left', 'bg-[#F1EEEB]' => ($effectiveUiRole === $role || ($effectiveUiRole === 'admin' && $role === 'supervisor')), 'bg-[#F5F5F5]' => !($effectiveUiRole === $role || ($effectiveUiRole === 'admin' && $role === 'supervisor'))])>
                    <span class="grid size-10 shrink-0 place-items-center rounded-full bg-white"><x-mobile.profile-data-icon :name="$icon" /></span>
                    <span class="flex-1"><span class="block text-[15px] font-semibold">{{ $label }}</span><span class="mt-1 block text-[12px] text-[#777777]">{{ $description }}</span></span>
                    @if(($effectiveUiRole === $role || ($effectiveUiRole === 'admin' && $role === 'supervisor')))<x-heroicon-s-check-circle class="size-6 shrink-0 text-[#2A1F1A]" />@else<x-heroicon-o-chevron-right class="size-4 text-[#999999]" />@endif
                </button>
            @endforeach
        </form>
    </x-mobile.bottom-sheet>
@endif

<x-ui.bottom-sheet x-model="profileSheetOpen">
    <form wire:submit="saveProfile" class="p-[20px]">
        <div class="mb-[20px]">
            <h2 class="text-[24px]  leading-none tracking-[-0.03em]">
                Данные профиля
            </h2>

            <p class="mt-[8px] text-[14px] leading-[1.4] text-black/50">
                Измените фото и личные данные
            </p>
        </div>

        <div class="space-y-[12px]">
            <div class="flex items-center gap-4 rounded-[24px] bg-[#F5F5F5] p-4">
                @if($profileAvatar && in_array($profileAvatar->getMimeType(), ['image/jpeg', 'image/png', 'image/webp'], true))
                    <img src="{{ $profileAvatar->temporaryUrl() }}" alt="Новое фото" class="size-[72px] shrink-0 rounded-full object-cover" />
                @else
                    <x-mobile.user-avatar :employee="auth()->user()" size="lg" />
                @endif
                <div class="min-w-0 flex-1">
                    <label class="tris-mobile-press inline-flex min-h-10 cursor-pointer items-center rounded-full bg-white px-4 text-[14px] font-medium text-[#2A1F1A]">
                        {{ auth()->user()->avatar_url || $profileAvatar ? 'Изменить фото' : 'Добавить фото' }}
                        <input type="file" wire:model="profileAvatar" accept="image/jpeg,image/png,image/webp" class="sr-only" />
                    </label>
                    <p class="mt-2 text-[12px] text-[#777777]">Необязательно · до 5 МБ</p>
                    <p wire:loading wire:target="profileAvatar" class="mt-1 text-[12px] text-[#777777]">Загружаем фото…</p>
                    @error('profileAvatar')<p class="mt-1 text-[12px] text-red-500">{{ $message }}</p>@enderror
                </div>
            </div>
            @foreach(['profileFirstName' => ['Имя', 'given-name', 100], 'profileLastName' => ['Фамилия', 'family-name', 100]] as $field => [$label, $autocomplete, $length])
                <div>
                    <label for="{{ $field }}" class="mb-[7px] block text-[14px] text-black/50">{{ $label }}</label>
                    <input id="{{ $field }}" type="text" wire:model="{{ $field }}" autocomplete="{{ $autocomplete }}" maxlength="{{ $length }}"
                        class="h-[54px] w-full rounded-[22px] border border-[#E7E7E7] bg-[#F8F8F8] px-[16px] text-[16px] outline-none focus:border-[#213259]" placeholder="{{ $label }}">
                    @error($field)<div class="mt-[6px] text-[13px] text-red-500">{{ $message }}</div>@enderror
                </div>
            @endforeach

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
                <label for="profileCity" class="mb-[7px] block text-[14px] text-black/50">Город проживания</label>
                <input id="profileCity" type="text" wire:model="profileCity" maxlength="120" autocomplete="address-level2"
                    class="h-[54px] w-full rounded-[22px] border border-[#E7E7E7] bg-[#F8F8F8] px-[16px] text-[16px] outline-none focus:border-[#213259]" placeholder="Например, Milano">
                @error('profileCity')<div class="mt-[6px] text-[13px] text-red-500">{{ $message }}</div>@enderror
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

        @php
            $account = auth()->user();
            $profileInfo = [
                'Должность' => \App\Services\StaffDirectory::roleLabel($account->role),
                'Супервайзер (по анкете)' => data_get($account->registration_data, 'supervisor'),
                'Telegram' => $account->telegram_username ? '@'.ltrim($account->telegram_username, '@') : null,
                'TRIS ID' => $account->tris_id,
            ];
        @endphp
        <div class="mt-5 space-y-2">
            <p class="px-1 text-[13px] font-medium text-[#777777]">Данные аккаунта</p>
            <div class="divide-y divide-[#E7E7E7] rounded-[22px] bg-[#F8F8F8] px-4">
                @foreach($profileInfo as $label => $value)
                    @if(filled($value))
                        <div class="flex min-h-12 items-center justify-between gap-3 py-3 text-[14px]">
                            <span class="text-[#777777]">{{ $label }}</span>
                            <span class="min-w-0 break-all text-right font-medium">{{ $value }}</span>
                        </div>
                    @endif
                @endforeach
            </div>
            <p class="px-1 text-[12px] leading-4 text-[#777777]">Должность и рабочее назначение меняет администратор. Имя пользователя Telegram обновляется при авторизации.</p>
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
                wire:target="saveProfile,profileAvatar"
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
