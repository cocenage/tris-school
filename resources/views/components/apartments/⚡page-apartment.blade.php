<?php

use App\Models\Apartment;
use App\Services\Apartments\ApartmentAccessService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;

new class extends Component {
    public Apartment $apartment;

    public function mount(Apartment $apartment, ApartmentAccessService $access): void
    {
        abort_unless($access->canView(auth()->user(), $apartment), 403);

        $this->apartment = $apartment;
    }

    public function getSectionsProperty(): Collection
    {
        abort_unless(app(ApartmentAccessService::class)->canView(auth()->user(), $this->apartment), 403);
        $query = $this->apartment->informationSections()->with('attachments');

        if (! auth()->user()?->isAdmin()) {
            $query->where('is_visible', true);
        }

        return $query->get();
    }

    public function getUnassignedAttachmentsProperty(): Collection
    {
        abort_unless(app(ApartmentAccessService::class)->canView(auth()->user(), $this->apartment), 403);
        return $this->apartment->informationAttachments()
            ->whereNull('information_section_id')
            ->get();
    }

    public function getRelatedStaffProperty(): array
    {
        $actor = auth()->user();
        abort_unless(app(ApartmentAccessService::class)->canView($actor, $this->apartment), 403);

        if (! $actor?->canViewAllStaffActivity() || app(\App\Services\RolePreviewContext::class)->isActive()) {
            return ['access' => collect(), 'controls' => collect()];
        }

        $directory = app(\App\Services\StaffDirectory::class)->query($actor);
        return [
            'access' => (clone $directory)->whereIn('id', $this->apartment->accessGrants()->active()->select('user_id'))->orderBy('name')->get(),
            'controls' => (clone $directory)->whereIn('id', $this->apartment->controlResponses()->where('status', \App\Models\ControlResponse::STATUS_SENT)->select('cleaner_id'))->orderBy('name')->get(),
        ];
    }

    public function imageUrl(?string $path): ?string
    {
        return filled($path) ? Storage::disk('public')->url($path) : null;
    }
};
?>

<x-slot:header><span class="sr-only">{{ $apartment->name }}</span></x-slot:header>

@php
    $sections = $this->sections;
    $files = $this->unassignedAttachments;
    $cover = $this->imageUrl($apartment->image);
    $canOpenHistory = auth()->user()?->isApproved() && !app(\App\Services\RolePreviewContext::class)->isActive();
    $canSeeStaff = $canOpenHistory && auth()->user()?->canViewAllStaffActivity();
    $relatedStaff = $canSeeStaff ? $this->relatedStaff : [];
@endphp

