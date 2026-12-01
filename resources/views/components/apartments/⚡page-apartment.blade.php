<?php

use App\Models\Apartment;
use App\Services\Apartments\ApartmentAccessService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\Attributes\Locked;

new class extends Component {
    public Apartment $apartment;

    #[Locked]
    public string $view = 'passport';

    #[Locked]
    public ?int $sectionId = null;

    public function mount(Apartment $apartment, ApartmentAccessService $access): void
    {
        abort_unless($access->canView(auth()->user(), $apartment), 403);

        $this->apartment = $apartment;
        $mode = request()->query('view', 'passport');
        $this->view = in_array($mode, ['passport', 'journal', 'files'], true) ? $mode : 'passport';
        if (request()->has('section')) {
            $id = request()->query('section');
            abort_unless(is_string($id) && ctype_digit($id), 404);
            $this->sectionId = (int) $id;
            $this->view = 'section';
            abort_unless($this->sections->contains('id', $this->sectionId), 404);
        }
        if ($this->view === 'journal') {
            abort_unless($this->canOpenHistory(), 403);
        }
    }

    protected function canOpenHistory(): bool
    {
        return auth()->user()?->isApproved()
            && in_array(auth()->user()->role, ['cleaner', 'supervisor', 'admin'], true)
            && !app(\App\Services\RolePreviewContext::class)->isActive();
    }

    public function getJournalProperty()
    {
        abort_unless($this->canOpenHistory() && app(ApartmentAccessService::class)->canView(auth()->user(), $this->apartment), 403);
        return app(\App\Services\UnifiedChecksHistory::class)->paginate(auth()->user(), [
            'apartmentId' => (string) $this->apartment->id, 'completed' => '1',
        ], 5, 'apartmentJournal', 1);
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
    $relatedStaff = $view === 'journal' && $canSeeStaff ? $this->relatedStaff : [];
    $selectedSection = $view === 'section' ? $sections->firstWhere('id', $sectionId) : null;
    $passportUrl = route('page-apartments.show', $apartment);
    $journalUrl = route('page-apartments.show', ['apartment' => $apartment, 'view' => 'journal']);
    $filesUrl = route('page-apartments.show', ['apartment' => $apartment, 'view' => 'files']);
    $sectionUrl = fn ($section) => route('page-apartments.show', ['apartment' => $apartment, 'section' => $section->id]);
    $groups = [
        'general' => 'Об объекте', 'access' => 'Доступ', 'keys' => 'Доступ', 'warnings' => 'Важно',
        'cleaning' => 'Уборка и оснащение', 'laundry' => 'Уборка и оснащение', 'supplies' => 'Уборка и оснащение',
        'appliances' => 'Оборудование и связь', 'wifi' => 'Оборудование и связь', 'contacts' => 'Контакты', 'custom' => 'Другие материалы',
    ];
    $grouped = $sections->groupBy(fn ($section) => $groups[$section->type] ?? 'Другие материалы');
@endphp

<x-ui.protected-content>
    <div data-tris-apartment-page class="min-h-full bg-white px-5 pt-[42px] pb-10 text-[#2A1F1A]">
        <article class="mx-auto max-w-[640px] min-w-0" x-data="controlMediaGallery"
            data-media-group="apartment-{{ $apartment->id }}" data-media-title="{{ $apartment->name }}">
            @unless(app()->environment('mobiledev'))
                <a href="{{ in_array($view, ['section','files'], true) ? $passportUrl : route('page-apartments') }}" wire:navigate class="mb-4 inline-flex items-center gap-2 text-[14px] text-[#777777]"><x-heroicon-o-arrow-left class="size-4" /> {{ in_array($view, ['section','files'], true) ? 'Квартира' : 'Квартиры' }}</a>
            @endunless

            @if(in_array($view, ['section','files'], true))
                @php
                    abort_if($view === 'section' && !$selectedSection, 404);
                @endphp
                <header class="mb-6">
                    <a href="{{ $passportUrl }}" wire:navigate class="text-[13px] text-[#777777]">{{ $apartment->name }}</a>
                    <h1 class="mt-2 text-[36px] font-normal leading-[1.14] tracking-[-0.035em] break-words" style="font-family:Georgia,'Noto Serif',serif;font-style:italic">{{ $selectedSection?->title ?? 'Файлы' }}</h1>
                    @if($selectedSection && !$selectedSection->is_visible)
                        <p class="mt-2 text-[12px] text-[#777777]">Скрытый раздел</p>
                    @endif
                </header>
                @if($selectedSection && filled($selectedSection->content))
                    <div class="whitespace-pre-line break-words text-[16px] leading-[26px]">{{ $selectedSection->content }}</div>
                @endif
                @php
                    $attachments = $selectedSection ? $selectedSection->attachments : $files;
                @endphp
                <div class="mt-5 space-y-4">
                    @foreach($attachments as $attachment)
                        <x-apartments.information-attachment :apartment="$apartment" :attachment="$attachment" />
                    @endforeach
                </div>
                @if($attachments->isEmpty() && !filled($selectedSection?->content))
                    <x-mobile.empty-state title="Пока нет материалов" />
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
                @if($canOpenHistory)
                    <nav class="mb-6 flex gap-[5px]" aria-label="Разделы квартиры">
                        @foreach(['passport' => ['Паспорт', $passportUrl], 'journal' => ['Журнал', $journalUrl]] as $key => [$label, $url])
                            <a href="{{ $url }}" wire:navigate @if($view === $key) aria-current="page" @endif @class(['tris-mobile-press inline-flex h-9 items-center rounded-full px-[14px] text-[14px] font-medium', 'bg-[#2A1F1A] text-white' => $view === $key, 'bg-[#EAEAEA] text-[#666666]' => $view !== $key])>{{ $label }}</a>
                        @endforeach
                    </nav>
                @endif

                @if($view === 'passport')
                    @if($cover)
                        <button type="button" class="block w-full overflow-hidden rounded-[24px] bg-[#F5F5F5] text-left"
                            data-control-media data-kind="image" data-url="{{ $cover }}" data-caption="{{ $apartment->name }}"
                            x-on:click="open($el)" aria-label="Открыть фотографию квартиры">
                            <img src="{{ $cover }}" alt="{{ $apartment->name }}" decoding="async" class="block max-h-[320px] w-full object-contain">
                        </button>
                    @endif
                    @foreach(['Важно','Об объекте','Доступ','Уборка и оснащение','Оборудование и связь','Контакты','Другие материалы'] as $group)
                        @if($grouped->has($group))
                            <section class="mt-6">
                                <h2 class="mb-2 text-[20px] font-semibold tracking-[-0.02em]">{{ $group }}</h2>
                                <div class="divide-y divide-[#E8E8E8]">
                                    @foreach($grouped[$group] as $section)
                                        @php
                                            $thumbnail = $section->attachments->first(fn ($a) => in_array($a->mime_type, ['image/jpeg','image/png','image/webp'], true));
                                        @endphp
                                        <a href="{{ $sectionUrl($section) }}" wire:navigate class="tris-mobile-press flex min-h-14 items-center gap-3 py-3" wire:key="passport-section-{{ $section->id }}">
                                            @if($thumbnail)
                                                <img src="{{ route('page-apartments.attachment', [$apartment, $thumbnail]) }}" alt="" loading="lazy" class="size-[52px] shrink-0 rounded-[12px] bg-[#F5F5F5] object-cover">
                                            @else
                                                <span class="shrink-0"><x-mobile.dock-icon name="{{ $section->type === 'warnings' ? 'approved' : 'book-3' }}" /></span>
                                            @endif
                                            <span class="min-w-0 flex-1">
                                                <span class="block break-words text-[15px] font-medium leading-5">{{ $section->title }}</span>
                                                @if(!$section->is_visible)
                                                    <span class="block text-[12px] text-[#777777]">Скрытый раздел</span>
                                                @elseif($section->attachments->isNotEmpty())
                                                    <span class="block text-[12px] text-[#777777]">Вложения: {{ $section->attachments->count() }}</span>
                                                @endif
                                            </span>
                                            <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]" />
                                        </a>
                                    @endforeach
                                </div>
                            </section>
                        @endif
                    @endforeach
                    @if($files->isNotEmpty())
                        <a href="{{ $filesUrl }}" wire:navigate class="mt-5 flex min-h-14 items-center gap-3 rounded-[22px] bg-[#F5F5F5] p-4">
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
                @else
                    @php
                        $journal = $this->journal;
                        $filters = ['apartmentId' => (string) $apartment->id, 'completed' => '1'];
                    @endphp
                    <section>
                        <div class="mb-3 flex items-center justify-between gap-2">
                            <h2 class="text-[20px] font-semibold tracking-[-0.02em]">Последние проверки</h2>
                            <a href="{{ route('page-checks', $filters) }}" wire:navigate class="text-[13px] text-[#777777]">Все · {{ $journal->total() }}</a>
                        </div>
                        <div class="space-y-2.5">
                            @forelse($journal as $record)
                                <x-controls.history-card :record="$record" :list-state="$filters" class="border border-[#E8E8E8]" wire:key="apartment-journal-{{ $record->history_type }}-{{ $record->id }}" />
                            @empty
                                <p class="rounded-[22px] bg-[#F5F5F5] p-4 text-[14px] text-[#777777]">Пока нет доступных завершённых проверок.</p>
                            @endforelse
                        </div>
                        <div class="mt-5 divide-y divide-[#E8E8E8]">
                            @foreach(['control' => 'Контроли', 'coaching' => 'Коучинги', 'anti' => 'Антикапля'] as $kind => $label)
                                <a href="{{ route('page-checks', $filters + ['type' => $kind]) }}" wire:navigate class="tris-mobile-press flex min-h-14 items-center gap-3 py-3">
                                    <x-controls.history-icon :type="$kind" /><span class="flex-1 text-[15px] font-medium">{{ $label }}</span><x-heroicon-o-chevron-right class="size-4 text-[#777777]" />
                                </a>
                            @endforeach
                        </div>
                        <a href="{{ route('antigoccia.index', ['apartment' => $apartment->id]) }}" wire:navigate class="tris-mobile-press mt-3 flex items-center gap-3 rounded-[22px] bg-[#F5F5F5] p-4">
                            <x-controls.history-icon type="anti" /><span class="flex-1 text-[15px] font-semibold">Заполнить AntiGoccia</span><x-heroicon-o-chevron-right class="size-4 text-[#777777]" />
                        </a>
                    </section>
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
                                        <span class="grid size-9 shrink-0 place-items-center rounded-full"><x-mobile.profile-data-icon name="user" /></span>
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
