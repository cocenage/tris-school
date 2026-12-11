<?php

namespace App\Services;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Human-facing destinations, not a dump of internal GET endpoints.
 * Dynamic records are supplied by AcademySearch's permission-scoped providers.
 */
final class SearchRegistry
{
    private function row(string $title, string $subtitle, string $url, string $icon, string $keywords = '', array $extra = []): array
    {
        return compact('title', 'subtitle', 'url', 'icon', 'keywords') + $extra;
    }

    private function routes(array $definitions): array
    {
        $rows = [];
        foreach ($definitions as [$name, $title, $subtitle, $icon, $keywords]) {
            if (Route::has($name)) {
                $roles = match ($name) {
                    'page-profile.checks', 'page-quality-department', 'page-profile.calendar',
                    'page-applications.vacation', 'page-applications.weekend', 'page-applications.inventory',
                    'page-applications.salary', 'page-applications.schedule', 'page-applications.feedback' => ['cleaner'],
                    'page-profile.all-checks', 'page-profile.staff-history', 'page-users',
                    'page-profile.employee-calendars', 'page-checks.control.focus-v2', 'page-checks.control.focus',
                    'page-checks.control', 'page-coachings.create' => ['supervisor', 'admin'],
                    'page-shift-plan', 'page-analytics' => ['admin'],
                    default => [],
                };
                $rows[] = $this->row($title, $subtitle, route($name), $icon, $keywords, ['search_roles' => $roles]);
            }
        }
        return $rows;
    }

    public function pages(User $user): array
    {
        if (!$user->isApproved()) {
            return [];
        }

        $preview = app(RolePreviewContext::class)->isActive();
        $definitions = [
            ['page-home', 'Фокус', 'Главная', 'home', 'домой пульс сегодня'],
            ['page-menu', 'Поиск', 'Навигация по Академии', 'magnifying-glass', 'меню'],
            ['page-home.instructions', 'Инструкции', 'База знаний', 'book-open', 'обучение стандарты статьи'],
            ['knowledge.entities', 'Справочник', 'База знаний', 'book-open', 'материалы знания'],
            ['knowledge.roadmap', 'База знаний', 'Обзор разделов', 'book-open', 'обучение'],
            ['page-profile', 'Профиль', 'Личные данные', 'user-circle', 'настройки аккаунт фото аватар'],
            ['page-profile.calendar', 'Личный календарь', 'График и события', 'calendar-days', 'расписание выходные'],
        ];

        if (!$preview) {
            $definitions = array_merge($definitions, [
                ['page-apartments', 'Квартиры', 'Справочник объектов', 'home-modern', 'адреса википедия квартира'],
                ['page-applications', 'Заявки', 'Мои обращения', 'clipboard-document-list', 'история запросов'],
                ['page-checks', 'Контроли', 'Проверки качества', 'clipboard-document-check', 'проверки история коучинг антикапля'],
                ['page-profile.checks', 'Мои контроли', 'Профиль', 'clipboard-document-check', 'качество работы'],
                ['page-coachings.history', 'История коучингов', 'Контроли', 'academic-cap', 'обучение коучинг'],
                ['page-tasks', 'Календарь и задачи', 'Рабочее пространство', 'calendar-days', 'планер задачи'],
                ['page-tasks.calendar', 'Календарь задач', 'Рабочее пространство', 'calendar-days', 'планер расписание'],
                ['page-tasks.rooms', 'Рабочие комнаты', 'Задачи', 'rectangle-group', 'доски комнаты'],
                ['profile.devices', 'Устройства', 'Профиль', 'device-phone-mobile', 'подключение телефон'],
                ['antigoccia.index', 'Антикапля', 'Контроли', 'beaker', 'antigoccia антикапля проверка покрытия'],
            ]);
            if (\App\Services\MobilePush\PushService::enabled()) {
                $definitions[] = ['mobile.push', 'Уведомления', 'Профиль', 'bell', 'push история уведомлений'];
            }
            if ($user->role === 'admin') {
                $definitions[] = ['page-shift-plan', 'Планирование смены', 'Дежурства и поручения', 'calendar-days', 'распределение график суперы обязанности завтра'];
            }
            if ($user->role === 'cleaner' && QualityDepartment::canView($user)) {
                $definitions[] = ['page-quality-department', 'Отдел качества', 'Команда поддержки', 'users', 'супервайзер контакты помощь обучение'];
            }
            if ($user->canViewAllStaffActivity()) {
                $definitions = array_merge($definitions, [
                    ['page-users', 'Пользователи', 'Сотрудники', 'users', 'команда персонал клинеры'],
                    ['page-profile.all-checks', 'Все контроли', 'Контроль качества', 'clipboard-document-check', 'проверки сотрудники'],
                    ['page-profile.staff-history', 'История сотрудников', 'Контроль качества', 'clock', 'история персонала'],
                ]);
            }
            if ($user->can('view-employee-calendars')) {
                $definitions[] = ['page-profile.employee-calendars', 'Календари сотрудников', 'Графики работы', 'calendar-days', 'расписание персонал'];
            }
            if ($user->can('view-academy-analytics')) {
                $definitions[] = ['page-analytics', 'Аналитика', 'Рабочая статистика', 'chart-bar', 'отчеты показатели статистика'];
            }
        }

        $rows = $this->routes($definitions);
        if (! $preview && in_array($user->role, ['cleaner', 'supervisor', 'admin'], true)
            && (app()->environment('mobiledev') || MobilePreview::active(request()))) {
            array_unshift($rows, $this->row(
                'Обучение · Знакомство с Академией',
                'Открыть вводное обучение',
                route('page-home', ['guide' => 1]),
                'academic-cap',
                'обучение знакомство инструкция по приложению гайд tour onboarding guide /home?guide=1',
                ['full_navigation' => true, 'search_roles' => ['cleaner', 'supervisor', 'admin']]
            ));
        }

        return $rows;
    }

