<?php

namespace App\Filament\Pages;

use App\Models\TeaMeeting;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Computed;
use UnitEnum;

class InteractionStatistics extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';
    protected static ?string $navigationLabel = 'Взаимодействия';
    protected static ?string $title = 'Статистика взаимодействий';
    protected static string|UnitEnum|null $navigationGroup = 'Аналитика';
    protected string $view = 'filament.pages.interaction-statistics';

    public string $period = '30';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return Filament::getCurrentPanel()?->getId() === 'admin'
            && $user?->isApproved() && $user->isAdmin() && $user->is_active;
    }

    #[Computed]
    public function statistics(): array
    {
        abort_unless(static::canAccess(), 403);
        $since = now()->subDays(in_array($this->period, ['7', '30', '90'], true) ? (int) $this->period : 30);
        $available = Schema::connection('analytics')->hasTable('academy_interaction_events');
        $events = $available ? DB::connection('analytics')->table('academy_interaction_events')
            ->where('created_at', '>=', $since) : null;
        $totals = $events ? (clone $events)->selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind') : collect();
        $routes = $events ? (clone $events)->selectRaw('route, kind, count(*) as total, count(distinct user_id) as users')
            ->groupBy('route', 'kind')->orderByDesc('total')->limit(100)->get() : collect();
        $tea = TeaMeeting::query()->leftJoin('tea_categories', 'tea_categories.id', '=', 'tea_meetings.category_id')
            ->where('tea_meetings.created_at', '>=', $since)
            ->selectRaw('tea_categories.name as category, count(*) as total,
                sum(case when tea_meetings.submitted_at is not null then 1 else 0 end) as submitted,
                sum(case when tea_meetings.guest_done_at is not null then 1 else 0 end) as confirmed')
            ->groupBy('tea_categories.name')->orderByDesc('total')->get();

        return ['available' => $available, 'totals' => $totals, 'routes' => $routes, 'tea' => $tea];
    }
}