<x-ui.protected-content>
    <div data-tris-apartment-page
        x-data="{
            pageRoot: null,
            init() { this.pageRoot = this.$el; },
            jump(id) {
                const node = document.getElementById(id);
                const root = this.pageRoot;
                if (!node || !root || !root.contains(node)) return;
                const sheet = root.querySelector('dialog[data-apartment-contents]');
                if (sheet?.open) sheet.close();
                requestAnimationFrame(() => {
                    const main = root.closest('main');
                    if (main) {
                        main.scrollTo({top: Math.max(0, main.scrollTop + node.getBoundingClientRect().top - main.getBoundingClientRect().top - 16), behavior: 'smooth'});
                    } else {
                        node.scrollIntoView({behavior: 'smooth', block: 'start'});
                    }
                });
            }
        }"
        class="min-h-full bg-white px-5 pt-[42px] pb-10 text-[#2A1F1A]">
        <article class="mx-auto max-w-[640px] min-w-0" x-data="controlMediaGallery"
            data-media-group="apartment-{{ $apartment->id }}" data-media-title="{{ $apartment->name }}">
            @unless(app()->environment('mobiledev'))
                <a href="{{ route('page-apartments') }}" wire:navigate class="mb-4 inline-flex items-center gap-2 text-[14px] text-[#777777]"><x-heroicon-o-arrow-left class="size-4" /> Квартиры</a>
            @endunless

            <header class="mb-5">
                @if($apartment->district_label)
                    <p class="mb-1 text-[13px] font-medium text-[#777777]">{{ $apartment->district_label }}</p>
                @endif
                <h1 class="text-[36px] font-normal leading-[1.14] tracking-[-0.035em] break-words" style="font-family:Georgia,'Noto Serif',serif;font-style:italic">{{ $apartment->name }}</h1>
                @if($apartment->address)
                    <p class="mt-2 text-[15px] leading-[1.5] text-[#777777] break-words">{{ $apartment->address }}</p>
                @endif
                @if(auth()->user()?->isAdmin() && $apartment->information_status !== 'published')
                    <span class="mt-3 inline-flex rounded-full bg-[#F0F0F0] px-3 py-1 text-[12px] text-[#777777]">{{ $apartment->information_status === 'archived' ? 'Архив' : 'Черновик' }}</span>
                @endif
            </header>

            @if($cover)
                <button type="button" class="block w-full overflow-hidden rounded-[24px] bg-[#F5F5F5] text-left"
                    data-control-media data-kind="image" data-url="{{ $cover }}" data-caption="{{ $apartment->name }}"
                    @click="open($el)" aria-label="Открыть фотографию квартиры">
                    <img src="{{ $cover }}" alt="{{ $apartment->name }}" decoding="async" class="block max-h-[320px] w-full object-contain">
                </button>
            @endif

            @if($sections->isNotEmpty() || $files->isNotEmpty())
                <div class="mt-5 flex items-center gap-2 overflow-x-auto pb-2 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" aria-label="Разделы квартиры">
                    @foreach($sections as $section)
                        <button type="button" @click="jump('section-{{ $section->id }}')" class="tris-mobile-press shrink-0 rounded-full bg-[#F5F5F5] px-4 py-2.5 text-[14px] font-medium">{{ $section->title }}</button>
                    @endforeach
                    @if($files->isNotEmpty())
                        <button type="button" @click="jump('apartment-files')" class="tris-mobile-press shrink-0 rounded-full bg-[#F5F5F5] px-4 py-2.5 text-[14px] font-medium">Файлы</button>
                    @endif
                </div>
            @endif

            @if($canOpenHistory)
                <section id="apartment-activity" class="mt-6 scroll-mt-4">
                    <div class="mb-2 flex items-center justify-between gap-2">
                        <h2 class="text-[20px] font-semibold tracking-[-0.02em]">Работа с квартирой</h2>
                        <a href="{{ route('page-checks', ['apartmentId' => $apartment->id, 'completed' => '1']) }}" wire:navigate class="text-[13px] text-[#777777]">Вся история</a>
                    </div>
                    <div class="divide-y divide-[#E8E8E8]">
                        @foreach(['control' => 'Контроли', 'coaching' => 'Коучинги', 'anti' => 'Антикапля'] as $kind => $label)
                            <a href="{{ route('page-checks', ['apartmentId' => $apartment->id, 'type' => $kind, 'completed' => '1']) }}" wire:navigate class="tris-mobile-press flex min-h-14 items-center gap-3 py-3">
                                <x-controls.history-icon :type="$kind" />
                                <span class="min-w-0 flex-1 text-[15px] font-medium">{{ $label }}</span>
                                <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]" />
                            </a>
                        @endforeach
                    </div>
                    <a href="{{ route('antigoccia.index', ['apartment' => $apartment->id]) }}" wire:navigate class="tris-mobile-press mt-3 flex items-center gap-3 rounded-[22px] bg-[#F5F5F5] p-4">
                        <svg viewBox="0 0 24 24" fill="currentColor" class="size-[26px] shrink-0" aria-hidden="true"><path opacity=".3" d="M12 2C9 6 4 11 4 16a8 8 0 0 0 16 0c0-5-5-10-8-14Z"/><path d="M8 16a4 4 0 0 0 4 4 1 1 0 0 0 0-2 2 2 0 0 1-2-2 1 1 0 0 0-2 0Z"/></svg>
                        <span class="min-w-0 flex-1 text-[15px] font-semibold">Заполнить AntiGoccia</span>
                        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]" />
                    </a>
                </section>
            @endif

            @if($canSeeStaff)
                <section id="apartment-staff" class="mt-7 scroll-mt-4">
                    <h2 class="mb-3 text-[20px] font-semibold tracking-[-0.02em]">Сотрудники</h2>
                    @foreach(['access' => 'Действующий доступ', 'controls' => 'Клинеры в завершённых контролях'] as $key => $label)
                        <details class="border-b border-[#E8E8E8] py-3" @if($loop->first) open @endif>
                            <summary class="flex cursor-pointer list-none items-center gap-2 text-[14px] font-medium [&::-webkit-details-marker]:hidden">
                                <span class="min-w-0 flex-1">{{ $label }}</span>
                                <span class="text-[#777777] tabular-nums">{{ $relatedStaff[$key]->count() }}</span>
                                <x-heroicon-o-chevron-down class="size-4 text-[#777777]" />
                            </summary>
                            <div class="mt-2 divide-y divide-[#EEEEEE]">
                                @forelse($relatedStaff[$key] as $employee)
                                    <a href="{{ route('page-users.show', $employee) }}" wire:navigate class="tris-mobile-press flex items-center gap-3 py-2.5">
                                        <span class="grid size-9 shrink-0 place-items-center rounded-full bg-[#F5F5F5]"><x-mobile.profile-data-icon name="user" /></span>
                                        <span class="min-w-0 flex-1">
                                            <span class="block break-words text-[14px] font-medium">{{ $employee->name }}</span>
                                            <span class="block text-[12px] text-[#777777]">{{ \App\Services\StaffDirectory::roleLabel($employee->role) }}</span>
                                        </span>
                                        <x-heroicon-o-chevron-right class="size-4 text-[#777777]" />
                                    </a>
                                @empty
                                    <p class="py-2 text-[13px] text-[#777777]">Пока нет записей</p>
                                @endforelse
                            </div>
                        </details>
                    @endforeach
                </section>
            @endif

            <div class="mt-7">
                @forelse($sections as $section)
                    <section wire:key="apartment-section-{{ $section->id }}" id="section-{{ $section->id }}" class="scroll-mt-4 border-b border-[#E8E8E8] pb-6 mb-6 last:border-b-0">
                        <div class="flex items-start gap-2">
                            <h2 class="min-w-0 flex-1 text-[20px] font-semibold leading-[1.35] tracking-[-0.02em] break-words">{{ $section->title }}</h2>
                            @if(auth()->user()?->isAdmin() && !$section->is_visible)
                                <span class="shrink-0 rounded-full bg-[#F5F5F5] px-2 py-1 text-[11px] text-[#777777]">Скрыт</span>
                            @endif
                        </div>
                        @if(filled($section->content))
                            <div class="mt-3 whitespace-pre-line break-words text-[16px] leading-[26px]">{{ $section->content }}</div>
                        @endif
                        @if($section->attachments->isNotEmpty())
                            <div class="mt-4 space-y-3">
                                @foreach($section->attachments as $attachment)
                                    <x-apartments.information-attachment :apartment="$apartment" :attachment="$attachment" />
                                @endforeach
                            </div>
                        @endif
                    </section>
                @empty
                    @if($files->isEmpty())
                        <x-mobile.empty-state title="Информация пока не заполнена" description="Здесь появятся сведения и инструкции по этой квартире." />
                    @endif
                @endforelse

                @if($files->isNotEmpty())
                    <section id="apartment-files" class="scroll-mt-4">
                        <h2 class="mb-3 text-[20px] font-semibold leading-[1.35] tracking-[-0.02em]">Файлы</h2>
                        <div class="space-y-3">
                            @foreach($files as $attachment)
                                <x-apartments.information-attachment :apartment="$apartment" :attachment="$attachment" />
                            @endforeach
                        </div>
                    </section>
                @endif

                @if($apartment->information_updated_at)
                    <p class="mt-6 text-[12px] leading-5 text-[#777777]">Обновлено {{ $apartment->information_updated_at->format('d.m.Y') }}</p>
                @endif
            </div>

            <x-mobile.media-viewer label="Фотографии квартиры" :download="false" />
        </article>

        @if($sections->isNotEmpty() || $files->isNotEmpty())
            <x-mobile.bottom-sheet title="Содержание" ref="apartmentContents" :compact-typography="true" data-apartment-contents data-sheet-native-scroll>
                <div class="divide-y divide-[#EEEEEE]">
                    @foreach($sections as $section)
                        <button type="button" @click="jump('section-{{ $section->id }}')" class="flex min-h-12 w-full items-center gap-3 py-3 text-left text-[15px]">
                            <span class="w-6 shrink-0 tabular-nums text-[12px] text-[#858585]">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                            <span class="min-w-0 flex-1">{{ $section->title }}</span>
                            <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#858585]" />
                        </button>
                    @endforeach
                    @if($files->isNotEmpty())
                        <button type="button" @click="jump('apartment-files')" class="flex min-h-12 w-full items-center gap-3 py-3 text-left text-[15px]"><x-heroicon-o-paper-clip class="size-5 shrink-0" /><span class="flex-1">Файлы</span><x-heroicon-o-chevron-right class="size-4 text-[#858585]" /></button>
                    @endif
                </div>
            </x-mobile.bottom-sheet>
        @endif
    </div>
</x-ui.protected-content>
