<?php

namespace App\Filament\Resources\ApartmentAccessRequests;

use App\Filament\Resources\ApartmentAccessRequests\Pages\ListApartmentAccessRequests;
use App\Models\ApartmentAccessRequest;
use App\Services\Apartments\ApartmentAccessRequests;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class ApartmentAccessRequestResource extends Resource
{
    protected static ?string $model = ApartmentAccessRequest::class;

    protected static ?string $navigationLabel = 'Доступ к квартирам';

    protected static ?string $modelLabel = 'запрос доступа';

    protected static ?string $pluralModelLabel = 'Запросы доступа к квартирам';

    public static function getNavigationGroup(): ?string
    {
        return 'Заявки';
    }

    public static function canViewAny(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'admin'
            && ApartmentAccessRequests::available()
            && app(ApartmentAccessRequests::class)->canReview(auth()->user());
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canViewAny()) {
            return null;
        }
        $count = ApartmentAccessRequest::query()->where('status', 'pending')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        $actions = [];
        foreach (['today' => 'На сегодня', 'week' => 'На неделю', 'forever' => 'Бессрочно', 'reject' => 'Отказать'] as $decision => $label) {
            $actions[] = Action::make($decision)
                ->label($label)
                ->color($decision === 'reject' ? 'danger' : 'success')
                ->visible(fn (ApartmentAccessRequest $record): bool => static::canViewAny() && $record->status === 'pending')
                ->requiresConfirmation()
                ->schema([Textarea::make('comment')->label('Комментарий')->maxLength(600)])
                ->action(function (ApartmentAccessRequest $record, array $data) use ($decision): void {
                    $result = app(ApartmentAccessRequests::class)->decide(auth()->user(), $record->id, $decision, $data['comment'] ?? null);
                    Notification::make()->title($result->status === 'approved' ? 'Доступ предоставлен' : 'В доступе отказано')->success()->send();
                });
        }

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('apartment_name')->label('Квартира')->searchable()->wrap(),
                TextColumn::make('user.name')->label('Сотрудник')->searchable()->wrap(),
                TextColumn::make('comment')->label('Причина')->wrap(),
                TextColumn::make('status')->label('Статус')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'approved' => 'Одобрено',
                        'rejected' => 'Отказано',
                        default => 'На рассмотрении',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'approved' => 'success',
                        'rejected' => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('expires_at')->label('Доступ до')->dateTime('d.m.Y H:i')->placeholder('—'),
                TextColumn::make('admin_comment')->label('Ответ')->wrap()->toggleable(),
                TextColumn::make('created_at')->label('Дата заявки')->dateTime('d.m.Y H:i')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label('Статус')->options(['pending' => 'На рассмотрении', 'approved' => 'Одобрено', 'rejected' => 'Отказано'])->default('pending'),
            ])
            ->recordActions($actions);
    }

    public static function getPages(): array
    {
        return ['index' => ListApartmentAccessRequests::route('/')];
    }
}
