<?php

namespace App\Filament\Resources\Tasks\Pages;

use App\Filament\Resources\Tasks\TaskResource;
use App\Services\Tasks\DailyTaskSettings;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Schema;

class ListTasks extends ListRecords
{
    protected static string $resource = TaskResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Назначить задачу'),
            $this->dailyAction(DailyTaskSettings::PLAN, 'Планирование смены', 'Общая задача: после публикации плана она завершится у всех назначенных сотрудников.'),
            $this->dailyAction(DailyTaskSettings::CLOSE, 'Закрытие смены', 'Индивидуальная задача: каждый назначенный супервайзер заполняет свой отчёт.'),
        ];
    }

    private function dailyAction(string $kind, string $label, string $description): Action
    {
        return Action::make($kind)
            ->label($label)
            ->icon('heroicon-o-cog-6-tooth')
            ->color('gray')
            ->visible(fn () => TaskResource::canViewAny() && Schema::hasTable('daily_task_settings'))
            ->modalHeading($label)
            ->modalDescription($description)
            ->modalSubmitActionLabel('Сохранить')
            ->fillForm(fn (): array => DailyTaskSettings::formData($kind))
            ->schema([
                Toggle::make('enabled')->label('Показывать ежедневную задачу')->default(true),
                Select::make('assignee_ids')->label('Исполнители')->multiple()->searchable()->preload()
                    ->options(fn (): array => DailyTaskSettings::options($kind))
                    ->default([])->columnSpanFull(),
                TextInput::make('start_time')->label('Время появления (Рим)')
                    ->placeholder('20:00')->rules(['nullable', 'date_format:H:i'])
                    ->maxLength(5)->helperText('Оставьте пустым, чтобы задача была доступна весь день.'),
            ])
            ->action(function (array $data) use ($kind): void {
                DailyTaskSettings::save(auth()->user(), $kind, $data + ['assignee_ids' => []]);
                Notification::make()->title('Настройки сохранены')->success()->send();
            });
    }
}
