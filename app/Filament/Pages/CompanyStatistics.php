<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ControlResponses\ControlResponseResource;
use App\Services\Analytics\AcademyAnalytics;
use App\Services\Analytics\CompanyQualityStatistics;
use App\Services\Calendar\EmployeeWorkCalendarStatisticsService;
use App\Services\Forms\RequestLifecycle;
use App\Services\RolePreviewContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;

class CompanyStatistics extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';
    protected static ?string $navigationLabel = 'Статистика компании';
    protected static ?string $title = 'Статистика компании';
    protected static ?int $navigationSort = 1;
    protected string $view = 'filament.pages.company-statistics';

    public int $period = 30;
    public string $section = 'overview';

    public static function getNavigationGroup(): ?string
    {
        return 'Аналитика';
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return Filament::getCurrentPanel()?->getId() === 'admin'
            && $user?->isAdmin() === true && $user->isApproved()
            && ! app(RolePreviewContext::class)->isActive()
            && ControlResponseResource::canViewAny();
    }

    public function getReportProperty(): array
    {
        abort_unless(static::canAccess(), 403);
        $period = in_array($this->period, [7, 30, 90], true) ? $this->period : 30;
        $section = in_array($this->section, ['overview', 'quality', 'supervisors', 'districts', 'requests', 'staff'], true)
            ? $this->section : 'overview';
        $through = Date::now('Europe/Rome')->toImmutable()->startOfDay();
        $from = $through->subDays($period - 1);
        $quality = $requests = $staff = $operations = null;
        if (in_array($section, ['overview', 'quality', 'supervisors', 'districts'], true)) {
            $quality = $this->read(fn () => app(CompanyQualityStatistics::class)->report(auth()->user(), $from, $through));
        }
        if (in_array($section, ['overview', 'requests'], true)) {
            $requests = $this->read(fn () => app(RequestLifecycle::class)->report($from, $through));
        }
        if (in_array($section, ['overview', 'staff'], true)) {
            $staff = $this->read(fn () => app(EmployeeWorkCalendarStatisticsService::class)->forPeriod($from, $through));
        }
        if ($section === 'districts') {
            $operations = $this->read(fn () => app(AcademyAnalytics::class)->districtActivity($from, $through));
        }

        return compact('from', 'through', 'section', 'quality', 'requests', 'staff', 'operations');
    }

    private function read(callable $query): mixed
    {
        try {
            return $query();
        } catch (QueryException $exception) {
            report($exception);
            return null;
        }
    }
}
