<?php

namespace App\Filament\Resources\DayOffRequests\Tables;

use App\Filament\Resources\DayOffRequests\DayOffRequestResource;
use App\Models\DayOffRequest;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class DayOffRequestsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user', 'days']))
            ->recordTitleAttribute('user_name')
            ->recordUrl(fn ($record) => Filament::getCurrentPanel()?->getId() === 'education'
                ? DayOffRequestResource::getUrl('view', ['record' => $record])
                : DayOffRequestResource::getUrl($record->telegram_review_version !== null ? 'view' : 'edit', ['record' => $record]))
            ->defaultSort('created_at', 'desc')

            ->columns([
                TextColumn::make('user.name')
                    ->label('Сотрудник')
                    ->wrap()
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (DayOffRequest $record): string => $record->days->sortBy('date')->map(fn ($day): string => Carbon::parse($day->date)->format('d.m'))->implode(', ') ?: 'Даты не указаны'),

                TextColumn::make('dates')->visibleFrom('md')
                    ->label('Даты')
                    ->state(function (DayOffRequest $record): string {
                        if ($record->days->isEmpty()) {
                            return '—';
                        }

                        return $record->days
                            ->sortBy('date')
                            ->map(fn ($day): string => Carbon::parse($day->date)->format('d.m.Y'))
                            ->implode(', ');
                    })
                    ->wrap(),

                TextColumn::make('days_count')->visibleFrom('md')
                    ->label('Дней')
                    ->state(fn (DayOffRequest $record): int => $record->days->count())
                    ->badge()
                    ->color('gray'),

                TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::statusLabel($state))
                    ->color(fn (?string $state): string => self::statusColor($state))
                    ->sortable(),

                TextColumn::make('reason')->visibleFrom('md')
                    ->label('Причина')
                    ->limit(70)
                    ->wrap()
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('admin_comment')->visibleFrom('md')
                    ->label('Комментарий администратора')
                    ->limit(50)
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),

            ])

            ->filters([
                SelectFilter::make('status')
                    ->label('Статус заявки')
                    ->options([
                        'pending' => 'На рассмотрении',
                        'approved' => 'Одобрено',
                        'rejected' => 'Отклонено',
                        'partially_approved' => 'Частично одобрено',
                    ])
                    ->placeholder('Все'),

                SelectFilter::make('user_id')
                    ->label('Сотрудник')
                    ->relationship('user', 'name')
                    ->searchable()
                    ->preload(),

                Filter::make('day_date')
                    ->label('Дата выходного')
                    ->form([
                        DatePicker::make('day_from')
                            ->label('Дата от')
                            ->native(false),

                        DatePicker::make('day_until')
                            ->label('Дата до')
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when(
                            ($data['day_from'] ?? null) || ($data['day_until'] ?? null),
                            function (Builder $query) use ($data): Builder {
                                return $query->whereHas('days', function (Builder $daysQuery) use ($data): void {
                                    $daysQuery
                                        ->when(
                                            $data['day_from'] ?? null,
                                            fn (Builder $q, $date): Builder => $q->whereDate('date', '>=', $date),
                                        )
                                        ->when(
                                            $data['day_until'] ?? null,
                                            fn (Builder $q, $date): Builder => $q->whereDate('date', '<=', $date),
                                        );
                                });
                            }
                        );
                    }),
            ])

            ->actions([
                ActionGroup::make([
                    Action::make('approve')
                        ->label('Одобрить всё')
                        ->icon('heroicon-m-check')
                        ->color('success')
                        ->visible(fn (DayOffRequest $record): bool => $record->telegram_review_version === null && $record->status !== 'approved')
                        ->requiresConfirmation()
                        ->action(function (DayOffRequest $record): void {
                            abort_unless($record->fresh()?->telegram_review_version === null, 409, 'Используйте общую форму рассмотрения.');
                            Gate::authorize('review', $record);
                            \Illuminate\Support\Facades\DB::transaction(function () use ($record): void {
                                $employee = \App\Models\User::query()->whereKey($record->user_id)->lockForUpdate()->firstOrFail();
                                $days = $record->days()->reorder('id')->lockForUpdate()->get();
                                $record = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
                                abort_unless($record->telegram_review_version === null, 409);
                                foreach ($days as $day) {
                                    if ($day->status === 'approved') {
                                        continue;
                                    }
                                    $conflict = app(\App\Services\Calendar\EmployeeCalendarConflictService::class)
                                        ->reason($employee, $day->date->toDateString(), 'day_off', (int) $day->id);
                                    if ($conflict !== null) {
                                        \Filament\Notifications\Notification::make()->title('Заявка не одобрена')
                                            ->body($day->date->format('d.m.Y').': '.$conflict)->warning()->send();
                                        return;
                                    }
                                }

                                foreach ($days as $day) {
                                    if ($day->status !== 'approved') {
                                        $day->update([
                                            'status' => 'approved',
                                            'admin_comment' => null,
                                            'reviewed_at' => now(),
                                            'reviewed_by' => auth()->id(),
                                        ]);
                                    }
                                }
                                $record->resetNotification();
                                $record->syncStatusAndNotify();
                            });
                        }),

                    Action::make('reject')
                        ->label('Отклонить всё')
                        ->icon('heroicon-m-x-mark')
                        ->color('danger')
                        ->visible(fn (DayOffRequest $record): bool => $record->telegram_review_version === null && $record->status !== 'rejected')
                        ->requiresConfirmation()
                        ->schema([
                            Textarea::make('admin_comment')
                                ->label('Комментарий администратора')
                                ->rows(3)
                                ->default(fn (DayOffRequest $record) => $record->admin_comment),
                        ])
                        ->action(function (DayOffRequest $record, array $data): void {
                            abort_unless($record->fresh()?->telegram_review_version === null, 409, 'Используйте общую форму рассмотрения.');
                            Gate::authorize('review', $record);
                            \Illuminate\Support\Facades\DB::transaction(function () use ($record, $data): void {
                                $record = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
                                abort_unless($record->telegram_review_version === null, 409);
                                $adminComment = filled($data['admin_comment'] ?? null)
                                    ? trim((string) $data['admin_comment'])
                                    : $record->admin_comment;
                                $record->days()->lockForUpdate()->update([
                                    'status' => 'rejected',
                                    'admin_comment' => $adminComment,
                                    'reviewed_at' => now(),
                                    'reviewed_by' => auth()->id(),
                                ]);
                                $record->update(['status' => 'rejected', 'admin_comment' => $adminComment]);
                                $record->resetNotification();
                                $record->syncStatusAndNotify();
                            });
                        }),

                    Action::make('set_admin_comment')
                        ->visible(fn (DayOffRequest $record): bool => $record->telegram_review_version === null)
                        ->label('Комментарий администратора')
                        ->icon('heroicon-m-chat-bubble-left-right')
                        ->color('gray')
                        ->schema([
                            Textarea::make('admin_comment')
                                ->label('Комментарий администратора')
                                ->rows(4)
                                ->default(fn (DayOffRequest $record) => $record->admin_comment),
                        ])
                        ->action(function (DayOffRequest $record, array $data): void {
                            abort_unless($record->fresh()?->telegram_review_version === null, 409, 'Используйте общую форму рассмотрения.');
                            Gate::authorize('review', $record);
                            $record->update([
                                'admin_comment' => filled($data['admin_comment'] ?? null)
                                    ? trim((string) $data['admin_comment'])
                                    : null,
                            ]);
                        }),

                    Action::make('compact_review')
                        ->label('Рассмотреть заявку')
                        ->visible(fn (DayOffRequest $record): bool => $record->telegram_review_version !== null && (int) $record->telegram_review_version === 0 && auth()->user()?->isAdmin())
                        ->url(fn (DayOffRequest $record): string => route('structured.admin.show', ['day_off', $record->id])),

                    ViewAction::make()
                        ->label('Открыть'),

                    EditAction::make()
                        ->visible(fn (DayOffRequest $record): bool => $record->telegram_review_version === null)
                        ->label('Обработать'),
                ]),
            ])

            ->bulkActions([]);
    }

    protected static function statusLabel(?string $status): string
    {
        return match ($status) {
            'approved' => 'Одобрено',
            'rejected' => 'Отклонено',
            'partially_approved' => 'Частично одобрено',
            default => 'На рассмотрении',
        };
    }

    protected static function statusColor(?string $status): string
    {
        return match ($status) {
            'approved' => 'success',
            'rejected' => 'danger',
            'partially_approved' => 'warning',
            default => 'info',
        };
    }
}
