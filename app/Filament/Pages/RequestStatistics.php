<?php

namespace App\Filament\Pages;

use App\Services\Forms\StaffRequestStatistics;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Validator;
use UnitEnum;

class RequestStatistics extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationLabel = 'Статистика заявок';

    protected static ?string $title = 'Статистика заявок';

    protected static string|UnitEnum|null $navigationGroup = 'Заявки';

    protected static ?string $slug = 'request-statistics';

    protected string $view = 'filament.pages.request-statistics';

    public string $from = '';
    public string $to = '';

    public static function canAccess(): bool
    {
        $user = auth()->user();
        return $user && $user->is_active === true && $user->isApproved() && $user->isAdmin();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->from = now('Europe/Rome')->startOfMonth()->toDateString();
        $this->to = now('Europe/Rome')->toDateString();
    }

    public function apply(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validateRange();
    }

    private function validateRange(): bool
    {
        $validator = Validator::make(['from' => $this->from, 'to' => $this->to], [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        if ($validator->fails()) {
            $this->addError('range', 'Укажите корректные даты начала и окончания.');
            return false;
        }
        if (CarbonImmutable::parse($this->from)->diffInDays(CarbonImmutable::parse($this->to)) > 365) {
            $this->addError('range', 'Выберите период не более 366 дней.');
            return false;
        }
        $this->resetErrorBag('range');
        return true;
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        return ['report' => $this->validateRange() ? app(StaffRequestStatistics::class)->report($this->from, $this->to) : null];
    }
}
