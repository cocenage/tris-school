<?php

namespace App\Filament\Resources\Users\Tables;

use App\Filament\Resources\Users\UserResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->recordTitleAttribute('name')
            ->recordUrl(fn ($record) => UserResource::getUrl('view', ['record' => $record]))

            ->columns([
                \Filament\Tables\Columns\ViewColumn::make('profile_card')
                    ->label('Карточка сотрудника')
                    ->searchable(['name', 'telegram_username', 'telegram_first_name', 'telegram_last_name', 'telegram_id', 'tris_id'])
                    ->view('filament.resources.users.profile-card'),
            ])
            ->contentGrid(['md' => 2, 'xl' => 3])
            ->filters([
                SelectFilter::make('birthday_month')
                    ->label('Месяц рождения')
                    ->options(self::months())
                    ->query(fn (\Illuminate\Database\Eloquent\Builder $query, array $data) =>
                        filled($data['value'] ?? null) ? $query->whereMonth('birthday', (int) $data['value']) : $query),
                SelectFilter::make('anniversary_month')
                    ->label('Месяц годовщины')
                    ->options(self::months())
                    ->query(fn (\Illuminate\Database\Eloquent\Builder $query, array $data) =>
                        filled($data['value'] ?? null) ? $query->whereMonth('work_started_at', (int) $data['value']) : $query),
                SelectFilter::make('is_active')
                    ->label('Активность')
                    ->options([
                        '1' => 'Активные',
                        '0' => 'Неактивные',
                    ])
                    ->placeholder('Все'),

                SelectFilter::make('status')
                    ->label('Доступ')
                    ->options([
                        'pending' => 'Ожидает',
                        'approved' => 'Одобрен',
                        'rejected' => 'Отклонён',
                    ])
                    ->placeholder('Все'),

                SelectFilter::make('role')
                    ->label('Роль')
                    ->options([
                        'cleaner' => 'Клинер',
                        'supervisor' => 'Супервайзер',
                        'admin' => 'Админ',
                    ])
                    ->placeholder('Все'),

                SelectFilter::make('dip')
                    ->label('DIP')
                    ->options([
                        '1' => 'DIP',
                        '0' => 'NO DIP',
                    ])
                    ->placeholder('Все'),
            ])

           ->actions([
    ActionGroup::make([
        Action::make('approveAccess')
            ->label('Одобрить доступ')
            ->icon('heroicon-m-check')
            ->color('success')
            ->visible(fn ($record): bool => in_array($record->status, ['pending', 'rejected'], true))
            ->requiresConfirmation()
            ->action(function ($record): void {
                $record->update([
                    'status' => 'approved',
                    'approved_at' => now(),
                    'approved_by' => auth()->id(),
                ]);
            }),

        Action::make('rejectAccess')
            ->label('Запретить доступ')
            ->icon('heroicon-m-no-symbol')
            ->color('danger')
            ->visible(fn ($record): bool => $record->status !== 'rejected')
            ->requiresConfirmation()
            ->action(function ($record): void {
                $record->update([
                    'status' => 'rejected',
                ]);
            }),

        Action::make('makeEmployee')
            ->label('Вернуть в сотрудники')
            ->icon('heroicon-m-arrow-uturn-left')
            ->color('success')
            ->visible(fn ($record): bool => ! $record->is_active)
            ->requiresConfirmation()
            ->action(function ($record): void {
                $record->update([
                    'is_active' => true,
                ]);
            }),

        Action::make('fireEmployee')
            ->label('Уволить')
            ->icon('heroicon-m-user-minus')
            ->color('warning')
            ->visible(fn ($record): bool => $record->is_active)
            ->requiresConfirmation()
            ->action(function ($record): void {
                $record->update([
                    'is_active' => false,
                ]);
            }),

        ViewAction::make()
            ->label('Открыть'),

        EditAction::make()
            ->label('Редактировать'),

        DeleteAction::make()
            ->label('Удалить'),
    ]),
])

            ->bulkActions([]);
    }
    private static function months(): array
    {
        return [
            1 => 'Январь', 2 => 'Февраль', 3 => 'Март', 4 => 'Апрель',
            5 => 'Май', 6 => 'Июнь', 7 => 'Июль', 8 => 'Август',
            9 => 'Сентябрь', 10 => 'Октябрь', 11 => 'Ноябрь', 12 => 'Декабрь',
        ];
    }
}