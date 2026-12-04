<?php

namespace App\Filament\Pages;

use App\Services\Analytics\SearchAnalytics;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Computed;
use UnitEnum;

class SearchStatistics extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-magnifying-glass';
    protected static ?string $navigationLabel = 'Поиск';
    protected static ?string $title = 'Статистика поиска';
    protected static string|UnitEnum|null $navigationGroup = 'Аналитика';
    protected string $view = 'filament.pages.search-statistics';

    public string $period = '30';

    public static function canAccess(): bool
    {
        $user = auth()->user();
        return Filament::getCurrentPanel()?->getId() === 'admin'
            && $user?->isApproved() && $user->role === 'admin';
    }

    #[Computed]
    public function statistics(): array
    {
        abort_unless(static::canAccess(), 403);

        return app(SearchAnalytics::class)->summarize((int) $this->period);
    }
}
