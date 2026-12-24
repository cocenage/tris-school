<?php

namespace App\Filament\Resources\TeaCategories\Pages;

use App\Filament\Resources\TeaCategories\TeaCategoryResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;

class ManageTeaCategories extends ManageRecords
{
    protected static string $resource = TeaCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [Action::make('create')->label('Добавить категорию')
            ->url(TeaCategoryResource::getUrl('create'))->visible(fn () => TeaCategoryResource::canAccess())];
    }
}