    public function actions(User $user): array
    {
        if (!$user->isApproved() || app(RolePreviewContext::class)->isActive()) {
            return [];
        }
        $definitions = [
            ['page-applications.vacation', 'Запросить отпуск', 'Создать заявку', 'calendar-days', 'отпуск vacation отпускные отдых заявление на отпуск'],
            ['page-applications.weekend', 'Запросить выходной', 'Создать заявку', 'calendar-days', 'отгул выходные день отдыха day off выходной не могу выйти'],
            ['page-applications.inventory', 'Запросить инвентарь', 'Создать заявку', 'cube', 'материалы текстиль расходники заказать инвентарь пополнить запасы доставка инвентаря'],
            ['page-applications.salary', 'Вопрос по зарплате', 'Создать заявку', 'banknotes', 'зарплата выплаты деньги расчет оплата не пришли деньги'],
            ['page-applications.schedule', 'Вопрос по графику', 'Создать заявку', 'calendar-days', 'расписание смена поменять график изменить смену'],
            ['page-applications.feedback', 'Обратная связь', 'Создать заявку', 'chat-bubble-left', 'предложение жалоба отзыв сообщить о проблеме обратная связь'],
            ['antigoccia.index', 'Новая проверка Антикапли', 'Контроли', 'beaker', 'antigoccia антикапля'],
        ];
        if ($user->canViewAllStaffActivity()) {
            $definitions[] = [config('focus-v2.enabled') ? 'page-checks.control.focus-v2' : 'page-checks.control.focus', 'Новый контроль', 'Контроль качества', 'clipboard-document-check', 'focus фокус проверка'];
            $definitions[] = ['page-checks.control', 'Классический контроль', 'Контроль качества', 'clipboard-document-check', 'проверка классика'];
            $definitions[] = ['page-coachings.create', 'Новый коучинг', 'Контроль качества', 'academic-cap', 'коучинг обучение'];
        }
        $kinds = ['page-applications.vacation'=>'vacation', 'page-applications.weekend'=>'day_off', 'page-applications.inventory'=>'inventory', 'page-applications.salary'=>'salary', 'page-applications.schedule'=>'schedule', 'page-applications.feedback'=>'feedback'];
        return array_map(function (array $row) use ($kinds) {
            foreach ($kinds as $name => $kind) {
                if ($row['url'] === route($name)) {
                    $row['request_kind'] = $kind;
                    break;
                }
            }
            return $row;
        }, $this->routes($definitions));
    }

