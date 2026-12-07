@props(['employee' => null, 'publicMember' => null, 'status' => 'unknown', 'role' => '', 'preview' => false, 'dossier' => false, 'editAvatar' => false])
@php
    $tabs = ['Качество', 'Развитие', 'Данные'];
    if ($dossier) $tabs[] = 'Досье';
    $tabCount = count($tabs);
    if ($publicMember !== null) {
        $roleLabel = 'Супервайзер';
        $location = '';
        $tenure = $publicMember['tenure'] ?? null;
        $name = $publicMember['name'];
        $avatarEmployee = (object) ['name' => $name, 'avatar_url' => $publicMember['avatar']];
    } else {
        $roleLabel = \App\Services\StaffDirectory::roleLabel(($role ?? '') ?: $employee->role);
        $city = $preview ? '' : \App\Services\StaffDirectory::city($employee);
        $district = $preview ? '' : \App\Services\StaffDirectory::district($employee);
        $location = implode(' · ', array_filter([$city, $district]));
        $today = \Carbon\CarbonImmutable::now('Europe/Rome')->startOfDay();
        $started = $preview ? null : $employee->work_started_at;
        $tenure = $started && $started->toDateString() <= $today->toDateString()
            ? $started->toImmutable()->locale('ru')->diffForHumans($today, ['syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE, 'parts' => 1, 'short' => true])
            : null;
        $name = $employee->name ?: 'Сотрудник';
        $avatarEmployee = $employee;
    }
@endphp
<section class="overflow-hidden rounded-[24px] bg-white pt-5">
    <div class="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-start gap-2 px-4">
        <div class="pt-2 text-[14px] font-medium leading-5 break-words">
            {{ $roleLabel }}
            @if($location !== '')<div class="text-[12px] font-normal text-[#777777]">{{ $location }}</div>@endif
        </div>
        @if($editAvatar && !$preview && $publicMember === null)
            <button type="button" class="tris-mobile-press relative" aria-label="Изменить фото профиля" x-on:click="$wire.openProfileEdit()">
                <x-mobile.user-avatar :employee="$avatarEmployee" :status="$status" :show-status="true" size="lg" />
            </button>
        @else
            <x-mobile.user-avatar :employee="$avatarEmployee" :status="$status" :show-status="$publicMember === null" size="lg" />
        @endif
        <div class="pt-2 text-right">
            @if($tenure)
                <div class="text-[16px] font-semibold leading-5">{{ $tenure }}</div>
                <div class="text-[12px] text-[#777777]">В команде</div>
            @endif
        </div>
    </div>
    <div class="px-4 pb-5 pt-3 text-center">
        <h2 class="break-words text-[24px] font-semibold leading-tight tracking-[-0.035em]">{{ $name }}</h2>
        @if($publicMember !== null && filled($publicMember['specialization']))<p class="mt-1.5 break-words text-[14px] leading-5 text-[#777777]">{{ $publicMember['specialization'] }}</p>@endif
        @if($publicMember === null && !$preview && filled($employee->tris_id))<p class="mt-1.5 text-[12px] text-[#777777]">TRIS ID · {{ $employee->tris_id }}</p>@endif
    </div>
    @if($publicMember === null)
    <div class="relative mx-4 grid {{ $dossier ? 'grid-cols-4' : 'grid-cols-3' }} border-t border-[#EEEEEE]" role="tablist" aria-label="Разделы профиля">
        @foreach($tabs as $index => $label)
            <button type="button" role="tab" id="profile-tab-{{ $index }}" aria-controls="profile-panel-{{ $index }}"
                x-bind:aria-selected="profileTab === {{ $index }}" x-bind:tabindex="profileTab === {{ $index }} ? 0 : -1"
                x-on:click="profileTab = {{ $index }}"
                x-on:keydown.right.prevent="profileTab = (profileTab + 1) % {{ $tabCount }}; $nextTick(() => document.getElementById('profile-tab-' + profileTab)?.focus())"
                x-on:keydown.left.prevent="profileTab = (profileTab + {{ $tabCount - 1 }}) % {{ $tabCount }}; $nextTick(() => document.getElementById('profile-tab-' + profileTab)?.focus())"
                class="min-h-[52px] px-1 pb-1 text-[14px] transition-colors duration-200"
                x-bind:class="profileTab === {{ $index }} ? 'font-semibold text-[#2A1F1A]' : 'font-normal text-[#888888]'">{{ $label }}</button>
        @endforeach
        <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 bottom-0 flex">
            <div class="flex {{ $dossier ? 'w-1/4' : 'w-1/3' }} justify-center transition-transform duration-300 ease-out motion-reduce:transition-none" x-bind:style="'transform:translateX(' + (profileTab * 100) + '%)'">
                <span class="h-[3px] w-[60%] rounded-full bg-[#2A1F1A]"></span>
            </div>
        </div>
    </div>
    @endif
</section>
