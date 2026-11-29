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
    $city = StaffDirectory::city($employee);
    $status = app(StaffDirectory::class)->todayStatuses([$employee])->get($employee->id, 'unknown');
@endphp

<div class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#171717]">
    <div class="mb-5 flex items-center gap-3">
        <a href="{{ route('page-users') }}" wire:navigate class="tris-mobile-press grid size-10 shrink-0 place-items-center rounded-full bg-white" aria-label="Назад к пользователям"><x-heroicon-o-arrow-left class="size-5" /></a>
        <x-mobile.page-header title="Сотрудник" />
    </div>
    <div class="rounded-[24px] bg-white p-4">
        <div class="grid grid-cols-[1fr_auto_1fr] items-start gap-2">
            <div class="text-[14px] font-medium">{{ StaffDirectory::roleLabel($employee->role) }}@if($city !== '')<div class="text-[12px] font-normal text-[#777777]">{{ $city }}</div>@endif</div>
            <x-mobile.user-avatar :employee="$employee" :status="$status" size="lg" />
            <div class="text-right">
                @if($employee->work_started_at && $employee->work_started_at->lte(now()))
                    <div class="text-[16px] font-semibold">{{ (int) $employee->work_started_at->diffInMonths(now()) }} мес.</div>
                    <div class="text-[12px] text-[#777777]">В команде</div>
                @endif
            </div>
        </div>
        <h2 class="mt-3 text-center text-[22px] font-semibold leading-tight">{{ $employee->name ?: 'Сотрудник' }}</h2>
        @if(filled($employee->tris_id))
            <p class="mt-1 text-center text-[12px] text-[#777777]">TRIS ID · {{ $employee->tris_id }}</p>
        @endif
    </div>
    @if(in_array($employee->role, ['cleaner', 'supervisor'], true))
        <a href="{{ route('page-profile.employee-history', $employee) }}" wire:navigate class="tris-mobile-card-press mt-3 flex items-center gap-3 rounded-[24px] bg-white p-4">
            <x-heroicon-o-clipboard-document-check class="size-5 shrink-0" />
            <span class="flex-1 text-[15px] font-semibold">История контролей и коучингов</span>
            <x-heroicon-o-chevron-right class="size-4 text-[#999999]" />
        </a>
    @endif
</div>
