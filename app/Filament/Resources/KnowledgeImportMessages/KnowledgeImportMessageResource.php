<?php

namespace App\Filament\Resources\KnowledgeImportMessages;

use App\Filament\Resources\Instructions\InstructionResource;
use App\Filament\Resources\KnowledgeImportMessages\Pages\ListKnowledgeImportMessages;
use App\Models\KnowledgeImportMessage;
use App\Services\Knowledge\TelegramKnowledgeInbox;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;

class KnowledgeImportMessageResource extends Resource
{
    protected static ?string $model = KnowledgeImportMessage::class;

    protected static string|\UnitEnum|null $navigationGroup = 'База знаний';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox';

    protected static ?string $navigationLabel = 'Неразобранные материалы';

    protected static ?string $modelLabel = 'исходное сообщение';

    protected static ?string $pluralModelLabel = 'Неразобранные материалы';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('message_id')
            ->columns([
                TextColumn::make('topic')->label('Тема Telegram')->searchable()->wrap(),
                TextColumn::make('text')->label('Сообщение')->searchable()->limit(160)->wrap(),
                TextColumn::make('source_date')->label('Дата в экспорте')->toggleable(),
                TextColumn::make('media')->label('Вложения')
                    ->state(fn (KnowledgeImportMessage $record): string => $record->media === [] ? '—' : count($record->media).' / отсутствует: '.collect($record->media)->where('available', false)->count()),
                TextColumn::make('status')->label('Состояние')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'pending' => 'Не разобрано',
                        'converted' => 'Создан черновик',
                        'ignored' => 'Пропущено',
                        default => $state,
                    }),
                TextColumn::make('source_key')->label('Форум')->searchable()->toggleable(),
                TextColumn::make('message_id')->label('ID')->sortable()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->label('Состояние')->options([
                    'pending' => 'Не разобрано', 'converted' => 'Создан черновик', 'ignored' => 'Пропущено',
                ])->default('pending'),
                SelectFilter::make('topic')->label('Тема Telegram')
                    ->options(fn (): array => KnowledgeImportMessage::query()->distinct()->orderBy('topic')->pluck('topic', 'topic')->all()),
            ])
            ->recordActions([
                Action::make('inspect')->label('Открыть')->icon('heroicon-o-eye')
                    ->modalHeading(fn (KnowledgeImportMessage $record): string => $record->topic.' · '.$record->message_id)
                    ->modalContent(fn (KnowledgeImportMessage $record) => view('filament.knowledge-import-message', ['record' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Закрыть'),
                Action::make('draft')->label('Черновик')->url(fn (KnowledgeImportMessage $record): string => InstructionResource::getUrl('edit', ['record' => $record->instruction_id]))
                    ->visible(fn (KnowledgeImportMessage $record): bool => $record->status === 'converted' && $record->instruction !== null),
            ])
            ->toolbarActions([
                BulkAction::make('createDraft')->label('Создать одну запись')
                    ->icon('heroicon-o-document-plus')
                    ->schema([TextInput::make('title')->label('Название записи')->required()->maxLength(255)])
                    ->modalDescription('Выбранные текстовые сообщения будут объединены по порядку в один закрытый черновик. Сообщения с медиа пока остаются в очереди.')
                    ->action(function (Collection $records, array $data) {
                        $instruction = app(TelegramKnowledgeInbox::class)->createDraft(auth()->user(), $records->modelKeys(), $data['title']);
                        Notification::make()->title('Черновик создан')->success()->send();

                        return redirect(InstructionResource::getUrl('edit', ['record' => $instruction]));
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('ignore')->label('Пропустить')->requiresConfirmation()
                    ->action(fn (Collection $records) => app(TelegramKnowledgeInbox::class)->setIgnored(auth()->user(), $records->modelKeys(), true))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('restore')->label('Вернуть в разбор')
                    ->action(fn (Collection $records) => app(TelegramKnowledgeInbox::class)->setIgnored(auth()->user(), $records->modelKeys(), false))
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListKnowledgeImportMessages::route('/')];
    }
}
