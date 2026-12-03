<?php

namespace App\Filament\Support;

use App\Models\User;
use App\Services\Authorization\SupervisorPanelAccess;
use Filament\Navigation\NavigationItem;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

class SupervisorWorkspaceNavigation
{
    /** Existing Academy workflows, not additional administrative permissions. */
    public static function entries(): array
    {
        return [
            ['Фокус и планер', 'heroicon-o-sun', 'Операционная работа', 'page-home', [], null, true],
            ['Задачи', 'heroicon-o-clipboard-document-list', 'Операционная работа', 'page-tasks', [], null, true],
            ['Календари сотрудников', 'heroicon-o-calendar-days', 'Команда', 'page-profile.employee-calendars', [], 'view-employee-calendars', true],
            ['Профили и досье', 'heroicon-o-identification', 'Команда', 'page-users', [], null, false],
            ['Провести контроль', 'heroicon-o-clipboard-document-check', 'Контроль качества', config('focus-v2.enabled') ? 'page-checks.control.focus-v2' : 'page-checks.control.focus', [], null, true],
            ['Записать коучинг', 'heroicon-o-academic-cap', 'Контроль качества', 'page-coachings.create', [], null, true],
            ['Антикапля', 'heroicon-o-beaker', 'Контроль качества', 'antigoccia.index', [], null, true],
            ['История проверок', 'heroicon-o-list-bullet', 'Контроль качества', 'page-checks', [], null, false],
            ['История коучингов', 'heroicon-o-clock', 'Контроль качества', 'page-checks', ['type' => 'coaching'], null, false],
            ['История Антикапли', 'heroicon-o-clock', 'Контроль качества', 'page-checks', ['type' => 'anti'], null, false],
            ['Аналитика качества', 'heroicon-o-chart-bar', 'Аналитика', 'page-analytics', ['tab' => 'quality'], 'view-academy-analytics', true],
            ['Аналитика сотрудников', 'heroicon-o-chart-bar-square', 'Аналитика', 'page-analytics', ['tab' => 'staff'], 'view-academy-analytics', false],
            ['Инструкции квартир', 'heroicon-o-building-office-2', 'Объекты и ресурсы', 'page-apartments', [], null, false],
            ['Инструкции', 'heroicon-o-book-open', 'База знаний', 'page-home.instructions', [], null, true],
            ['Мои заявки', 'heroicon-o-inbox', 'Заявки', 'page-applications', [], null, false],
        ];
    }

    private static function canSee(array $entry, ?User $user): bool
    {
        return app(SupervisorPanelAccess::class)->canUseSupervisorPanel($user)
            && Route::has($entry[3])
            && ($entry[5] === null || Gate::forUser($user)->allows($entry[5]));
    }

    public static function navigationItems(): array
    {
        return array_map(fn (array $entry): NavigationItem => NavigationItem::make($entry[0])
            ->icon($entry[1])
            ->group($entry[2])
            ->url(fn (): string => route($entry[3], $entry[4]))
            ->visible(fn (): bool => self::canSee($entry, auth()->user())), self::entries());
    }

    public static function dashboardLinks(?User $user): array
    {
        $links = [];

        foreach (self::entries() as $entry) {
            if ($entry[6] && self::canSee($entry, $user)) {
                $links[] = [
                    'label' => $entry[0],
                    'icon' => $entry[1],
                    'url' => route($entry[3], $entry[4]),
                ];
            }
        }

        return $links;
    }
}
