<?php

namespace App\Filament\Resources\KnowledgeImportMessages\Pages;

use App\Filament\Resources\KnowledgeImportMessages\KnowledgeImportMessageResource;
use App\Services\Knowledge\TelegramKnowledgeInbox;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListKnowledgeImportMessages extends ListRecords
{
    protected static string $resource = KnowledgeImportMessageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importTelegram')->label('Загрузить экспорт Telegram')
                ->icon('heroicon-o-arrow-up-tray')
                ->schema([
                    TextInput::make('source_key')->label('Постоянный ключ форума')
                        ->default('staff-forum')->required()->maxLength(100)
                        ->regex('/\A[a-zA-Z0-9][a-zA-Z0-9_-]*\z/')
                        ->helperText('Один и тот же ключ для всех топиков одного форума. Для другого форума задайте другой ключ.'),
                    FileUpload::make('archive')->label('ZIP с HTML-экспортом')
                        ->disk('local')->directory('knowledge-inbox/uploads')->visibility('private')
                        ->acceptedFileTypes(['application/zip', 'application/x-zip-compressed'])
                        ->maxSize(256000)->required(),
                ])
                ->action(function (array $data): void {
                    $report = app(TelegramKnowledgeInbox::class)->import(auth()->user(), $data['archive'], $data['source_key']);
                    Notification::make()
                        ->title('Импорт завершён')
                        ->body('Новых: '.$report['new'].' · Повторов: '.$report['duplicate'].' · С медиа: '.$report['with_media'].' · Изменённых: '.$report['conflict'])
                        ->success()->send();
                }),
        ];
    }
}
