<?php

namespace App\Services;

use App\Models\User;
use App\Services\Apartments\ApartmentAccessRequests;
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
                $rows[] = $this->row($title, $subtitle, route($name), $icon, $keywords);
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
            if (app(ApartmentAccessRequests::class)->canReview($user)) {
                $definitions[] = ['apartment-access.review', 'Запросы доступа к квартирам', 'Объекты', 'key', 'доступ заявки'];
            }
        }

        return $this->routes($definitions);
    }

    public function actions(User $user): array
    {
        if (!$user->isApproved() || app(RolePreviewContext::class)->isActive()) {
            return [];
        }
        $definitions = [
            ['page-applications.vacation', 'Запросить отпуск', 'Создать заявку', 'calendar-days', 'отпуск vacation'],
            ['page-applications.weekend', 'Запросить выходной', 'Создать заявку', 'calendar-days', 'отгул выходные день отдыха day off'],
            ['page-applications.inventory', 'Запросить инвентарь', 'Создать заявку', 'cube', 'материалы текстиль расходники'],
            ['page-applications.salary', 'Вопрос по зарплате', 'Создать заявку', 'banknotes', 'зарплата выплаты деньги'],
            ['page-applications.schedule', 'Вопрос по графику', 'Создать заявку', 'calendar-days', 'расписание смена'],
            ['page-applications.feedback', 'Обратная связь', 'Создать заявку', 'chat-bubble-left', 'предложение жалоба отзыв'],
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
                $rows[] = $this->row($label, 'Администрирование', url($panel->getPath()), 'cog-6-tooth', 'админ admin управление filament', ['full_navigation' => true]);

                // Use Filament's own registered navigation, which evaluates
                // canAccess/canViewAny and visibility in the active panel.
                foreach ($panel->getNavigation() as $group) {
                    $groupLabel = (string) $group->getLabel();
                    foreach ($group->getItems() as $item) {
                        if (!$item->isVisible()) {
                            continue;
                        }
                        $url = $item->getUrl();
                        if (!is_string($url) || !Str::startsWith($url, [url($panel->getPath()).'/', url($panel->getPath()).'?']) && $url !== url($panel->getPath())) {
                            continue;
                        }
                        $title = (string) $item->getLabel();
                        if ($title === '') {
                            continue;
                        }
                        $rows[] = $this->row($title, $label.($groupLabel !== '' ? ' · '.$groupLabel : ''), $url, 'cog-6-tooth', $groupLabel.' админ admin', ['full_navigation' => true]);
                    }
                }
            }
        } finally {
            Filament::setCurrentPanel($previous);
        }
        return collect($rows)->unique('url')->values()->all();
    }
}
