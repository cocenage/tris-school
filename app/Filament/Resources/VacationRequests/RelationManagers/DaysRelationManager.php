<?php

namespace App\Filament\Resources\VacationRequests\RelationManagers;

use App\Models\VacationRequestDay;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class DaysRelationManager extends RelationManager
{
    protected static string $relationship = 'days';

    protected static ?string $title = 'Даты отпуска';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Textarea::make('admin_comment')
                    ->label('Комментарий администратора')
                    ->rows(3)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('date')
            ->columns([
                TextColumn::make('date')
                    ->label('Дата')
                    ->date('d.m.Y')
                    ->weight('medium')
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::statusLabel($state))
                    ->color(fn (?string $state): string => self::statusColor($state))
                    ->sortable(),

                TextColumn::make('admin_comment')
                    ->label('Комментарий')
                    ->placeholder('—')
                    ->limit(70)
                    ->wrap(),

                TextColumn::make('reviewed_at')
                    ->label('Рассмотрено')
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([])
            ->actions([
                Action::make('approve')
                    ->label('Одобрить')
                    ->icon('heroicon-m-check')
                    ->color('success')
                    ->visible(fn (VacationRequestDay $record): bool => $record->request?->telegram_review_version === null && $record->status !== 'approved')
                    ->requiresConfirmation()
                    ->action(function (VacationRequestDay $record): void {
                        abort_unless($record->request()->first()?->telegram_review_version === null, 409, 'Используйте общую форму рассмотрения.');
                        Gate::authorize('review', $record);
                        \Illuminate\Support\Facades\DB::transaction(function () use ($record): void {
                            $employee = \App\Models\User::query()->whereKey($record->user_id)->lockForUpdate()->firstOrFail();
                            $record = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
                            $request = $record->request()->lockForUpdate()->firstOrFail();
                            abort_unless($request->telegram_review_version === null, 409);
                            if ($record->status === 'approved') {
                                return;
                            }
                            $conflict = app(\App\Services\Calendar\EmployeeCalendarConflictService::class)
                                ->reason($employee, $record->date->toDateString(), 'vacation', (int) $record->id);
                            if ($conflict !== null) {
                                \Filament\Notifications\Notification::make()->title('Дата недоступна')->body($conflict)->warning()->send();
                                return;
                            }

                        if ($record->status !== 'approved') {
                            $request->resetNotification();
                        }

                        $record->update([
                            'status' => 'approved',
                            'admin_comment' => null,
                            'reviewed_at' => now(),
                            'reviewed_by' => auth()->id(),
                        ]);

                        $request->syncStatusAndNotify();
                        });
                    }),

                Action::make('reject')
                    ->label('Отклонить')
                    ->icon('heroicon-m-x-mark')
                    ->color('danger')
                    ->visible(fn (VacationRequestDay $record): bool => $record->request?->telegram_review_version === null && $record->status !== 'rejected')
                    ->requiresConfirmation()
                    ->schema([
                        Textarea::make('admin_comment')
                            ->label('Причина отказа')
                            ->rows(3)
                            ->default(fn (VacationRequestDay $record) => $record->admin_comment),
                    ])
                    ->action(function (VacationRequestDay $record, array $data): void {
                        abort_unless($record->request()->first()?->telegram_review_version === null, 409, 'Используйте общую форму рассмотрения.');
                        Gate::authorize('review', $record);
                        $request = $record->request;

                        $adminComment = filled($data['admin_comment'] ?? null)
                            ? trim((string) $data['admin_comment'])
                            : null;

                        $changed =
                            $record->status !== 'rejected'
                            || $record->admin_comment !== $adminComment;

                        if ($changed) {
                            $request->resetNotification();
                        }

                        $record->update([
                            'status' => 'rejected',
                            'admin_comment' => $adminComment,
                            'reviewed_at' => now(),
                            'reviewed_by' => auth()->id(),
                        ]);

                        $request->syncStatusAndNotify();
                    }),

                Action::make('reset')
                    ->label('Сбросить')
                    ->icon('heroicon-m-arrow-path')
                    ->color('gray')
                    ->visible(fn (VacationRequestDay $record): bool => $record->request?->telegram_review_version === null && $record->status !== 'pending')
                    ->requiresConfirmation()
                    ->action(function (VacationRequestDay $record): void {
                        abort_unless($record->request()->first()?->telegram_review_version === null, 409, 'Используйте общую форму рассмотрения.');
                        Gate::authorize('review', $record);
                        $request = $record->request;

                        $record->update([
                            'status' => 'pending',
                            'admin_comment' => null,
                            'reviewed_at' => null,
                            'reviewed_by' => null,
                        ]);

                        $request->resetNotification();
                        $request->recalculateStatus();
                    }),
            ]);
    }

    protected static function statusLabel(?string $status): string
    {
        return match ($status) {
            'approved' => 'Одобрено',
            'rejected' => 'Отклонено',
            default => 'На рассмотрении',
        };
    }

    protected static function statusColor(?string $status): string
    {
        return match ($status) {
            'approved' => 'success',
            'rejected' => 'danger',
            default => 'info',
        };
    }
}
