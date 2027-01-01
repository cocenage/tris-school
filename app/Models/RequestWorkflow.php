<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RequestWorkflow extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['due_at' => 'datetime', 'overdue_at' => 'datetime', 'reminded_at' => 'datetime'];

    public function events()
    {
        return $this->hasMany(RequestWorkflowEvent::class, 'workflow_id')->orderBy('id');
    }

    public function responsible()
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    public function employee()
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function nextActorId(): ?int
    {
        return match ($this->stage) {
            'closed' => null,
            'waiting_employee' => (int) $this->employee_id,
            default => $this->responsible_id ? (int) $this->responsible_id : null,
        };
    }

    public function plannerTitle(int $viewerId): string
    {
        $action = match ($this->kind) {
            'inventory' => ['Рассмотреть заявку на инвентарь', 'Уточнить заявку на инвентарь', 'Ждём уточнения по инвентарю'],
            'salary' => ['Ответить на вопрос о зарплате', 'Уточнить вопрос о зарплате', 'Ждём уточнения по зарплате'],
            'day_off' => ['Рассмотреть заявку на выходной', 'Уточнить заявку на выходной', 'Ждём уточнения по выходному'],
            'vacation' => ['Рассмотреть заявку на отпуск', 'Уточнить заявку на отпуск', 'Ждём уточнения по отпуску'],
            'schedule' => ['Ответить на вопрос о графике', 'Уточнить вопрос о графике', 'Ждём уточнения по графику'],
            'feedback' => ['Ответить на обращение', 'Уточнить обращение', 'Обращение ждёт уточнения'],
            default => ['Рассмотреть заявку', 'Уточнить заявку', 'Ждём уточнения по заявке'],
        };

        if ($this->stage !== 'waiting_employee') {
            return $action[0];
        }

        return (int) $this->employee_id === $viewerId ? $action[1] : $action[2];
    }

    public function stageLabel(): string
    {
        return match ($this->stage) {
            'new' => 'Новая',
            'working' => 'В работе',
            'waiting_employee' => 'Ожидается уточнение',
            'waiting_admin' => 'Получен ответ',
            'closed' => 'Рассмотрена',
            default => 'На рассмотрении',
        };
    }
}
