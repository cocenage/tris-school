<?php

namespace App\Filament\Resources\TeaCategories;

use App\Models\TeaCategory;
use App\Services\RolePreviewContext;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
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
            Toggle::make('is_active')->label('Показывать при создании чаепития')->default(true)->columnSpanFull(),
            Repeater::make('questions')->label('Содержание встречи')->schema([
                Select::make('type')->label('Тип блока')->options([
                    'question' => 'Вопрос',
                    'heading' => 'Заголовок',
                    'note' => 'Текст без ответа',
                ])->default('question')->required(),
                Textarea::make('text')->label('Содержание')->required()->maxLength(1000)->rows(2)->columnSpanFull(),
            ])->formatStateUsing(fn (?array $state): array => TeaCategory::blocks($state))
                ->required()->minItems(1)->reorderable()->addActionLabel('Добавить блок')->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Категория')->searchable()->sortable(),
            TextColumn::make('total')->label('Вопросов')->state(fn (TeaCategory $record) => collect(TeaCategory::blocks($record->questions))
                ->where('type', 'question')->count()),
            ToggleColumn::make('is_active')->label('Показывать')->disabled(fn () => ! static::canAccess()),
        ])->recordActions([EditAction::make()->visible(fn () => static::canAccess())]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageTeaCategories::route('/'),
            'create' => Pages\CreateTeaCategory::route('/create'),
        ];
    }
}
