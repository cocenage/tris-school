<?php

namespace App\Filament\Resources\ApartmentAccessRequests\Pages;

use App\Filament\Resources\ApartmentAccessRequests\ApartmentAccessRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListApartmentAccessRequests extends ListRecords
{
    protected static string $resource = ApartmentAccessRequestResource::class;
}
