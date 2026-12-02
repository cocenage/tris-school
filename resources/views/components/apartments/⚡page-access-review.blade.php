<?php

use App\Models\ApartmentAccessRequest;
use App\Services\Apartments\ApartmentAccessRequests;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    public array $comments = [];

    public function boot(): void
    {
        abort_unless(app(ApartmentAccessRequests::class)->canReview(auth()->user()), 403);
    }

    public function decide(int $id, string $decision): void
    {
        $this->validate(['comments.'.$id => 'nullable|string|max:600']);
        app(ApartmentAccessRequests::class)->decide(auth()->user(), $id, $decision, $this->comments[$id] ?? null);
        unset($this->comments[$id]);
        $this->resetPage();
    }

    public function getRequestsProperty()
    {
        abort_unless(app(ApartmentAccessRequests::class)->canReview(auth()->user()), 403);
        return ApartmentAccessRequest::query()->where('status', 'pending')->with('user')->oldest()->paginate(15);
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>
<div class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#171717]">
    <a href="{{ route('page-apartments') }}" wire:navigate class="mb-4 inline-flex items-center gap-2 text-sm"><x-heroicon-o-arrow-left class="size-4" /> Квартиры</a>
    <x-mobile.page-header title="Запросы доступа" class="mb-5" />
    @php($requests = $this->requests)
    <div class="space-y-3">
        @forelse($requests as $record)
            <article wire:key="access-{{ $record->id }}" class="space-y-3 rounded-[24px] bg-white p-4">
                <div class="font-semibold">{{ $record->apartment_name }}</div>
                <p class="text-sm text-[#777777]">{{ $record->user?->name }}</p>
                <p class="whitespace-pre-wrap break-words text-sm">{{ $record->comment }}</p>
                <textarea wire:model="comments.{{ $record->id }}" rows="2" maxlength="600" class="w-full rounded-2xl border-0 bg-[#F5F5F5] p-3 text-sm" placeholder="Комментарий (необязательно)"></textarea>
                <div class="grid grid-cols-2 gap-2">
                    @foreach(['today' => 'На сегодня', 'week' => 'На неделю', 'forever' => 'Бессрочно', 'reject' => 'Отказать'] as $value => $label)
                        <button type="button" wire:click="decide({{ $record->id }}, '{{ $value }}')" wire:confirm="Подтвердить решение?" wire:loading.attr="disabled" @class(['rounded-full px-3 py-2.5 text-sm font-medium', 'bg-[#FDEDEC] text-[#A32F29]' => $value === 'reject', 'bg-[#EAF7EF] text-[#1F7A45]' => $value !== 'reject'])>{{ $label }}</button>
                    @endforeach
                </div>
            </article>
        @empty
            <x-mobile.empty-state title="Нет новых запросов" description="Все запросы доступа рассмотрены." />
        @endforelse
    </div>
    <div class="mt-4"><x-mobile.pagination :paginator="$requests" /></div>
</div>
