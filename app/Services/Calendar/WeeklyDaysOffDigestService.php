<?php

namespace App\Services\Calendar;

use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class WeeklyDaysOffDigestService
{
    private const ROLES = ['supervisor', 'admin', 'cleaner'];

    public function __construct(private EmployeeWorkCalendarService $calendar) {}

    public function build(CarbonInterface|string|null $date = null): array
    {
        $weekStart = ($date === null
            ? CarbonImmutable::now('Europe/Rome')
            : CarbonImmutable::parse($date, 'Europe/Rome')->setTimezone('Europe/Rome'))
            ->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->addDays(6);

        $staff = User::query()
            ->activeStaff()
            ->whereIn('role', self::ROLES)
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $calendar = $this->calendar->forEmployees($staff, $weekStart, $weekEnd);
        $days = [];

        for ($date = $weekStart; $date->lte($weekEnd); $date = $date->addDay()) {
            $cleanerAbsences = [];
            $roleAbsences = [];
            $unknownCount = 0;
            $cleanerUnknownCount = 0;
            $scheduledPeopleCount = 0;

            foreach ($staff as $employee) {
                $projected = $calendar->get($employee->id, collect())->get($date->toDateString());
                $state = $projected['state'] ?? 'unknown_schedule';

                if ($state === 'not_employed') {
                    continue;
                }

                $scheduledPeopleCount++;

                if (! ($projected['schedule_known'] ?? false)) {
                    $unknownCount++;

                    if ($employee->role === 'cleaner') {
                        $cleanerUnknownCount++;
                    }
                }

                if (! in_array($state, ['regular_day_off', 'approved_absence'], true)) {
                    continue;
                }

                $absenceKind = $this->absenceKind($projected);

                if ($employee->role === 'cleaner') {
                    $cleanerAbsences[] = [
                        'name' => $employee->name,
                        'residence_zone' => $employee->residence_zone,
                    ];

                    continue;
                }

                $roleAbsences[] = [
                    'role' => $employee->role,
                    'name' => $employee->name,
                    'kind' => $absenceKind,
                ];
            }

            $days[] = [
                'date' => $date,
                'staff_total' => $staff->count(),
                'scheduled_people_count' => $scheduledPeopleCount,
                'cleaner_total' => $staff->where('role', 'cleaner')->count(),
                'cleaner_unknown_count' => $cleanerUnknownCount,
                'unknown_count' => $unknownCount,
                'cleaner_absences' => $cleanerAbsences,
                'role_absences' => $roleAbsences,
            ];
        }

        return [
            'week_start' => $weekStart,
            'week_end' => $weekEnd,
            'days' => $days,
            'rosters' => $staff->groupBy('role')->map(fn (Collection $people) => $people->values())->all(),
        ];
    }

    public function render(array $digest): string
    {
        $lines = [
            '📅 TRIS — График выходных на неделю',
            '',
            '━━━━━━━━━━━━━━',
            '',
        ];

        foreach ($digest['days'] as $day) {
            /** @var CarbonImmutable $date */
            $date = $day['date'];
            $cleanerAbsences = collect($day['cleaner_absences']);
            $roleAbsences = collect($day['role_absences']);
            $absenceCount = $cleanerAbsences->count() + $roleAbsences->count();
            $allWorking = $day['scheduled_people_count'] > 0
                && $day['unknown_count'] === 0
                && $absenceCount === 0;
            $dayName = $date->locale('ru')->translatedFormat('l');
            $dayName = mb_strtoupper($dayName);
            $icon = $allWorking ? '🟢 ' : ($day['unknown_count'] > 0 ? '🟡 ' : '');

            $lines[] = $icon.$dayName.' · '.$date->format('d.m.Y');

            if ($day['staff_total'] === 0) {
                $lines[] = 'ℹ️ Нет активных сотрудников для сводки.';
            } elseif ($day['scheduled_people_count'] === 0) {
                $lines[] = 'ℹ️ На эту дату нет сотрудников по графику.';
            } elseif ($allWorking) {
                $lines[] = '✅ Все работают.';
            } else {
                if ($day['cleaner_total'] > 0 && $cleanerAbsences->isEmpty() && $day['cleaner_unknown_count'] === 0) {
                    $lines[] = '✅ Все клинеры работают.';
                }

                if ($cleanerAbsences->isNotEmpty()) {
                    $lines[] = '🧹 Выходные клинеров:';

                    foreach ($cleanerAbsences as $index => $employee) {
                        $number = ($index + 1).'️⃣';
                        $zone = $employee['residence_zone'] === null ? '—' : (string) $employee['residence_zone'];
                        $lines[] = $number.' '.$zone.' · '.e($employee['name']);
                    }
                }

                foreach ($roleAbsences as $absence) {
                    [$emoji, $label] = $this->absenceLabel($absence['kind']);
                    $role = $absence['role'] === 'supervisor' ? 'SPV' : 'Администратор';
                    $lines[] = $emoji.' '.$role.': '.e($absence['name']).' — '.$label;
                }

                if ($day['unknown_count'] > 0) {
                    $lines[] = 'ℹ️ Графики не подтверждены у '.$day['unknown_count'].' сотрудников.';
                }
            }

            $lines[] = '';
        }

        $lines[] = '━━━━━━━━━━━━━━';
        $lines[] = '';
        $lines[] = '👥 СОСТАВ КОМАНДЫ';
        $lines[] = '';

        $this->appendRoster($lines, $digest['rosters']['supervisor'] ?? collect(), '👔 Супервайзеры');
        $lines[] = '📞 Дежурные';
        $lines[] = 'Источник назначений дежурств не подключён.';
        $lines[] = '';
        $this->appendRoster($lines, $digest['rosters']['admin'] ?? collect(), '🛡 Администраторы');
        $this->appendRoster($lines, $digest['rosters']['cleaner'] ?? collect(), '🧹 Клинеры');
        $lines[] = '━━━━━━━━━━━━━━';

        return trim(implode("\n", $lines));
    }

    private function appendRoster(array &$lines, Collection $people, string $title): void
    {
        $people = $people->sort(fn (User $left, User $right) => strcasecmp($left->name, $right->name))->values();
        $lines[] = $title.' · '.$people->count();

        if ($people->isEmpty()) {
            $lines[] = '— нет активных сотрудников.';
        } else {
            foreach ($people as $index => $employee) {
                $lines[] = ($index + 1).'. '.e($employee->name);
            }
        }

        $lines[] = '';
    }

    private function absenceKind(array $projected): string
    {
        if (($projected['state'] ?? null) === 'regular_day_off') {
            return 'day_off';
        }

        foreach ($projected['sources'] ?? [] as $source) {
            if (($source['superseded'] ?? false) || ($source['status'] ?? null) !== 'approved') {
                continue;
            }

            if (($source['type'] ?? null) === 'vacation') {
                return 'vacation';
            }

            if (($source['type'] ?? null) === 'day_off') {
                return 'day_off';
            }
        }

        foreach ($projected['sources'] ?? [] as $source) {
            if (($source['type'] ?? null) !== 'manual_adjustment' || ($source['superseded'] ?? false)) {
                continue;
            }

            if (($source['category'] ?? null) === 'vacation') {
                return 'vacation';
            }

            if (($source['category'] ?? null) === 'unpaid_leave') {
                return 'unpaid_leave';
            }
        }

        return 'day_off';
    }

    private function absenceLabel(string $kind): array
    {
        return match ($kind) {
            'vacation' => ['🌴', 'отпуск'],
            'unpaid_leave' => ['💤', 'отгул'],
            default => ['💤', 'выходной'],
        };
    }
}
