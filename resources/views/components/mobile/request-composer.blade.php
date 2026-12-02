@props(['title'])
<header class="mb-6">
    <x-mobile.page-header :title="$title" />
</header>
<div class="rounded-[24px] bg-white px-4 pb-4">
    {{ $slot }}
</div>
