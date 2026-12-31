<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskRecurrence extends Model
{
    protected $fillable = ['created_by', 'rule', 'weekdays', 'anchor_on', 'generated_through', 'template', 'stopped_at'];

    protected $casts = [
        'weekdays' => 'array',
        'anchor_on' => 'immutable_date',
        'generated_through' => 'immutable_date',
        'template' => 'array',
        'stopped_at' => 'datetime',
    ];

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }
}
