<?php

use App\Models\ControlResponse;
use App\Services\Controls\ControlResultHighlights;
use Tests\TestCase;

uses(TestCase::class);

it('shows all findings, written answers and accessible media once, omitting plain correct answers', function () {
    $question = fn (string $title, array $extra = []) => array_merge([
        'question' => $title,
        'answer_type' => 'both',
        'answer_options_scored' => [
            ['value' => 'yes', 'label' => 'Да', 'points' => 1],
            ['value' => 'no', 'label' => 'Нет', 'points' => 0],
        ],
    ], $extra);

    $schema = [
        ['title' => 'Кухня', 'items' => [
            $question('Обычный ответ'),
            $question('Положительный с текстом'),
            $question('Положительный с фото'),
            $question('Ошибка с фото и текстом'),
            $question('Текстовый вопрос', ['answer_type' => 'text']),
            $question('Обычный отрицательный'),
        ]],
        ['title' => 'Ванная', 'items' => [
            $question('Критическая ошибка', ['is_critical' => true]),
        ]],
    ];

    $responses = [
        [
            ['selected' => 'yes'],
            ['selected' => 'yes', 'custom' => "Важная деталь\nВторая строка"],
            ['selected' => 'yes'],
            ['selected' => 'no', 'custom' => 'Описание ошибки', 'corrective' => ['action' => 'Исправить']],
            ['custom' => 'Свободный текст'],
            ['selected' => 'no'],
        ],
        [['selected' => 'no']],
    ];

    $media = [
        ['room_index' => 0, 'question_index' => 2, 'media' => [['mime' => 'image/jpeg'], ['mime' => 'video/mp4']]],
        ['room_index' => 0, 'question_index' => 3, 'media' => [['mime' => 'image/jpeg', 'comment' => 'Подпись фото']]],
    ];
    $errors = ControlResponse::analyzeAnswers($schema, $responses)['errors'];
    $rooms = ControlResultHighlights::rooms($schema, $responses, $errors, $media);
    $entries = $rooms->flatten(1)->keyBy('key');

    expect($rooms->first()->first()['key'])->toBe('1-0')
        ->and($entries)->toHaveCount(6)
        ->and($entries->has('0-0'))->toBeFalse()
        ->and($entries['0-1']['custom'])->toBe("Важная деталь\nВторая строка")
        ->and($entries['0-1']['finding'])->toBeNull()
        ->and($entries['0-2']['media']['media'])->toHaveCount(2)
        ->and($entries['0-3']['media']['media'][0]['comment'])->toBe('Подпись фото')
        ->and($entries['0-3']['custom'])->toBe('Описание ошибки')
        ->and($entries['0-3']['action'])->toBe('Исправить')
        ->and($entries['0-4']['custom'])->toBe('Свободный текст')
        ->and($entries['0-5']['finding'])->not->toBeNull();
});
