<?php

namespace App\Services\Telegram;

use Carbon\CarbonImmutable;

class TelegramWeeklyOperationalReportFormatter
{
    public function __construct(private readonly TelegramRichMessageBuilder $messages) {}

    public function richMessage(array $summary): array
    {
        return ['markdown' => $this->render($summary, false)];
    }

    public function fallbackHtml(array $summary): string
    {
        return '<pre>'.e($this->render($summary, true)).'</pre>';
    }

    private function render(array $summary, bool $plain): string
    {
        $period = $summary['period'];
        $start = CarbonImmutable::parse($period['start'], 'Europe/Rome')->format('d.m.Y');
        $end = CarbonImmutable::parse($period['end'], 'Europe/Rome')->format('d.m.Y');
        $lines = [
            '# 🧹 TRIS — Недельная управленческая сводка',
            $start.'–'.$end.' · Europe/Rome', '',
            '## Общие результаты',
        ];
        if (! $summary['has_data']) {
            $lines[] = 'За выбранную неделю доступных данных нет. Пустые данные не интерпретируются как нулевой результат.';
        } else {
            $totals = $summary['totals'];
            $lines[] = '- Отправлено контролей: '.$totals['sent_controls'];
            $lines[] = '- Получен ответ: '.$totals['completed_controls'];
            $lines[] = '- Проблемы: выявлено '.$totals['problems_found'].' · устранено '.$totals['problems_resolved'].' · открыто '.$totals['problems_open'];
            $lines[] = '- Контрольные точки без ответа: '.$totals['no_response_checkpoints'];
        }

        $lines[] = '';
        $lines[] = '## Сравнение с предыдущей полной неделей';
        $comparison = $summary['comparison'];
        if (isset($comparison['unavailable'])) {
            $lines[] = $comparison['unavailable'];
        } else {
            $lines[] = $comparison['period']['start'].'–'.$comparison['period']['end'];
            foreach ($comparison['delta'] as $key => $current) {
                $delta = $current - $comparison['previous'][$key];
                $lines[] = '- '.$this->metricLabel($key).': '.$current.' ('.sprintf('%+d', $delta).' к прошлой неделе)';
            }
        }

        $lines[] = '';
        $lines[] = '## Районы';
        foreach ($summary['districts'] as $district) {
            $lines[] = '**'.$district['name'].'**';
            if (! $district['has_data']) {
                $lines[] = '- Нет данных';

                continue;
            }
            $lines[] = '- Проблемы: '.$district['problems'].' · повторялись: '.$district['repeats'].' · контрольные точки без ответа: '.$district['unanswered_checkpoints'];
            if ($district['problematic_stages'] !== []) {
                $stages = collect($district['problematic_stages'])->map(fn (int $count, string $stage): string => $stage.' ('.$count.')')->implode(', ');
                $lines[] = '- Проблемные этапы: '.$stages;
            }
            foreach ($district['longest_delays'] as $delay) {
                $lines[] = '- Задержка: '.$this->minutes((int) $delay['elapsed_minutes']).' · '.($delay['status'] === 'open' ? 'открыта' : 'устранена');
            }
            foreach ($district['unresolved'] as $issue) {
                $lines[] = '- Открытый вопрос: '.$this->escape($issue['reason'] ?: 'причина не указана', $plain).' · обнаружен '.$this->dateTime($issue['discovered_at']);
            }
        }

        $lines[] = '';
        $lines[] = '## Детали проблем';
        if (! $summary['has_data'] || $summary['issues'] === []) {
            $lines[] = $summary['has_data'] ? 'Проблемы по имеющимся ответам не выявлены.' : 'Нет данных для детализации.';
        } else {
            foreach ($summary['issues'] as $issue) {
                $lines[] = '';
                $lines[] = '**'.$issue['district'].($issue['apartment'] ? ' · '.$this->escape($issue['apartment'], $plain) : '').'**';
                $lines[] = '- Причина: '.$this->escape($issue['reason'] ?: 'не указана в ответе', $plain);
                $lines[] = '- Обнаружена: '.$this->dateTime($issue['discovered_at']).' · устранена: '.($issue['resolved_at'] ? $this->dateTime($issue['resolved_at']) : 'остаётся открытой');
                foreach ($issue['timeline'] as $event) {
                    $label = ($event['is_repeat_check'] ?? false) ? 'повторная проверка' : 'проверка';
                    $lines[] = '  - '.$label.' · '.$this->status($event['status'] ?? '').' · '.$this->dateTime($event['responded_at'] ?? null).$this->link($event['source_url'] ?? null);
                }
            }
        }

        $lines[] = '';
        $lines[] = '## Руководителю';
        $open = collect($summary['issues'])->whereNull('resolved_at')->count();
        $repeat = collect($summary['issues'])->filter(fn (array $issue): bool => $issue['repeat_count'] > 0)->count();
        if (! $summary['has_data']) {
            $lines[] = 'Нужен источник данных за этот период, прежде чем делать выводы.';
        } else {
            $lines[] = '- Требуют внимания: '.$open.' открытых проблем и '.$summary['totals']['no_response_checkpoints'].' контрольных точек без ответа.';
            $lines[] = '- Количество проблем с повторными проверками: '.$repeat.'.';
            $lines[] = '- На следующую неделю переходят: '.$open.' открытых проблем.';
        }

        return implode("\n", $lines);
    }

    private function escape(string $value, bool $plain): string
    {
        return $plain ? $value : $this->messages->escapeRichText($value);
    }

    private function link(?string $url): string
    {
        return $url !== null && preg_match('~^https://t\.me/c/[0-9]+/[0-9]+$~', $url) ? ' · [источник ↗]('.$url.')' : '';
    }

    private function dateTime(?string $value): string
    {
        return $value === null ? 'время не указано' : CarbonImmutable::parse($value)->setTimezone('Europe/Rome')->format('d.m H:i');
    }

    private function status(string $status): string
    {
        return match ($status) {
            'problem' => 'проблема', 'partial' => 'частично', 'confirmed' => 'подтверждено', default => 'ответ неясен',
        };
    }

    private function minutes(int $minutes): string
    {
        return intdiv($minutes, 60).' ч '.($minutes % 60).' мин';
    }

    private function metricLabel(string $key): string
    {
        return match ($key) {
            'sent_controls' => 'Отправлено контролей', 'completed_controls' => 'Получен ответ',
            'problems_found' => 'Выявлено проблем', 'problems_resolved' => 'Устранено проблем',
            'problems_open' => 'Открыто проблем', 'no_response_checkpoints' => 'Точек без ответа', default => $key,
        };
    }
}
