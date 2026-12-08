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
    public ?string $profileDistrict = null;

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
        && filled($user->birthday);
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
        $this->profileDistrict = \App\Services\StaffDirectory::district($user);
    }

    public function saveAvatar(): void
    {
        abort_unless(auth()->user()?->isApproved() && ! app(RolePreviewContext::class)->isActive(), 403);
        $this->validate([
            'profileAvatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=64,min_height=64,max_width=8192,max_height=8192'],
        ], [
            'profileAvatar.required' => 'Сначала выберите фото.',
            'profileAvatar.image' => 'Выберите фотографию.',
            'profileAvatar.mimes' => 'Допустимые форматы: JPG, PNG, WEBP.',
            'profileAvatar.max' => 'Фото должно быть не больше 5 МБ.',
            'profileAvatar.dimensions' => 'Размер фото должен быть от 64 до 8192 пикселей по каждой стороне.',
        ]);
        $user = auth()->user();
        $newAvatar = null;
        $oldAvatar = null;
        try {
            $newAvatar = $this->profileAvatar->store('profile-avatars/'.$user->id, 'public');
            if (! $newAvatar) throw new \RuntimeException('Avatar storage write failed');
            DB::transaction(function () use ($user, $newAvatar, &$oldAvatar): void {
                $fresh = \App\Models\User::query()->lockForUpdate()->findOrFail($user->id);
                $oldAvatar = $fresh->profile_avatar_path;
                $fresh->forceFill(['profile_avatar_path' => $newAvatar])->save();
            });
        } catch (\Throwable $e) {
            if ($newAvatar) Storage::disk('public')->delete($newAvatar);
            report($e);
            $this->addError('profileAvatar', 'Не удалось сохранить фото. Попробуйте ещё раз.');
            return;
        }
        if ($oldAvatar && $oldAvatar !== $newAvatar && str_starts_with($oldAvatar, 'profile-avatars/'.$user->id.'/')) {
            Storage::disk('public')->delete($oldAvatar);
        }
        $user->refresh();
        $this->reset('profileAvatar');
        $this->dispatch('profile-avatar-saved');
        $this->toast('success', 'Фото обновлено');
    }

    public function saveProfile(): void
    {
        abort_unless(auth()->user()?->isApproved() && ! app(RolePreviewContext::class)->isActive(), 403);
        $this->profileFirstName = trim((string) $this->profileFirstName);
        $this->profileLastName = trim((string) $this->profileLastName);
        $this->profileCity = trim((string) $this->profileCity);
        $this->profileDistrict = trim((string) $this->profileDistrict);
        $this->validate([
            'profileAvatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=64,min_height=64,max_width=8192,max_height=8192'],
            'profileFirstName' => ['required', 'string', 'max:100'],
            'profileLastName' => [auth()->user()->registration_submitted_at ? 'required' : 'nullable', 'string', 'max:100'],
            'profileCity' => [auth()->user()->registration_submitted_at ? 'required' : 'nullable', 'string', 'max:120'],
            'profileBirthday' => ['required', 'date_format:Y-m-d', 'before:today'],
            'profileDistrict' => ['nullable', 'string', 'max:120'],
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
            'profileDistrict.max' => 'Название района слишком длинное.',
        ]);

        $user = auth()->user();

        $oldAvatar = $user->profile_avatar_path;
        try {
            $newAvatar = $this->profileAvatar ? $this->profileAvatar->store('profile-avatars/'.$user->id, 'public') : null;
        } catch (\Throwable $e) {
            report($e);
            $this->addError('profileAvatar', 'Не удалось сохранить фото. Попробуйте ещё раз.');
            return;
        }
        if ($this->profileAvatar && ! $newAvatar) {
            $this->addError('profileAvatar', 'Не удалось сохранить фото. Попробуйте ещё раз.');
            return;
        }

        try {
            DB::transaction(function () use ($user, $newAvatar): void {
            $registration = $user->registration_data ?? [];
            $registration['first_name'] = trim((string) $this->profileFirstName);
            $registration['last_name'] = trim((string) $this->profileLastName);
            $registration['city'] = trim((string) $this->profileCity);
            $registration['birthday'] = $this->profileBirthday;
            $registration['district'] = $this->profileDistrict;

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
        $this->dispatch('profile-avatar-saved');

        $this->toast(
            'success',
            'Профиль обновлён',
            'Данные успешно сохранены'
        );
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
    <x-mobile.page-header title="Профиль" data-guide-target="academy-profile-page" class="mb-5" />
    <x-mobile.profile-identity :employee="$user" :status="$summary['status']" :role="$effectiveUiRole" :preview="$preview" :edit-avatar="true" />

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
        @unless($preview)
            <section class="flex flex-col gap-2.5">
                <h2 class="px-1 text-[13px] font-medium text-[#777777]">Интерфейс</h2>
                <div class="rounded-[24px] bg-white px-4 py-1" x-data="{ enabled: window.TrisHaptics?.enabled ?? true }">
                    <button type="button" role="switch" :aria-checked="String(enabled)" aria-label="Тактильная отдача" @click="if(window.TrisHaptics) { enabled = window.TrisHaptics.setEnabled(!enabled); if(enabled) window.TrisHaptics.light(); }" class="tris-mobile-press flex min-h-[64px] w-full items-center gap-3 py-3 text-left">
                        <svg viewBox="0 0 24 24" class="size-6 shrink-0" fill="none" aria-hidden="true"><rect x="7" y="2" width="10" height="20" rx="3" fill="#B5B5B5"/><path d="M10 19h4M3 8l-1 2 1 2-1 2 1 2m18-8 1 2-1 2 1 2-1 2" stroke="#222" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <span class="min-w-0 flex-1"><span class="block text-[15px] font-medium">Тактильная отдача</span><span class="mt-1 block text-[12px] text-[#777777]">Вибрация при действиях</span></span>
                        <span class="relative h-[28px] w-[48px] shrink-0 rounded-full transition-colors" :class="enabled ? 'bg-[#A7CEF5]' : 'bg-[#E4E4E4]'"><span class="absolute left-[3px] top-[3px] size-[22px] rounded-full bg-white transition-transform" :class="enabled ? 'translate-x-[20px]' : 'translate-x-0'"></span></span>
                    </button>
                    @if(app()->environment('mobiledev'))
                        <div x-data="{ atmosphere: window.TrisAtmosphere?.enabled ?? true }" class="border-t border-[#F2F2F2]">
                            <button type="button" role="switch" :aria-checked="String(atmosphere)" aria-label="Атмосфера меню"
                                @click="if(window.TrisAtmosphere) atmosphere = window.TrisAtmosphere.setEnabled(!atmosphere)"
                                class="tris-mobile-press flex min-h-[64px] w-full items-center gap-3 py-3 text-left">
                                <svg viewBox="0 0 24 24" class="size-6 shrink-0" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="8" stroke="#222" stroke-width="1.5"/><path d="M4.6 9c4.5-2.7 10.3 2.8 14.8 0M4.6 15c4.5-2.7 10.3 2.8 14.8 0" stroke="#858585" stroke-width="1.5" stroke-linecap="round"/></svg>
                                <span class="min-w-0 flex-1"><span class="block text-[15px] font-medium">Атмосфера меню</span><span class="mt-1 block text-[12px] text-[#777777]">Фон по текущей погоде</span></span>
                                <span class="relative h-[28px] w-[48px] shrink-0 rounded-full transition-colors" :class="atmosphere ? 'bg-[#A7CEF5]' : 'bg-[#E4E4E4]'"><span class="absolute left-[3px] top-[3px] size-[22px] rounded-full bg-white transition-transform" :class="atmosphere ? 'translate-x-[20px]' : 'translate-x-0'"></span></span>
                            </button>
                        </div>
                        <div data-tris-widget-weather-setting style="display:none" class="border-t border-[#F2F2F2]">
                            <button type="button" role="switch" aria-checked="false" aria-label="Погода в виджете"
                                data-tris-widget-weather-toggle disabled
                                class="tris-mobile-press flex min-h-[64px] w-full items-center gap-3 py-3 text-left disabled:opacity-60">
                                <svg viewBox="0 0 24 24" class="size-6 shrink-0" fill="none" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5" stroke="#222" stroke-width="1.5"/><path d="M7 15c2-3 5-3 7 0h3M8 9h.01" stroke="#858585" stroke-width="1.7" stroke-linecap="round"/></svg>
                                <span class="min-w-0 flex-1"><span class="block text-[15px] font-medium">Погода в виджете</span><span class="mt-1 block text-[12px] text-[#777777]">Фон «Фокус + Планер»</span><span data-tris-widget-weather-error style="display:none" class="block text-[12px] text-[#777777]">Не удалось обновить настройку</span></span>
                                <span class="relative h-[28px] w-[48px] shrink-0 rounded-full transition-colors" data-tris-widget-weather-track style="background:#E4E4E4"><span class="absolute left-[3px] top-[3px] size-[22px] rounded-full bg-white transition-transform" data-tris-widget-weather-thumb></span></span>
                            </button>
                        </div>
                    @endif
                </div>
            </section>
        @endunless
        @if($user->isAdmin())
            <section class="flex flex-col gap-2.5"><h2 class="px-1 text-[13px] font-medium text-[#777777]">Режим просмотра</h2>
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
            @unless(app(\App\Services\RolePreviewContext::class)->isActive())
                <x-mobile.profile-link :href="route('page-home', ['guide' => 1], false)" icon="academic-cap" label="Знакомство с Академией" :navigate="false" data-tris-guide-launch />
            @endunless
            <x-mobile.profile-link href="https://t.me/cocenage" icon="chat-bubble-left-right" label="Чат с разработчиком" :navigate="false" target="_blank" rel="noopener" />
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="tris-mobile-press flex min-h-[60px] w-full items-center gap-3 py-4 text-left text-[15px]"><x-mobile.profile-data-icon name="arrow-right-on-rectangle" /><span>Выйти из аккаунта</span></button>
            </form>
        </div>
        </section>
        @unless($preview)
            <x-mobile.academy-download-card />
        @endunless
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

<x-mobile.bottom-sheet title="Личные данные" ref="profileEdit" :compact-typography="true" wire:ignore.self data-sheet-native-scroll
    x-effect="if (profileSheetOpen && !$el.open) $el.dispatchEvent(new CustomEvent('tris-sheet-open', { bubbles: true })); else if (!profileSheetOpen && $el.open) $el.close()"
    x-on:close="if (profileSheetOpen) profileSheetOpen = false">
    <form wire:submit="saveProfile" class="pb-2">

        <div class="mb-6 flex flex-col items-center gap-2"
            x-data="{ previewUrl: '', uploading: false, failed: false,
                clearPreview() { if (this.previewUrl) URL.revokeObjectURL(this.previewUrl); this.previewUrl = '' },
                selectPhoto(event) { this.clearPreview(); this.failed = false; const file = event.target.files?.[0]; if (file) this.previewUrl = URL.createObjectURL(file) },
                destroy() { this.clearPreview() } }"
            x-effect="if (!profileSheetOpen) { clearPreview(); uploading = false; failed = false; if ($refs.avatarInput) $refs.avatarInput.value = '' }"
            x-on:profile-avatar-saved.window="clearPreview(); uploading = false; failed = false; if ($refs.avatarInput) $refs.avatarInput.value = ''"
            x-on:livewire-upload-start="uploading = true; failed = false"
            x-on:livewire-upload-finish="uploading = false"
            x-on:livewire-upload-error="uploading = false; failed = true; clearPreview(); $refs.avatarInput.value = ''"
            x-on:livewire-upload-cancel="uploading = false; clearPreview(); $refs.avatarInput.value = ''">
            <button type="button" x-on:click="$refs.avatarInput.click()" class="tris-mobile-press relative block size-[100px] cursor-pointer rounded-full" aria-label="Выбрать новое фото">
                <span class="relative grid size-full place-items-center overflow-hidden rounded-full bg-[#F2F2F2] text-[#999999]">
                    @if(auth()->user()->avatar_url)
                        <img src="{{ auth()->user()->avatar_url }}" alt="Фото профиля" class="size-full object-cover" />
                    @else
                        <x-heroicon-o-camera class="size-9" />
                    @endif
                    <img x-show="previewUrl" x-bind:src="previewUrl || null" alt="Новое фото" class="absolute inset-0 size-full object-cover" style="display:none" />
                </span>
                <span class="absolute bottom-0 right-0 grid size-8 place-items-center rounded-full border-[3px] border-white bg-[#2A1F1A] text-white"><x-heroicon-o-camera class="size-4" /></span>
            </button>
            <input id="profile-avatar-input" x-ref="avatarInput" type="file" wire:model="profileAvatar" x-on:change="selectPhoto($event)" accept="image/jpeg,image/png,image/webp" aria-label="Выбрать фото профиля" class="sr-only" />
            <button type="button" x-on:click="$refs.avatarInput.click()" x-bind:disabled="uploading" class="tris-mobile-press cursor-pointer rounded-full bg-[#F5F5F5] px-4 py-2 text-[13px] font-medium">{{ auth()->user()->avatar_url || $profileAvatar ? 'Изменить фото' : 'Добавить фото' }}</button>
            @if($profileAvatar)
                <button type="button" wire:click="saveAvatar" wire:loading.attr="disabled" wire:target="profileAvatar,saveAvatar,saveProfile" x-bind:disabled="uploading" class="tris-action-primary !min-h-9">
                    <span wire:loading.remove wire:target="saveAvatar">Сохранить фото</span>
                    <span wire:loading wire:target="saveAvatar">Сохраняем…</span>
                </button>
            @endif
            <span x-show="uploading" style="display:none" class="text-[12px] text-[#777777]">Загружаем фото…</span>
            <p x-show="failed" style="display:none" role="alert" class="text-center text-[12px] text-[#B74646]">Не удалось загрузить фото. Выберите его ещё раз (JPG, PNG или WEBP, до 5 МБ).</p>
            @error('profileAvatar')<p role="alert" class="text-center text-[12px] text-[#B74646]">{{ $message }}</p>@enderror
        </div>

        <div class="space-y-3">
            @foreach([
                'profileFirstName' => ['Имя', 'given-name', 100, 'text'],
                'profileLastName' => ['Фамилия', 'family-name', 100, 'text'],
                'profileBirthday' => ['Дата рождения', 'bday', null, 'date'],
                'profileCity' => ['Город', 'address-level2', 120, 'text'],
                'profileDistrict' => ['Район', 'address-level3', 120, 'text'],
            ] as $field => [$label, $autocomplete, $length, $type])
                <div>
                    <label for="{{ $field }}" class="mb-1.5 block px-1 text-[13px] text-[#777777]">{{ $label }}</label>
                    <input id="{{ $field }}" type="{{ $type }}" wire:model="{{ $field }}" autocomplete="{{ $autocomplete }}"
                        @if($length) maxlength="{{ $length }}" placeholder="{{ $label }}" @endif
                        class="min-h-12 w-full min-w-0 rounded-[18px] border-0 bg-[#F5F5F5] px-4 text-[15px] outline-none focus:ring-1 focus:ring-[#317AB4]" />
                    @error($field)<p class="mt-1 px-1 text-[13px] text-red-500">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>

        <div class="mt-6 flex flex-col gap-2">
            <button type="submit" class="tris-action-primary w-full !min-h-[50px]" wire:loading.attr="disabled" wire:target="saveProfile,profileAvatar,saveAvatar">
                <span wire:loading.remove wire:target="saveProfile">Сохранить</span>
                <span wire:loading wire:target="saveProfile">Сохраняем…</span>
            </button>
            @unless($profileRequired)
                <button type="button" class="tris-mobile-press min-h-11 w-full rounded-full text-[14px] font-medium text-[#777777]" @click="profileSheetOpen = false">Отмена</button>
            @endunless
        </div>
    </form>
</x-mobile.bottom-sheet>
</div>
