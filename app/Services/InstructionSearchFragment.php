<?php

namespace App\Services;

use App\Models\Instruction;
use Illuminate\Support\Str;

final class InstructionSearchFragment
{
    /** Extract only text actually rendered in the article reader, not media paths. */
    public static function texts(array $block): array
    {
        $data = $block['data'] ?? [];
        $type = $block['type'] ?? '';
        if (!is_array($data)) return [];
        $values = match ($type) {
            'hero' => [$data['title'] ?? '', $data['description'] ?? ''],
            'text', 'warning' => [$data['title'] ?? '', $data['content'] ?? ''],
            'steps' => [$data['title'] ?? '', ...self::items($data, ['title','text'])],
            'checklist', 'tips' => [$data['title'] ?? '', ...self::items($data, ['text'])],
            'faq' => [$data['title'] ?? '', ...self::items($data, ['question','answer'])],
            'image' => filled($data['image'] ?? null) ? [$data['caption'] ?? ''] : [],
            'video' => [$data['title'] ?? ''],
            'links' => [$data['title'] ?? '', ...self::items($data, ['label'])],
            default => [],
        };
        return array_values(array_filter(array_map(fn ($value) => self::plain($value), $values)));
    }

    private static function items(array $data, array $keys): array
    {
        $values = [];
        foreach (($data['items'] ?? []) as $item) {
            if (!is_array($item)) continue;
            foreach ($keys as $key) $values[] = $item[$key] ?? '';
        }
        return $values;
    }

    private static function plain(mixed $value): string
    {
        if (!is_string($value)) return '';
        $value = preg_replace('/<\/(?:p|li|h[1-6]|div|tr)>|<br\s*\/?>/iu', ' ', $value) ?? $value;
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }

    public static function find(Instruction $instruction, string $query, bool $fuzzy = false): ?array
    {
        $needle = AcademySearch::normalize($query);
        if ($needle === '') return null;
        $matches = $fuzzy ? SearchLanguage::fuzzy(...) : AcademySearch::matches(...);
        foreach (($instruction->blocks ?? []) as $index => $block) {
            if (!is_array($block)) continue;
            foreach (self::texts($block) as $text) {
                if (!$matches($needle, $text)) continue;
                $position = mb_strpos(AcademySearch::normalize($text), $needle);
                if ($position === false) {
                    foreach (preg_split('/\s+/u', $needle, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                        $position = mb_strpos(AcademySearch::normalize($text), $word);
                        if ($position !== false) break;
                    }
                }
                $start = max(0, ($position === false ? 0 : $position) - 48);
                $length = 180;
                $excerpt = ($start ? '…' : '').mb_substr($text, $start, $length);
                if ($start + $length < mb_strlen($text)) $excerpt .= '…';
                return [
                    'anchor' => 'section-'.$index,
                    'section' => Str::limit(self::plain($block['data']['title'] ?? ''), 80),
                    'description' => $excerpt,
                    'find' => $needle,
                ];
            }
        }
        return null;
    }
}
