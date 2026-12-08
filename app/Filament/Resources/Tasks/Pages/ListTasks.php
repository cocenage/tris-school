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
            $this->dailyAction(DailyTaskSettings::PLAN, 'График дежурств', 'Общая задача: после публикации плана она завершится у всех назначенных сотрудников.'),
            $this->dailyAction(DailyTaskSettings::CLOSE, 'Итоги дня', 'Индивидуальная задача: каждый назначенный сотрудник заполняет свой отчёт.'),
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
                Select::make('assignee_ids')->label('Кто заполняет форму')->helperText('Этим сотрудникам появится ежедневная задача.')->multiple()->searchable()->preload()
                    ->options(fn (): array => DailyTaskSettings::options($kind))
                    ->default([])->columnSpanFull(),
                Toggle::make('restrict_subjects')->label('Ограничить состав сотрудников')
                    ->helperText('Без ограничения сохраняется прежний состав формы.')
                    ->live()->default(false)
                    ->visible(fn (): bool => Schema::hasColumn('daily_task_settings', 'subject_ids')),
                Select::make('subject_ids')->label('На кого распространяется форма')
                    ->multiple()->searchable()->preload()
                    ->options(fn (): array => DailyTaskSettings::subjectOptions())
                    ->visible(fn (\Filament\Schemas\Components\Utilities\Get $get): bool => Schema::hasColumn('daily_task_settings', 'subject_ids') && (bool) $get('restrict_subjects'))
                    ->required(fn (\Filament\Schemas\Components\Utilities\Get $get): bool => (bool) $get('restrict_subjects'))
                    ->helperText('Это сотрудники, по которым заполняется форма, а не те, кто её заполняет.')
                    ->columnSpanFull(),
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
