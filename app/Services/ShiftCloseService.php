<?php

namespace App\Services;

use App\Models\ShiftCloseReport;
use App\Models\ShiftDuty;
use App\Models\User;
use App\Services\Tasks\DailyTaskSettings;
use App\Services\Telegram\ScheduledControlTypes;
use App\Services\Telegram\DailyFormTelegram;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class ShiftCloseService
{
    public const QUESTIONS = [
        'extra' => ['EXTRA TIME', ['none' => 'Не было', 'added' => 'Добавлены', 'issue' => 'Не все внесены']],
        'linen' => ['Данные по постельному белью', ['done' => 'Проверены и внесены', 'issue' => 'Есть замечания']],
        'both' => ['Данные по обеим квартирам', ['none' => 'Не требовалось', 'done' => 'Внесены', 'issue' => 'Есть замечания']],
        'cleaning' => ['Уборки закрыты', ['done' => 'Да', 'issue' => 'Не все']],
        'exit_video' => ['Видео выхода загружены', ['done' => 'Да', 'issue' => 'Не все']],
        'trash_video' => ['Видео выброса мусора загружены', ['done' => 'Да', 'issue' => 'Не все']],
        'schedule' => ['График на завтра', ['done' => 'Подтверждён', 'issue' => 'Не подтверждён']],
        'dossier' => ['Досье клинеров для коучингов', ['done' => 'Заполнены', 'issue' => 'Есть замечания']],
        'thanks' => ['Благодарности клинерам', ['none' => 'Не требовались', 'done' => 'Отправлены', 'issue' => 'Не отправлены']],
        'problems' => ['Проблемы за день', ['none' => 'Не было', 'issue' => 'Были проблемы']],
        'paper' => ['Покупка туалетной бумаги', ['none' => 'Покупок не было', 'done' => 'Были покупки']],
    ];

    public static function workDate(CarbonImmutable $now): string
    {
        $local = $now->setTimezone('Europe/Rome');

        return ($local->hour < (int) config('shift-close.day_boundary_hour', 4) ? $local->subDay() : $local)->toDateString();
    }

    public static function assigned(User $user): bool
    {
        return \App\Services\Tasks\DailyTaskSettings::assigned(\App\Services\Tasks\DailyTaskSettings::CLOSE, $user);
    }

    public static function eligible(User $user, string $date, CarbonImmutable $now): bool
    {
        $workDate = self::workDate($now);
        $previous = CarbonImmutable::parse($workDate, 'Europe/Rome')->subDay()->toDateString();

        return self::assigned($user) && in_array($date, [$workDate, $previous], true);
    }

    public static function visible(User $user, string $date, CarbonImmutable $now, bool $isToday): bool
    {
        if (! self::eligible($user, $date, $now)) {
            return false;
        }
        $local = $now->setTimezone('Europe/Rome');
        $start = \App\Services\Tasks\DailyTaskSettings::get(\App\Services\Tasks\DailyTaskSettings::CLOSE)['start_time'];

        return ! $isToday || $date < $local->toDateString()
            || ! is_string($start) || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $start)
            || $local->format('H:i') >= $start;
    }

    public static function report(User $user, string $date): ?ShiftCloseReport
    {
        return ShiftCloseReport::query()->where('user_id', $user->id)->whereDate('date', $date)->first();
    }

    public static function districts(User $user, string $date): array
    {
        if (! Schema::hasTable('shift_duties')) {
            return [];
        }

        return ShiftDuty::query()->where('user_id', $user->id)->whereDate('date', $date)
            ->pluck('district_key')->unique()->map(fn ($key) => ScheduledControlTypes::DISTRICTS[$key] ?? $key)->values()->all();
    }

    /** Snapshot the report's selected employees, not the form's executors. */
    public static function coveredPeople(): ?array
    {
        if (DailyTaskSettings::subjectIds(DailyTaskSettings::CLOSE) === null) {
            return null;
        }

        return DailyTaskSettings::subjects(DailyTaskSettings::CLOSE)->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $user): array => ['id' => (int) $user->id, 'name' => $user->name])->all();
    }

    public static function noteVisible(string $key, ?string $status): bool
    {
        return $status === 'issue'
            || ($key === 'extra' && $status === 'added')
            || (in_array($key, ['both', 'thanks', 'paper'], true) && $status === 'done')
            || ($key === 'problems' && $status === 'none');
    }

    public static function noteRequired(string $key, ?string $status): bool
    {
        return $status === 'issue' || ($key === 'extra' && $status === 'added') || ($key === 'paper' && $status === 'done');
    }

    public static function notePlaceholder(string $key): string
    {
        return match ($key) {
            'extra' => 'Квартира, клинер, минуты или сумма в евро…',
            'linen', 'both' => 'Квартиры, замечания по белью…',
            'thanks' => 'Кого поблагодарили или почему не отправили…',
            'problems' => 'Что произошло за день…',
            'paper' => 'Квартира, количество, сумма…',
            default => 'Что осталось сделать или проверить…',
        };
    }

    public static function normalized(array $answers, array $notes): array
    {
        $cleanAnswers = [];
        $cleanNotes = [];
        foreach (self::QUESTIONS as $key => [, $options]) {
            $answer = $answers[$key] ?? null;
            if (is_string($answer) && isset($options[$answer])) {
                $cleanAnswers[$key] = $answer;
            }
            if (is_string($notes[$key] ?? null)) {
                $cleanNotes[$key] = trim(mb_substr($notes[$key], 0, 2000));
            }
        }
        if (is_string($notes['solutions'] ?? null)) {
            $cleanNotes['solutions'] = trim(mb_substr($notes['solutions'], 0, 2000));
        }

        return [$cleanAnswers, $cleanNotes];
    }

    public static function validated(array $answers, array $notes): array
    {
        [$answers, $notes] = self::normalized($answers, $notes);
        $errors = [];
        foreach (self::QUESTIONS as $key => [$label]) {
            $status = $answers[$key] ?? null;
            if ($status === null) {
                $errors['answers.'.$key] = 'Выберите ответ: '.$label.'.';
            } elseif (self::noteRequired($key, $status) && ! filled($notes[$key] ?? null)) {
                $errors['notes.'.$key] = 'Укажите подробности: '.$label.'.';
            }
            if (! self::noteVisible($key, $status)) {
                unset($notes[$key]);
            }
        }
        if (($answers['problems'] ?? null) === 'issue') {
            if (! filled($notes['solutions'] ?? null)) {
                $errors['notes.solutions'] = 'Укажите решение или напишите, что решение пока не найдено.';
            }
        } else {
            unset($notes['solutions']);
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$answers, $notes];
    }

    public function save(User $actor, string $date, array $answers, array $notes, bool $submit): ShiftCloseReport
    {
        abort_unless($actor->isApproved() && self::eligible($actor, $date, CarbonImmutable::now('Europe/Rome')), 403);
        app(RolePreviewContext::class)->assertWritable();
        abort_unless(Schema::hasTable('shift_close_reports'), 503);
        [$answers, $notes] = $submit ? self::validated($answers, $notes) : self::normalized($answers, $notes);

        return DB::transaction(function () use ($actor, $date, $answers, $notes, $submit): ShiftCloseReport {
            $initial = ['districts' => self::districts($actor, $date), 'answers' => [], 'notes' => []];
            if (Schema::hasColumn('shift_close_reports', 'covered_people')) {
                $initial['covered_people'] = self::coveredPeople();
            }
            $report = ShiftCloseReport::query()->firstOrCreate(
                ['user_id' => $actor->id, 'date' => $date],
                $initial,
            );
            $report = ShiftCloseReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();
            if ($report->submitted_at !== null) {
                return $report;
            }
            $report->fill(['answers' => $answers, 'notes' => $notes]);
            if ($submit) {
                $report->submitted_at = now();
            }
            $report->save();

            if ($submit) {
                DB::afterCommit(function () use ($report, $actor): void {
                    try {
                        if (! DailyFormTelegram::configured('shift_close')) {
                            return;
                        }
                        $covered = $report->covered_people;
                        if (is_array($covered) && $covered !== []) {
                            $users = User::query()->whereIn('id', array_column($covered, 'id'))->get()->keyBy('id');
                            $covered = array_map(fn (array $person): array => [
                                'name' => DailyFormTelegram::person($person['name'], $users->get($person['id'])?->telegram_username),
                            ], $covered);
                        }
                        $text = self::formatTelegram($report->date, DailyFormTelegram::person($actor->name, $actor->telegram_username),
                            $report->districts ?? [], $report->answers, $report->notes, $covered);
                        app(DailyFormTelegram::class)->send('shift_close', 'ShiftCloseReport', (int) $report->id, 'Итоги дня', $text);
                    } catch (\Throwable $exception) {
                        report($exception);
                        \Illuminate\Support\Facades\Log::warning('Day report saved, but Telegram delivery is not confirmed.', ['report_id' => $report->id]);
                    }
                });
            }

            return $report;
        });
    }

    public static function formatTelegram(string $date, string $name, array $districts, array $answers, array $notes, ?array $coveredPeople = null): string
    {
        $lines = [CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru')->translatedFormat('d.m.y l'), '', $name];
        if ($districts !== []) {
            $lines[] = implode(', ', $districts);
        }
        if ($coveredPeople !== null) {
            $lines[] = 'Сотрудники: '.implode(', ', array_column($coveredPeople, 'name'));
        }
        $groups = [
            '1. ' => 'extra', '2. ' => 'linen', '2.1. ' => 'both', '3. ' => 'cleaning',
            '   • ' => 'exit_video', '   ◦ ' => 'trash_video', '4. ' => 'schedule',
            '5. ' => 'dossier', '6. ' => 'thanks', '7. ' => 'problems', '9. ' => 'paper',
        ];
        foreach ($groups as $prefix => $key) {
            [$label, $options] = self::QUESTIONS[$key];
            $status = $answers[$key] ?? '';
            $lines[] = $prefix.$label.': '.($options[$status] ?? 'Не заполнено');
            if (self::noteVisible($key, $status) && filled($notes[$key] ?? null)) {
                $lines[] = $notes[$key];
            }
            if ($key === 'problems') {
                $lines[] = '8. Предлагаемые решения: '.(($status === 'issue' && filled($notes['solutions'] ?? null)) ? $notes['solutions'] : 'Не требуются');
            }
        }

        return implode("\n", $lines);
    }
}
