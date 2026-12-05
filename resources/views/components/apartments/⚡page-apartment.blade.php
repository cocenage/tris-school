<?php

use App\Models\Apartment;
use App\Services\Apartments\ApartmentAccessService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

new class extends Component {
    public Apartment $apartment;

    #[Locked]
    public string $view = 'passport';

    #[Locked]
    public ?int $sectionId = null;

    #[Url(as: 'q')]
    public string $query = '';

    public function mount(Apartment $apartment, ApartmentAccessService $access): void
    {
        abort_unless($access->canView(auth()->user(), $apartment), 403);

        $this->apartment = $apartment;
        $mode = request()->query('view', 'passport');
        // Old journal links now lead to the staff page for managers.
        $this->view = in_array($mode, ['staff', 'files'], true) ? $mode : 'passport';
        if ($mode === 'journal' && $this->canOpenHistory() && auth()->user()?->canViewAllStaffActivity()) {
            $this->view = 'staff';
        }
        if (request()->has('section')) {
            $id = request()->query('section');
            abort_unless(is_string($id) && ctype_digit($id), 404);
            $this->sectionId = (int) $id;
            $this->view = 'section';
            abort_unless($this->sections->contains('id', $this->sectionId), 404);
        }
        if ($this->view === 'staff') {
            abort_unless($this->canOpenHistory() && auth()->user()?->canViewAllStaffActivity(), 403);
        }
    }

    protected function canOpenHistory(): bool
    {
        return auth()->user()?->isApproved()
            && in_array(auth()->user()->role, ['cleaner', 'supervisor', 'admin'], true)
            && !app(\App\Services\RolePreviewContext::class)->isActive();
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
    $canOpenHistory = auth()->user()?->isApproved() && in_array(auth()->user()->role, ['cleaner', 'supervisor', 'admin'], true) && !app(\App\Services\RolePreviewContext::class)->isActive();
    $canSeeStaff = $canOpenHistory && auth()->user()?->canViewAllStaffActivity();
    $relatedStaff = $view === 'staff' && $canSeeStaff ? $this->relatedStaff : [];
    $selectedSection = $view === 'section' ? $sections->firstWhere('id', $sectionId) : null;
    $queryText = \Illuminate\Support\Str::limit(trim($query), 160, '');
    $queryParams = $queryText !== '' ? ['q' => $queryText] : [];
    $passportUrl = route('page-apartments.show', ['apartment' => $apartment] + $queryParams);
    $needle = \Illuminate\Support\Str::lower(str_replace('ё', 'е', \Illuminate\Support\Str::lower($queryText)));
    $matchingSections = $queryText === '' ? collect() : $sections->filter(function ($section) use ($needle) {
        $parts = [$section->title, $section->content, json_encode($section->blocks ?? [], JSON_UNESCAPED_UNICODE), $section->attachments->pluck('caption')->implode(' '), $section->attachments->pluck('original_name')->implode(' ')];
        return str_contains(str_replace('ё', 'е', \Illuminate\Support\Str::lower(implode(' ', $parts))), $needle);
    });
    $staffUrl = route('page-apartments.show', ['apartment' => $apartment, 'view' => 'staff']);
    $filesUrl = route('page-apartments.show', ['apartment' => $apartment, 'view' => 'files']);
    $sectionUrl = fn ($section) => route('page-apartments.show', ['apartment' => $apartment, 'section' => $section->id] + $queryParams);
    $pinned = $sections->filter(fn ($section) => $section->is_pinned);
    $regular = $sections->reject(fn ($section) => $section->is_pinned);
    $important = $regular->where('type', 'warnings');
    $rooms = $regular->where('type', 'room');
    $facts = $regular->where('type', 'general')->filter(fn ($section) => $section->is_visible)
        ->flatMap(fn ($section) => collect($section->blocks ?? [])->where('type', 'facts')->flatMap(fn ($block) => (array) data_get($block, 'data.items', [])))
        ->filter(fn ($item) => filled(data_get($item, 'label')) && filled(data_get($item, 'value')))->values();
    $materials = $regular->reject(fn ($section) => in_array($section->type, ['warnings','room'], true));
    $blockLabels = ['text' => 'Текст', 'facts' => 'Характеристики', 'inventory' => 'Комплектация', 'steps' => 'Инструкция', 'checklist' => 'Чек-лист', 'warning' => 'Важное', 'gallery' => 'Фотографии и файлы'];
@endphp

<x-ui.protected-content>
    <div data-tris-apartment-page class="min-h-full bg-white px-5 pt-[42px] pb-10 text-[#2A1F1A]">
        <article class="mx-auto max-w-[640px] min-w-0" x-data="controlMediaGallery"
            data-media-group="apartment-{{ $apartment->id }}" data-media-title="{{ $apartment->name }}">
            @unless(app()->environment('mobiledev'))
                <a href="{{ in_array($view, ['section','files','staff'], true) ? $passportUrl : route('page-apartments') }}" wire:navigate class="mb-4 inline-flex items-center gap-2 text-[14px] text-[#777777]"><x-heroicon-o-arrow-left class="size-4" /> {{ in_array($view, ['section','files','staff'], true) ? 'Квартира' : 'Квартиры' }}</a>
            @endunless

            @if(in_array($view, ['section','files'], true))
                @php
                    abort_if($view === 'section' && !$selectedSection, 404);
                @endphp
                <header class="mb-6">
                    <a href="{{ $passportUrl }}" wire:navigate data-tris-restore-scroll class="text-[13px] text-[#777777]">{{ $apartment->name }}</a>
                    <h1 class="mt-2 text-[36px] font-normal leading-[1.14] tracking-[-0.035em] break-words" style="font-family:Georgia,'Noto Serif',serif;font-style:italic">{{ $selectedSection?->title ?? 'Файлы' }}</h1>
                    @if($selectedSection && !$selectedSection->is_visible)
                        <p class="mt-2 text-[12px] text-[#777777]">Скрытый раздел</p>
                    @endif
                </header>
                @if($selectedSection)
                    <x-apartments.content-blocks :apartment="$apartment" :section="$selectedSection" />
                @else
                    <div class="space-y-4">
                        @forelse($files as $attachment)
                            <x-apartments.information-attachment :apartment="$apartment" :attachment="$attachment" />
                        @empty
                            <x-mobile.empty-state title="Пока нет материалов" />
                        @endforelse
                    </div>
                @endif
            @else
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
                @if($view === 'passport')
                    <div class="tris-apartment-search">
                        <x-mobile.search-bar model="query" wire:model.live.debounce.250ms="query" placeholder="Поиск по квартире" maxlength="160" />
                    </div>
                    @if($queryText !== '')
                        <div class="mt-5 divide-y divide-[#E8E8E8]" aria-live="polite">
                            @forelse($matchingSections as $section)
                                <a href="{{ $sectionUrl($section) }}" wire:navigate wire:key="apartment-search-{{ $section->id }}" class="tris-mobile-press flex min-h-14 items-center gap-3 py-3">
                                    <x-apartments.section-icon :type="$section->type" class="size-7" />
                                    <span class="min-w-0 flex-1 break-words text-[15px] font-medium">{{ $section->title }}</span>
                                    <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]" />
                                </a>
                            @empty
                                <x-mobile.empty-state title="Ничего не найдено" description="Попробуйте другой запрос." />
                            @endforelse
                        </div>
                    @else
                    @if($cover)
                        <button type="button" class="mt-5 block aspect-[16/10] w-full overflow-hidden rounded-[24px] bg-[#F5F5F5] text-left"
                            data-control-media data-kind="image" data-url="{{ $cover }}" data-caption="{{ $apartment->name }}"
                            x-on:click="open($el)" aria-label="Открыть фотографию квартиры">
                            <img src="{{ $cover }}" alt="{{ $apartment->name }}" decoding="async" class="block h-full w-full object-contain">
                        </button>
                    @endif
                    @if($canOpenHistory)
                        <div class="mt-5 divide-y divide-[#E8E8E8] rounded-[24px] bg-[#F5F5F5] px-4">
                            <a href="{{ route('page-checks', ['apartmentId' => (string) $apartment->id, 'fromApartment' => (string) $apartment->id]) }}" wire:navigate class="tris-mobile-press flex min-h-14 items-center gap-3 py-3">
                                <x-controls.history-icon type="control" />
                                <span class="min-w-0 flex-1 text-[15px] font-medium">Контроли</span>
                                <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]" />
                            </a>
                            @if($canSeeStaff)
                                <a href="{{ $staffUrl }}" wire:navigate class="tris-mobile-press flex min-h-14 items-center gap-3 py-3">
                                    <x-mobile.profile-data-icon name="team" />
                                    <span class="min-w-0 flex-1 text-[15px] font-medium">Сотрудники</span>
                                    <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]" />
                                </a>
                            @endif
                            <a href="{{ route('antigoccia.index', ['apartment' => $apartment->id, 'fromApartment' => $apartment->id]) }}" wire:navigate class="tris-mobile-press flex min-h-14 items-center gap-3 py-3">
                                <x-controls.history-icon type="anti" />
                                <span class="min-w-0 flex-1 text-[15px] font-medium">Заполнить AntiGoccia</span>
                                <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]" />
                            </a>
                        </div>
                    @endif
                    @if($pinned->isNotEmpty())
                        <section class="mt-6" data-apartment-pinned aria-label="Закреплённые разделы">
                            <h2 class="mb-3 text-[20px] font-semibold tracking-[-0.02em]">Быстрый доступ</h2>
                            <div class="grid grid-cols-2 min-[380px]:grid-cols-3 gap-2">
                                @foreach($pinned as $section)
                                    <a href="{{ $sectionUrl($section) }}" wire:navigate wire:key="pinned-{{ $section->id }}" class="tris-mobile-press relative flex min-h-[92px] min-w-0 flex-col items-center justify-center gap-2 rounded-[24px] bg-[#F5F5F5] p-3 text-center">
                                        <x-apartments.section-icon :type="$section->type" class="size-8" />
                                        <span class="w-full min-w-0 [overflow-wrap:anywhere] text-[13px] font-medium leading-[18px]">{{ $section->title }}</span>
                                        @if(!$section->is_visible)
                                            <span class="text-[11px] text-[#777777]">Скрыт</span>
                                        @endif
                                    </a>
                                @endforeach
                            </div>
                        </section>
                    @endif
                    @if($important->isNotEmpty())
                        <section class="mt-7">
                            <h2 class="mb-3 text-[20px] font-semibold tracking-[-0.02em]">Обратите внимание</h2>
                            <div class="space-y-2">
                                @foreach($important as $section)
                                    <a href="{{ $sectionUrl($section) }}" wire:navigate wire:key="important-{{ $section->id }}" class="tris-mobile-press flex items-start gap-3 rounded-[24px] bg-[#F5F5F5] p-4">
                                        <x-apartments.section-icon type="warnings" class="mt-0.5 size-6 shrink-0" />
                                        <span class="min-w-0 flex-1">
                                            <span class="block break-words text-[15px] font-semibold">{{ $section->title }}</span>
                                            @php
                                                $warningPreview = filled($section->content) ? $section->content : data_get(collect($section->blocks ?? [])->firstWhere('type', 'warning'), 'data.content');
                                            @endphp
                                            @if(filled($warningPreview))<span class="mt-1 block whitespace-pre-line break-words text-[14px] leading-[21px]">{{ \Illuminate\Support\Str::limit($warningPreview, 220) }}</span>@endif
                                            @if(!$section->is_visible)<span class="mt-1 block text-[12px] text-[#777777]">Скрытый раздел</span>@endif
                                        </span>
                                        <x-heroicon-o-chevron-right class="mt-1 size-4 shrink-0 text-[#777777]" />
                                    </a>
                                @endforeach
                            </div>
                        </section>
                    @endif

                    @if($facts->isNotEmpty())
                        <section class="mt-7">
                            <h2 class="mb-3 text-[20px] font-semibold tracking-[-0.02em]">Паспорт</h2>
                            <dl class="divide-y divide-[#E4E4E4] rounded-[24px] bg-[#F5F5F5] px-4">
                                @foreach($facts as $item)
                                    <div class="grid grid-cols-2 items-baseline gap-3 py-3 text-[14px] leading-5">
                                        <dt class="min-w-0 break-words text-[#777777]">{{ data_get($item, 'label') }}</dt>
                                        <dd class="min-w-0 break-words text-right font-medium">{{ data_get($item, 'value') }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </section>
                    @endif
                    @if($rooms->isNotEmpty())
                        <section class="mt-7">
                            <h2 class="mb-3 text-[20px] font-semibold tracking-[-0.02em]">Помещения</h2>
                            <div class="grid grid-cols-2 gap-3">
                                @foreach($rooms as $section)
                                    <x-apartments.section-card :apartment="$apartment" :section="$section" :href="$sectionUrl($section)" wire:key="room-{{ $section->id }}" />
                                @endforeach
                            </div>
                        </section>
                    @endif

                    @if($materials->isNotEmpty())
                        <section class="mt-7">
                            <h2 class="mb-3 text-[20px] font-semibold tracking-[-0.02em]">Документы и инструкции</h2>
                            <div class="divide-y divide-[#E8E8E8]">
                                @foreach($materials as $section)
                                    @php
                                        $labels = collect($section->blocks ?? [])->pluck('type')->unique()->map(fn ($type) => $blockLabels[$type] ?? null)->filter();
                                        $description = $labels->isNotEmpty() ? $labels->take(2)->implode(' · ') : ($section->attachments->isNotEmpty() ? 'Фото и файлы' : 'Инструкция');
                                    @endphp
                                    <a href="{{ $sectionUrl($section) }}" wire:navigate wire:key="material-{{ $section->id }}" class="tris-mobile-press flex min-h-14 items-center gap-3 py-3">
                                        <x-apartments.section-icon :type="$section->type" class="size-7" />
                                        <span class="min-w-0 flex-1">
                                            <span class="block break-words text-[15px] font-medium leading-5">{{ $section->title }}</span>
                                            <span class="mt-0.5 block text-[12px] leading-4 text-[#777777]">{{ $section->is_visible ? $description : 'Скрытый раздел' }}</span>
                                        </span>
                                        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]" />
                                    </a>
                                @endforeach
                            </div>
                        </section>
                    @endif
                    @if($files->isNotEmpty())
                        <a href="{{ $filesUrl }}" wire:navigate class="mt-5 flex min-h-14 items-center gap-3 rounded-[24px] bg-[#F5F5F5] p-4">
                            <x-mobile.dock-icon name="book-3" />
                            <span class="flex-1 text-[15px] font-medium">Файлы</span><span class="text-[13px] text-[#777777]">{{ $files->count() }}</span><x-heroicon-o-chevron-right class="size-4 text-[#777777]" />
                        </a>
                    @endif
                    @if($sections->isEmpty() && $files->isEmpty())
                        <x-mobile.empty-state title="Информация пока не заполнена" description="Здесь появятся сведения и инструкции по этой квартире." />
                    @endif
                    @if($apartment->information_updated_at)
                        <p class="mt-6 text-[12px] leading-5 text-[#777777]">Обновлено {{ $apartment->information_updated_at->format('d.m.Y') }}</p>
                    @endif
                    @endif
                @elseif($view === 'staff')
                    @php
                        abort_unless($canSeeStaff, 403);
                    @endphp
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
                                    <a href="{{ ($employee->id === auth()->id() ? route('page-profile', ['fromApartment' => $apartment->id]) : route('page-users.show', ['employee' => $employee, 'fromApartment' => $apartment->id])) }}" wire:navigate class="tris-mobile-press flex items-center gap-3 py-2.5">
                                        <span class="grid size-10 shrink-0 place-items-center overflow-hidden rounded-full bg-[#F0F0F0]">
                                            @if($employee->avatar_url)
                                                <img src="{{ $employee->avatar_url }}" alt="" loading="lazy" decoding="async" class="size-full object-cover" />
                                            @else
                                                <x-mobile.profile-data-icon name="user" />
                                            @endif
                                        </span>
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

                @endif
            @endif
            <x-mobile.media-viewer label="Фотографии квартиры" :download="false" />
        </article>
    </div>
</x-ui.protected-content>
