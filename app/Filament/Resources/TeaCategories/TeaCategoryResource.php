<?php

namespace App\Filament\Resources\TeaCategories;

use App\Models\TeaCategory;
use App\Services\RolePreviewContext;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TeaCategoryResource extends Resource
{
    protected static ?string $model = TeaCategory::class;

    protected static ?string $modelLabel = 'категория чаепития';

    protected static ?string $pluralModelLabel = 'Чаепития';

    protected static ?string $recordTitleAttribute = 'name';

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() && auth()->user()->isApproved()
            && ! app(RolePreviewContext::class)->isActive();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Категория')->required()->unique(ignoreRecord: true)->maxLength(255)->columnSpanFull(),
            Repeater::make('questions')->label('Вопросы')->simple(TextInput::make('question')->required()->maxLength(1000))
                ->required()->minItems(1)->reorderable()->addActionLabel('Добавить вопрос')->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Категория')->searchable()->sortable(),
            TextColumn::make('total')->label('Вопросов')->state(fn (TeaCategory $record) => count($record->questions)),
        ])->recordActions([EditAction::make()->visible(fn () => static::canAccess())]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageTeaCategories::route('/')];
    }
}
