<?php

use App\Models\User;
use App\Services\StaffDirectory;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $employeeId;

    public function mount(User $employee): void
    {
        $this->employeeId = $employee->id;
        $this->employee;
        if ($this->employeeId === (int) auth()->id()) {
            $this->redirectRoute('page-profile', navigate: true);
        }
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
@endphp

<div x-data="{ profileTab: 0 }" class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pb-8 pt-[42px] text-[#171717]">
    <x-mobile.page-header title="Профиль" class="mb-5" />
    <x-mobile.profile-identity :employee="$employee" :status="$summary['status']" />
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
</div>
