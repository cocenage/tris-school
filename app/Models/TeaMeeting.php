<?php

namespace App\Models;

use App\Services\EmployeeDossier;
use App\Services\RolePreviewContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class TeaMeeting extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['answers' => 'array', 'submitted_at' => 'datetime'];

    public function cleaner()
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function supervisor()
    {
        return $this->belongsTo(User::class, 'host_id');
    }

    public static function manager(User $user): bool
    {
        return $user->isApproved() && in_array($user->role, ['admin', 'supervisor'], true)
            && app(RolePreviewContext::class)->displayRole() === null;
    }

    public static function allowed(User $user, User $person, string $date): bool
    {
        return EmployeeDossier::canView($user, $person) && ($user->isAdmin() ||
            ! DB::table('private_staff_periods')->where('employee_id', $person->id)
                ->where('starts', '<=', $date)->where(fn ($q) => $q->whereNull('ends')->orWhere('ends', '>=', $date))->exists());
    }

    public static function tasks(User $actor, string $day, $now): array
    {
        $items = [];
        $rows = self::with(['cleaner', 'supervisor'])->whereNotNull('time')
            ->where('held_on', $day)->where(fn ($q) => $q->where('employee_id', $actor->id)->orWhere('host_id', $actor->id))->get();
        foreach ($rows as $row) {
            $guest = $actor->is($row->cleaner);
            if (! $guest && ! self::allowed($actor, $row->cleaner, $day)) {
                continue;
            }
            $done = $row->submitted_at ?? ($guest ? $row->guest_done_at : null);
            $start = $row->start();
            $name = $guest ? $row->supervisor->name : $row->cleaner->name;
            $items[] = [
                'id' => 'tea-'.$row->id, 'kind' => 'tea', 'title' => 'Чаепитие · '.$name,
                'type_label' => 'Чаепитие', 'subtitle' => $name, 'starts_at' => $start->toIso8601String(),
                'time' => $row->time, 'sort_at' => $start->timestamp, 'done' => (bool) $done,
                'marked_at' => $done?->toIso8601String(), 'editable' => $guest && ! $done && $now->gte($start),
                'url' => $guest ? null : route('tea.show', $row, false),
                'completion_url' => $guest && ! $done ? route('tea.done', $row, false) : null,
                'detail_sheet' => $guest, 'description' => $row->description, 'map_url' => $row->map_url,
                'subtasks' => [], 'partners' => [], 'overdue' => false, 'archived' => false,
            ];
        }

        return $items;
    }

    public function start()
    {
        return CarbonImmutable::parse($this->held_on.' '.$this->time, 'Europe/Rome');
    }

    public function authorizeReader(User $user): void
    {
        abort_unless(self::allowed($user, $this->cleaner, $this->held_on)
            && ($this->submitted_at || $user->is($this->supervisor)), 403);
    }

    public function canEditSubmitted(User $user): bool
    {
        return (bool) ($this->submitted_at && $this->created_at && $this->host_id === $user->id
            && self::manager($user) && now()->lt($this->created_at->copy()->addDay()));
    }
}
