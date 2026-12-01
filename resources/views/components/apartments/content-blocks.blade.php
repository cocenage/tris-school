@props(['apartment', 'section'])
@php
    $placed = [];
    $blocks = is_array($section->blocks) ? $section->blocks : [];
    $attachments = $section->attachments->keyBy('id');
@endphp
<div class="space-y-6">
    @if(filled($section->content))
        <div class="whitespace-pre-line break-words text-[16px] leading-[26px]">{{ $section->content }}</div>
    @endif
    @foreach($blocks as $block)
        @php
            $type = data_get($block, 'type');
            $data = data_get($block, 'data', []);
            $title = data_get($data, 'title', '');
            $items = (array) data_get($data, 'items', []);
        @endphp
        @if(in_array($type, ['text','facts','inventory','steps','checklist','warning','gallery'], true))
            <section class="min-w-0" data-apartment-block="{{ $type }}">
                @if($type !== 'warning' && filled($title))
                    <h2 class="mb-3 break-words text-[20px] font-semibold leading-[1.35] tracking-[-0.02em]">{{ $title }}</h2>
                @endif
                @switch($type)
                    @case('text')
                        <div class="whitespace-pre-line break-words text-[16px] leading-[26px]">{{ data_get($data, 'content') }}</div>
                        @break
                    @case('facts')
                        <dl class="divide-y divide-[#E4E4E4] rounded-[20px] bg-[#F5F5F5] px-4">
                            @foreach($items as $item)
                                <div class="grid grid-cols-2 items-baseline gap-3 py-3 text-[14px] leading-5">
                                    <dt class="min-w-0 break-words text-[#777777]">{{ data_get($item, 'label') }}</dt>
                                    <dd class="min-w-0 break-words text-right font-medium">{{ data_get($item, 'value') }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        @break
                    @case('inventory')
                        <table class="w-full table-fixed border-collapse text-[14px] leading-5">
                            <thead class="border-b border-[#DADADA] text-left text-[12px] text-[#777777]">
                                <tr><th scope="col" class="py-2 font-medium">Предмет</th><th scope="col" class="w-[30%] py-2 text-right font-medium">Количество</th></tr>
                            </thead>
                            <tbody class="divide-y divide-[#E8E8E8]">
                                @foreach($items as $item)
                                    <tr>
                                        <td class="break-words py-3 pr-3 align-top">{{ data_get($item, 'name') }}@if(filled(data_get($item, 'note')))<span class="mt-1 block text-[12px] text-[#777777]">{{ data_get($item, 'note') }}</span>@endif</td>
                                        <td class="break-words py-3 text-right align-top font-medium">{{ data_get($item, 'quantity') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        @break
                    @case('steps')
                        <ol class="space-y-4">
                            @foreach($items as $item)
                                <li class="flex items-start gap-3">
                                    <span class="grid size-8 shrink-0 place-items-center rounded-full bg-[#F0F0F0] text-[14px] font-semibold tabular-nums">{{ $loop->iteration }}</span>
                                    <div class="min-w-0 flex-1">
                                        <p class="break-words text-[16px] font-semibold leading-6">{{ data_get($item, 'title') }}</p>
                                        @if(filled(data_get($item, 'text')))<p class="mt-1 whitespace-pre-line break-words text-[15px] leading-6">{{ data_get($item, 'text') }}</p>@endif
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                        @break
                    @case('checklist')
                        <div x-data class="divide-y divide-[#E8E8E8] rounded-[20px] bg-[#F5F5F5] px-4">
                            @foreach($items as $item)
                                <label class="flex min-h-12 cursor-pointer items-start gap-3 py-3 text-[15px] leading-6">
                                    <input type="checkbox" class="mt-1 size-4 shrink-0 rounded border-[#AAAAAA] text-[#2A1F1A] focus:ring-[#2A1F1A]">
                                    <span class="min-w-0 break-words">{{ data_get($item, 'text') }}</span>
                                </label>
                            @endforeach
                        </div>
                        @break
                    @case('warning')
                        <div class="flex items-start gap-3 rounded-[20px] bg-[#F5F5F5] p-4">
                            <x-apartments.section-icon type="warnings" class="mt-0.5 size-6 shrink-0" />
                            <div class="min-w-0 flex-1">
                                @if(filled($title))<h2 class="mb-1 break-words text-[16px] font-semibold">{{ $title }}</h2>@endif
                                <p class="whitespace-pre-line break-words text-[15px] leading-6">{{ data_get($data, 'content') }}</p>
                            </div>
                        </div>
                        @break
                    @case('gallery')
                        <div class="space-y-3">
                            @foreach((array) data_get($data, 'attachment_ids', []) as $id)
                                @php
                                    $attachment = is_scalar($id) ? $attachments->get($id) : null;
                                @endphp
                                @if($attachment && !isset($placed[$attachment->id]))
                                    @php
                                        $placed[$attachment->id] = true;
                                    @endphp
                                    <x-apartments.information-attachment :apartment="$apartment" :attachment="$attachment" />
                                @endif
                            @endforeach
                        </div>
                        @break
                @endswitch
            </section>
        @endif
    @endforeach
    @foreach($attachments as $attachment)
        @if(!isset($placed[$attachment->id]))
            <x-apartments.information-attachment :apartment="$apartment" :attachment="$attachment" />
        @endif
    @endforeach
    @if($blocks === [] && $attachments->isEmpty() && !filled($section->content))
        <x-mobile.empty-state title="Пока нет материалов" />
    @endif
</div>
