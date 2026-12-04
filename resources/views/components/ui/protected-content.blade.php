@props(['message' => 'Контент скрыт', 'description' => ''])

@php
    $trisCaptureUser = auth()->user();
    $trisAdminContent = ($trisCaptureUser?->isAdmin() && $trisCaptureUser->isApproved())
        || app(\App\Services\RolePreviewContext::class)->interactiveRole() !== null;
@endphp

@if($trisAdminContent)
    <div class="relative">
        <div class="protected-content-area">{{ $slot }}</div>
    </div>
@else
{{-- Native Android capture protection is applied by the activity. Browser
     selection/copy restrictions are scoped to this content and never obscure it. --}}
<div class="relative" data-tris-protected-content
    x-data="{
        editable(target) { return !!target?.closest?.('input,textarea,[contenteditable=true]'); },
        block(event) { if (!this.editable(event.target)) event.preventDefault(); },
        keys(event) {
            if (this.editable(event.target)) return;
            if ((event.ctrlKey || event.metaKey) && ['c','x','a','s','p'].includes(event.key.toLowerCase())) event.preventDefault();
        }
    }"
    @copy="block($event)" @cut="block($event)" @contextmenu="block($event)"
    @selectstart="block($event)" @dragstart="block($event)" @keydown="keys($event)">
    <style>
        [data-tris-protected-content] .protected-content-area, [data-tris-protected-content] .protected-content-area * {
            user-select: none !important;
            -webkit-user-select: none !important;
            -webkit-touch-callout: none !important;
        }
        [data-tris-protected-content] .protected-content-area :is(input,textarea,[contenteditable=true]) {
            user-select: text !important;
            -webkit-user-select: text !important;
        }
        [data-tris-protected-content] .protected-content-area img, [data-tris-protected-content] .protected-content-area video {
            pointer-events: none !important;
            -webkit-user-drag: none !important;
        }
        @media print {
            body:has([data-tris-protected-content]) * { visibility: hidden !important; }
            body:has([data-tris-protected-content])::before {
                content: "Печать этой страницы недоступна";
                visibility: visible;
                display: block;
                padding: 40px;
                text-align: center;
            }
        }
    </style>
    <div class="protected-content-area">{{ $slot }}</div>
</div>

@endif