    public function panels(User $user): array
    {
        if (!$user->isApproved() || app(RolePreviewContext::class)->isActive()) {
            return [];
        }
        $rows = [];
        $previous = Filament::getCurrentPanel();
        try {
            foreach (Filament::getPanels() as $panel) {
                if (!$user->canAccessPanel($panel)) {
                    continue;
                }
                Filament::setCurrentPanel($panel);
                $label = match ($panel->getId()) {
                    'admin' => 'Админ-панель',
                    'education' => 'Панель супервайзера',
                    'finance' => 'Финансовая панель',
                    default => (string) $panel->getBrandName(),
                };
                $rows[] = $this->row($label, 'Администрирование', url($panel->getPath()), 'cog-6-tooth', 'админ админка admin управление filament', ['full_navigation' => true]);

                // Evaluate the same page/resource permission checks as Filament,
                // without building navigation badges or sharing its scoped navigation cache.
                foreach ($panel->getPages() as $page) {
                    if (!$page::shouldRegisterNavigation() || !$page::canAccess()) {
                        continue;
                    }
                    try {
                        $group = $page::getNavigationGroup();
                        $groupLabel = $group instanceof \UnitEnum ? $group->name : (string) $group;
                        $rows[] = $this->row($page::getNavigationLabel(), $label.($groupLabel !== '' ? ' · '.$groupLabel : ''), $page::getUrl(panel: $panel->getId()), 'cog-6-tooth', $groupLabel.' админ admin', ['full_navigation' => true]);
                    } catch (\Illuminate\Routing\Exceptions\UrlGenerationException | \Symfony\Component\Routing\Exception\RouteNotFoundException $exception) {
                        // Pages requiring a record parameter are not standalone destinations.
                    }
                }
                foreach ($panel->getResources() as $resource) {
                    if (!$resource::shouldRegisterNavigation() || !$resource::canAccess() || !$resource::canViewAny() || !$resource::hasPage('index')) {
                        continue;
                    }
                    try {
                        $group = $resource::getNavigationGroup();
                        $groupLabel = $group instanceof \UnitEnum ? $group->name : (string) $group;
                        $title = $resource::getNavigationLabel();
                        $rows[] = $this->row($title, $label.($groupLabel !== '' ? ' · '.$groupLabel : ''), $resource::getUrl('index', panel: $panel->getId()), 'cog-6-tooth', $groupLabel.' админ admin', ['full_navigation' => true]);
                        if ($resource::hasPage('create') && $resource::canCreate()) {
                            $rows[] = $this->row('Создать · '.$title, $label, $resource::getUrl('create', panel: $panel->getId()), 'plus', $title.' админ admin', ['full_navigation' => true]);
                        }
                    } catch (\Illuminate\Routing\Exceptions\UrlGenerationException | \Symfony\Component\Routing\Exception\RouteNotFoundException $exception) {
                        // Skip destinations whose required route parameters cannot be inferred.
                    }
                }
                foreach ($panel->getNavigationItems() as $item) {
                    if (!$item->isVisible()) {
                        continue;
                    }
                    $target = $item->getUrl();
                    $base = url($panel->getPath());
                    if (is_string($target) && ($target === $base || Str::startsWith($target, [$base.'/', $base.'?']))) {
                        $rows[] = $this->row((string) $item->getLabel(), $label, $target, 'cog-6-tooth', 'админ admin', ['full_navigation' => true]);
                    }
                }
            }
        } finally {
            Filament::setCurrentPanel($previous);
        }
        return collect($rows)->unique('url')->values()->all();
    }
}
