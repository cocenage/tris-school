<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

abstract class StaffTextQuestion extends Model
{
    protected const DECISION_MODEL = SalaryQuestionDecision::class;

    public const DECISION_STATUSES = ['in_progress', 'approved', 'rejected'];

    public const STATUS_LABELS = [
        'pending' => 'Ожидает решения',
        'in_progress' => 'В работе',
        'approved' => 'Одобрено',
        'rejected' => 'Отказано',
        'reviewed' => 'Рассмотрено',
        'closed' => 'Закрыто',
    ];

    protected $fillable = [
        'user_id',
        'type',
        'comment',
        'attachments',
        'status',
        'admin_comment',
        'reviewed_at',
        'reviewed_by',
    ];

    protected $casts = [
        'attachments' => 'array',
        'reviewed_at' => 'datetime',
        'answered_at' => 'datetime',
        'answer_seen_at' => 'datetime',
        'decision_version' => 'integer',
    ];

    protected $appends = [
        'user_name',
    ];

    public function getUserNameAttribute(): string
    {
        return $this->user?->name ?? '—';
    }

    public function usesDecisionWorkflow(): bool
    {
        $kind = match (true) {
            $this instanceof SalaryQuestion => 'salary',
            $this instanceof ScheduleQuestion => 'schedule',
            $this instanceof FeedbackSuggestion => 'feedback',
            default => null,
        };
        return filled($this->telegram_source_message_id) || (int) $this->decision_version > 0
            || (in_array($this->status, ['pending', 'in_progress'], true)
                && (\App\Services\MobilePush\RequestNotification::enabled()
                    || ($kind !== null && config('services.staff_forms.'.$kind.'_telegram_decisions_enabled', false))));
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(static::DECISION_MODEL);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}