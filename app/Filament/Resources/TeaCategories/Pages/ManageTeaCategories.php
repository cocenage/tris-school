<?php

namespace App\Filament\Resources\TeaCategories\Pages;

use App\Filament\Resources\TeaCategories\TeaCategoryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageTeaCategories extends ManageRecords
{
    protected static string $resource = TeaCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Добавить категорию')->visible(fn () => TeaCategoryResource::canAccess())];
    }
}
