<?php

use App\Models\User;
use App\Services\StaffDirectory;
use App\Services\EmployeeDossier;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    #[Locked]
    public int $employeeId;

    #[Locked]
    public string $dossierKind = '';

    public string $dossierNoteType = 'note';
    public string $dossierBody = '';
    public array $dossierPhotos = [];
    public string $dossierFilter = 'all';

    #[Locked]
    public int $dossierLimit = 30;

    public function mount(User $employee): void
    {
        $this->employeeId = $employee->id;
        $this->employee;
        if ($this->employeeId === (int) auth()->id()) {
            $this->redirectRoute('page-profile', navigate: true);
        }
    }

    #[Computed]
    public function dossier(): array
    {
        $service = app(EmployeeDossier::class);
        $employee = $this->employee;
        $service->authorize($employee);
        $filter = in_array($this->dossierFilter, ['all', 'notes', 'quality', 'events'], true)
            ? $this->dossierFilter : 'all';

        return $service->summary($employee)
            + ['history' => $service->history($employee, $filter, $this->dossierLimit + 1)];
    }

    public function startDossierEntry(string $kind): void
    {
        $service = app(EmployeeDossier::class);
        $employee = $this->employee;
        $service->authorize($employee);
        abort_unless(in_array($kind, ['portrait', 'attention', 'note'], true), 422);
        $this->resetValidation();
        $this->dossierKind = $kind;
        $this->dossierNoteType = 'note';
        $this->reset('dossierPhotos');
        $this->dossierBody = $kind === 'portrait'
            ? ($service->summary($employee)['portrait']->body ?? '') : '';
    }

    public function cancelDossierEntry(): void
    {
        app(EmployeeDossier::class)->authorize($this->employee);
        $this->reset('dossierKind', 'dossierBody', 'dossierNoteType', 'dossierPhotos');
        $this->resetValidation();
    }

    public function saveDossierEntry(): void
    {
        $service = app(EmployeeDossier::class);
        $employee = $this->employee;
        $service->authorize($employee);
        abort_unless(in_array($this->dossierKind, ['portrait', 'attention', 'note'], true), 422);
        $this->dossierBody = trim($this->dossierBody);
        $this->validate([
            'dossierBody' => ['required', 'string', 'max:4000'],
            'dossierNoteType' => ['required', Rule::in(array_keys(EmployeeDossier::NOTE_TYPES))],
        ]);
        $service->add($employee, $this->dossierKind === 'note' ? $this->dossierNoteType : $this->dossierKind, $this->dossierBody, $this->dossierKind === 'note' ? $this->dossierPhotos : []);
        $this->cancelDossierEntry();
        unset($this->dossier);
    }

    public function closeDossierAttention(int $record): void
    {
        app(EmployeeDossier::class)->closeAttention($this->employee, $record);
        unset($this->dossier);
    }

    public function loadMoreDossier(): void
    {
        app(EmployeeDossier::class)->authorize($this->employee);
        $this->dossierLimit = min(999, $this->dossierLimit + 30);
        unset($this->dossier);
    }

    public function updatedDossierFilter(): void
    {
        app(EmployeeDossier::class)->authorize($this->employee);
        $this->dossierLimit = 30;
        unset($this->dossier);
    }

    #[Computed]
    public function employee(): User
    {
        return app(StaffDirectory::class)->query(auth()->user())->findOrFail($this->employeeId);
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>

@php
    $employee = $this->employee;
    $summary = app(\App\Services\MobileProfileSummary::class)->forEmployee($employee);
    $staff = $summary['available'];
    $canViewDossier = EmployeeDossier::canView(auth()->user(), $employee);
@endphp

<div x-data="{ profileTab: {{ $canViewDossier && request()->query('tab') === 'dossier' ? 3 : 0 }} }" class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pb-8 pt-[42px] text-[#171717]">
    <x-mobile.page-header title="Профиль" class="mb-5" />
    <x-mobile.profile-identity :employee="$employee" :status="$summary['status']" :dossier="$canViewDossier" />
    @if(in_array($employee->role, ['cleaner', 'supervisor'], true) && \Illuminate\Support\Facades\Gate::allows('view-employee-calendars'))
        <a href="{{ \App\Services\PlannerCalendarLink::forDay($employee->id === auth()->id() ? null : $employee->id) }}" wire:navigate class="tris-mobile-press mt-3 flex min-h-14 items-center gap-3 rounded-[24px] bg-white px-4 py-3">
            <x-mobile.request-icon type="schedule" class="size-6 shrink-0" />
            <span class="min-w-0 flex-1 text-[14px] font-medium">Рабочий график</span>
            <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" />
        </a>
    @endif
    @if($employee->role === 'supervisor' && ($employee->quality_visible ?? true))
        <a href="{{ route('page-quality-department', ['member' => $employee->id]) }}" wire:navigate class="tris-mobile-press mt-3 flex items-center gap-3 rounded-[24px] bg-white px-4 py-4">
            <x-heroicon-o-user-circle class="size-6 shrink-0 text-[#777777]" />
            <span class="min-w-0 flex-1 text-[14px] font-medium">Профиль для клинеров</span>
            <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" />
        </a>
    @endif
    <div id="profile-panel-0" role="tabpanel" aria-labelledby="profile-tab-0" x-show="profileTab === 0" x-transition:enter="transition ease-out duration-200 motion-reduce:transition-none" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0" class="mt-5">
        <x-mobile.profile-quality :summary="$summary" :employee-id="$employee->id" :staff="$staff" />
    </div>
    <div id="profile-panel-1" role="tabpanel" aria-labelledby="profile-tab-1" x-show="profileTab === 1" style="display:none" x-transition:enter="transition ease-out duration-200 motion-reduce:transition-none" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0" class="mt-5">
        <x-mobile.profile-growth :summary="$summary" />
    </div>
    <div id="profile-panel-2" role="tabpanel" aria-labelledby="profile-tab-2" x-show="profileTab === 2" style="display:none" x-transition:enter="transition ease-out duration-200 motion-reduce:transition-none" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0" class="mt-5">
        <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4">
            @foreach(['Должность' => StaffDirectory::roleLabel($employee->role), 'Город' => StaffDirectory::city($employee), 'Район' => StaffDirectory::district($employee), 'Начало работы' => $employee->work_started_at?->format('d.m.Y')] as $label => $value)
                @if(filled($value))<div class="py-3"><div class="text-[12px] text-[#777777]">{{ $label }}</div><div class="mt-1 text-[15px] font-medium">{{ $value }}</div></div>@endif
            @endforeach
        </div>
    </div>
    @if($canViewDossier)
        <div id="profile-panel-3" role="tabpanel" aria-labelledby="profile-tab-3" x-show="profileTab === 3" style="display:none" x-transition:enter="transition ease-out duration-200 motion-reduce:transition-none" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0" class="mt-5 pb-8">
            @include('components.mobile.profile-dossier')
        </div>
    @endif
</div>
