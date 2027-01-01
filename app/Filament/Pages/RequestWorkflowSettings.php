<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\Forms\RequestLifecycle;
use App\Services\Forms\RequestWorkflowService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use UnitEnum;

class RequestWorkflowSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-group';
    protected static ?string $navigationLabel = 'Ответственный за заявки';
    protected static ?string $title = 'Ответственный за заявки';
    protected static string|UnitEnum|null $navigationGroup = 'Заявки';
    protected string $view = 'filament.pages.request-workflow-settings';

    public ?int $responsible = null;
    public ?int $backup = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();
        return Filament::getCurrentPanel()?->getId() === 'admin'
            && $user?->isApproved() && $user->isAdmin() && $user->is_active;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        if (!RequestWorkflowService::available()) return;
        $settings = DB::table('request_workflow_settings')->whereIn('kind', array_keys(RequestLifecycle::TYPES))->get();
        $ids = $settings->pluck('responsible_id')->unique();
        if ($settings->count() === count(RequestLifecycle::TYPES) && $ids->count() === 1 && $ids->first()) {
            $this->responsible = (int) $ids->first();
        }
        $backups = $settings->pluck('backup_responsible_id')->unique();
        if ($backups->count() === 1 && $backups->first()) $this->backup = (int) $backups->first();
    }

    #[Computed]
    public function people()
    {
        $service = app(RequestWorkflowService::class);
        return User::activeStaff()->whereIn('role', ['admin', 'supervisor'])->orderBy('name')->get()
            ->filter(fn ($person) => $service->eligibleForAll($person));
    }

    public function save(): void
    {
        abort_unless(static::canAccess() && RequestWorkflowService::available(), 403);
        $this->validate(['responsible' => 'required|integer', 'backup' => 'required|integer|different:responsible']);
        if (!$this->people->contains('id', $this->responsible)) {
            $this->addError('responsible', 'Выберите сотрудника с доступом ко всем типам заявок.');
            return;
        }
        if (!$this->people->contains('id', $this->backup)) {
            $this->addError('backup', 'Выберите второго сотрудника с нужными правами.');
            return;
        }
        app(RequestWorkflowService::class)->configureResponsibleForAll(auth()->user(), $this->responsible, $this->backup);
        Notification::make()->title('Суперы сохранены')->success()->send();
    }
}
