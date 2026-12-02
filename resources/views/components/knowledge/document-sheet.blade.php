@props(['instruction', 'mode' => 'card'])
@php
    $plain = fn ($value) => trim(html_entity_decode(strip_tags(is_string($value) ? $value : ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $image = fn ($value) => is_array($value) ? collect($value)->first() : $value;
    $cover = $image($instruction->cover_image);
    $lead = $plain($instruction->short_description);
@endphp
<div data-tris-doc="{{ $instruction->id }}" data-tris-doc-mode="{{ $mode }}"
    class="tris-document-sheet relative aspect-[3/4] w-full overflow-hidden bg-white text-left text-[#2A1F1A]">
    <div class="tris-document-content" aria-hidden="true">
        <div class="tris-document-title">{{ $instruction->title }}</div>
        @if ($lead !== '')
            <div class="tris-document-lead">{{ \Illuminate\Support\Str::limit($lead, 320) }}</div>
        @endif
        @if (is_string($cover) && $cover !== '')
            <img class="tris-document-image" src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($cover) }}" alt="" loading="lazy">
        @endif
        @foreach (array_slice($instruction->blocks ?? [], 0, 4) as $block)
            @php
                $data = $block['data'] ?? [];
                $type = $block['type'] ?? '';
                $heading = $plain($data['title'] ?? '');
                $body = $plain($data['content'] ?? $data['description'] ?? '');
                if (!$body && !empty($data['items']) && is_array($data['items'])) {
                    $body = collect($data['items'])->map(fn ($item) => $plain($item['text'] ?? $item['title'] ?? $item['question'] ?? $item['label'] ?? ''))->filter()->implode(' · ');
                }
                $photo = $type === 'image' ? $image($data['image'] ?? null) : null;
            @endphp
            @if ($heading !== '')<div class="tris-document-heading">{{ $heading }}</div>@endif
            @if ($body !== '')<div class="tris-document-paragraph">{{ \Illuminate\Support\Str::limit($body, 380) }}</div>@endif
            @if (is_string($photo) && $photo !== '')
                <img class="tris-document-image" src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($photo) }}" alt="" loading="lazy">
            @endif
        @endforeach
    </div>
    <div class="tris-document-fade" aria-hidden="true"></div>
</div>
