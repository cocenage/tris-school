<?php

namespace App\Services\Controls;

use App\Models\ControlResponse;
use Illuminate\Support\Collection;

class ControlResultHighlights
{
    public static function rooms(array $schema, array $responses, array $errors, array $mediaItems): Collection
    {
        $findings = collect($errors)->keyBy(fn (array $error) => $error['room_index'].'-'.$error['question_index']);
        $media = collect($mediaItems)->keyBy(fn (array $item) => $item['room_index'].'-'.$item['question_index']);
        $entries = collect();

        foreach ($schema as $roomIndex => $room) {
            if (! is_array($room)) {
                continue;
            }

            foreach ((array) ($room['items'] ?? []) as $questionIndex => $question) {
                if (! is_array($question)) {
                    continue;
                }

                $key = $roomIndex.'-'.$questionIndex;
                $answer = data_get($responses, "{$roomIndex}.{$questionIndex}", []);
                $answer = is_array($answer) ? $answer : [];
                $finding = $findings->get($key);
                $item = $media->get($key);
                $custom = trim((string) ($answer['custom'] ?? ''));
                $corrective = is_array($answer['corrective'] ?? null) ? $answer['corrective'] : [];
                $action = trim((string) ($corrective['action'] ?? ''));

                if (! $finding && ! $item && $custom === '' && $action === ''
                    && empty($corrective['repeats']) && empty($corrective['recheck'])) {
                    continue;
                }

                $selected = trim((string) ($answer['selected'] ?? ''));
                $entries->push([
                    'key' => $key,
                    'room_index' => $roomIndex,
                    'room_title' => $room['title'] ?? 'Комната',
                    'question' => $question['question'] ?? 'Вопрос',
                    'answer' => ControlResponse::resolveAnswerText($question, $selected, ''),
                    'custom' => $custom,
                    'finding' => $finding,
                    'media' => $item,
                    'corrective' => $corrective,
                    'action' => $action,
                ]);
            }
        }

        // Critical findings first; preserve schema order within equal priorities.
        return $entries->sortByDesc(fn (array $entry) => ! empty($entry['finding']['is_critical']) ? 2 : ($entry['finding'] ? 1 : 0))
            ->groupBy('room_index')->values();
    }
}
