@props(['title'])
<div {{ $attributes->class(['tris-floating-header']) }}>
    <div class="tris-floating-header-surface" aria-hidden="true">
        <span>{{ $title }}</span>
        {{ $slot }}
    </div>
</div>
