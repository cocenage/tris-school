@props(['message' => 'Контент скрыт', 'description' => ''])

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
        .protected-content-area, .protected-content-area * {
            user-select: none !important;
            -webkit-user-select: none !important;
            -webkit-touch-callout: none !important;
        }
        .protected-content-area :is(input,textarea,[contenteditable=true]) {
            user-select: text !important;
            -webkit-user-select: text !important;
        }
        .protected-content-area img, .protected-content-area video {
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
