<?php

use App\Services\Controls\ControlRecommendations;
use App\Services\RolePreviewContext;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user?->isApproved() && $user->is_active && in_array($user->role, ['supervisor', 'admin'], true), 403);
        app(RolePreviewContext::class)->assertWritable();
    }

    #[Computed]
    public function pending()
    {
        return app(ControlRecommendations::class)->pending(auth()->user());
    }
};
?>

<x-slot:header>
    <div class="flex h-[70px] items-center justify-between px-5">
        <a href="{{ url('/home') }}" wire:navigate aria-label="Назад" class="grid size-11 place-items-center rounded-full bg-[#E9E9E9]"><x-heroicon-o-arrow-left class="size-5" /></a>
        <span class="text-[18px] font-medium">Рекомендации</span>
        <span class="size-11"></span>
    </div>
</x-slot:header>

<div class="mx-auto max-w-2xl space-y-3 px-5 py-5">
    <h1 class="text-[26px] font-bold tracking-tight">Рекомендации</h1>
    <p class="text-sm text-[#777]">Ожидают заполнения: {{ $this->pending->count() }}</p>
    @forelse($this->pending as $draft)
        <a wire:key="recommendation-{{ $draft->id }}" href="{{ route('page-profile.checks.result', ['controlResponse' => $draft->response, 'from' => 'recommendations']) }}" wire:navigate class="flex items-center justify-between gap-3 rounded-[24px] bg-white p-4">
            <span class="min-w-0">
                <span class="block font-semibold">{{ $draft->response->cleaner?->name ?? 'Сотрудник' }} · {{ $draft->response->apartment?->name ?? 'Квартира' }}</span>
                <span class="mt-1 block text-sm text-[#777]">Контроль · {{ $draft->response->inspection_date?->format('d.m.Y') ?? $draft->created_at->format('d.m.Y') }}</span>
                <span class="mt-1 block text-sm text-[#285B86]">{{ filled($draft->body) ? 'Продолжить заполнение' : 'Добавить рекомендации' }}</span>
            </span>
            <x-heroicon-o-chevron-right class="size-5 shrink-0 text-[#777]" />
        </a>
    @empty
        <p class="rounded-[24px] bg-white p-4 text-sm text-[#777]">Все рекомендации заполнены.</p>
    @endforelse
</div>
