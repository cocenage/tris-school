<?php

namespace App\Filament\Pages;

use App\Services\Tasks\ShiftPlanningTaskService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use UnitEnum;

class ShiftPlanningSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';
    protected static ?string $navigationLabel = 'Планирование смены';
    protected static ?string $title = 'Планирование смены';
    protected static string|UnitEnum|null $navigationGroup = 'Операционная работа';
    protected string $view = 'filament.pages.shift-planning-settings';

    public bool $enabled = false;
    public array $assigneeIds = [];

    public static function canAccess(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'admin'
            && auth()->user()?->isApproved() && auth()->user()->role === 'admin';
    }

    public function mount(ShiftPlanningTaskService $service): void
    {
        abort_unless(static::canAccess(), 403);
        if ($service::ready()) {
            $settings = $service->settings();
            $this->enabled = $settings['enabled'];
            $this->assigneeIds = array_map('strval', $service->eligibleUsers()->whereIn('id', $settings['assignee_ids'])->pluck('id')->all());
        }
    }

    public function getPeopleProperty()
    {
        return app(ShiftPlanningTaskService::class)->eligibleUsers()->orderBy('name')->get();
    }

    public function save(ShiftPlanningTaskService $service): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless($service::ready(), 503);
        $service->configure(auth()->user(), $this->enabled, $this->assigneeIds);
        Notification::make()->title('Настройки сохранены')->success()->send();
    }
}
