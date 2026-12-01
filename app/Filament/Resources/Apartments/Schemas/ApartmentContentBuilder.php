<?php

namespace App\Filament\Resources\Apartments\Schemas;

use App\Models\ApartmentInformationSection;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;

final class ApartmentContentBuilder
{
    public static function make(): Builder
    {
        return Builder::make('blocks')
            ->label('Конструктор содержимого')
            ->helperText('Добавляйте блоки в нужном порядке. Ранее заполненный текст и неиспользованные вложения сохраняются.')
            ->columnSpanFull()
            ->reorderable()
            ->collapsible()
            ->blocks([
                Block::make('text')->label('Текст')->schema([
                    self::title(),
                    Textarea::make('content')->label('Текст')->required()->rows(5)->maxLength(20000),
                ]),
                Block::make('facts')->label('Характеристики')->schema([
                    self::title(),
                    self::pairs('Характеристики', 'Параметр', 'Значение'),
                ]),
                Block::make('inventory')->label('Комплектация')->schema([
                    self::title(),
                    Repeater::make('items')->label('Предметы')->schema([
                        TextInput::make('name')->label('Предмет')->required()->maxLength(255),
                        TextInput::make('quantity')->label('Количество')->required()->maxLength(100),
                        TextInput::make('note')->label('Примечание / место хранения')->maxLength(500),
                    ])->minItems(1)->maxItems(100)->columns(2)->reorderable()->columnSpanFull(),
                ]),
                Block::make('steps')->label('Пошаговая инструкция')->schema([
                    self::title(),
                    Repeater::make('items')->label('Шаги')->schema([
                        TextInput::make('title')->label('Действие')->required()->maxLength(255),
                        Textarea::make('text')->label('Пояснение')->rows(3)->maxLength(4000),
                    ])->minItems(1)->maxItems(50)->reorderable()->columnSpanFull(),
                ]),
                Block::make('checklist')->label('Чек-лист')->schema([
                    self::title(),
                    Repeater::make('items')->label('Пункты')->schema([
                        TextInput::make('text')->label('Что проверить')->required()->maxLength(500),
                    ])->minItems(1)->maxItems(100)->reorderable()->columnSpanFull(),
                ]),
                Block::make('warning')->label('Важное')->schema([
                    self::title(),
                    Textarea::make('content')->label('Предупреждение')->required()->rows(4)->maxLength(4000),
                ]),
                Block::make('gallery')->label('Фотографии и файлы')->schema([
                    self::title(),
                    Select::make('attachment_ids')
                        ->label('Вложения этого раздела')
                        ->multiple()
                        ->options(fn (?ApartmentInformationSection $record): array => $record
                            ? $record->attachments()->get()->mapWithKeys(fn ($attachment) => [
                                $attachment->id => $attachment->caption ?: $attachment->original_name,
                            ])->all() : [])
                        ->searchable()
                        ->required()
                        ->helperText('Сначала сохраните раздел и добавьте вложения в разделе «Вложения», затем выберите их здесь.')
                        ->columnSpanFull(),
                ]),
            ]);
    }

    private static function title(): TextInput
    {
        return TextInput::make('title')->label('Заголовок блока (необязательно)')->maxLength(255);
    }

    private static function pairs(string $label, string $key, string $value): Repeater
    {
        return Repeater::make('items')->label($label)->schema([
            TextInput::make('label')->label($key)->required()->maxLength(255),
            TextInput::make('value')->label($value)->required()->maxLength(500),
        ])->minItems(1)->maxItems(100)->columns(2)->reorderable()->columnSpanFull();
    }
}
