<?php

namespace App\Filament\Resources\InstructionCategories\Schemas;

use App\Models\InstructionCategory;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class InstructionCategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Основное')
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('title')
                            ->label('Название')
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn ($state, callable $set) => $set('slug', Str::slug($state))),

                        TextInput::make('slug')
                            ->label('Slug')
                            ->required()
                            ->unique(ignoreRecord: true),
                    ]),

                    Select::make('parent_id')
                        ->label('Родительская категория')
                        ->placeholder('Самостоятельная категория')
                        ->options(fn (?InstructionCategory $record): array => InstructionCategory::query()
                            ->whereNull('parent_id')
                            ->when($record?->exists, fn ($query) => $query->whereKeyNot($record->getKey()))
                            ->orderBy('sort_order')
                            ->orderBy('title')
                            ->pluck('title', 'id')
                            ->all())
                        ->disabled(fn (?InstructionCategory $record): bool => $record?->exists && $record->children()->exists())
                        ->searchable()
                        ->live()
                        ->helperText('Оставьте пустым для основной категории. Вложенность ограничена одним уровнем.')
                        ->columnSpanFull(),

                    Select::make('card_size')
                        ->label('Размер карточки')
                        ->options(['full' => 'На всю ширину', 'compact' => 'Половина ширины'])
                        ->default('full')
                        ->required()
                        ->visible(fn (\Filament\Schemas\Components\Utilities\Get $get): bool => blank($get('parent_id')))
                        ->helperText('Размер карточки на главной странице базы знаний.')
                        ->columnSpanFull(),

                    Textarea::make('description')
                        ->label('Описание')
                        ->rows(3)
                        ->columnSpanFull(),

                    Grid::make(3)->schema([
                        TextInput::make('emoji')
                            ->label('Emoji')
                            ->maxLength(10),

                        TextInput::make('icon')
                            ->label('Иконка')
                            ->placeholder('heroicon-o-book-open'),

                        ColorPicker::make('color')
                            ->label('Цвет'),
                    ]),

                    Grid::make(2)->schema([
                        TextInput::make('sort_order')
                            ->label('Сортировка')
                            ->numeric()
                            ->default(0),

                        Toggle::make('is_active')
                            ->label('Активна')
                            ->default(true),
                    ]),
                ]),
        ]);
    }
}
