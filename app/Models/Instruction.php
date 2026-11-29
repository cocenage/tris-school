<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Instruction extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'instruction_category_id',
        'author_id',
        'title',
        'slug',
        'short_description',
        'cover_image',
        'icon',
        'emoji',
        'color',
        'blocks',
        'status',
        'is_featured',
        'is_public',
        'is_emergency_safe',
        'views_count',
        'sort_order',
        'published_at',

        'telegram_keywords',
    ];

    protected $casts = [
        'blocks' => 'array',
        'is_featured' => 'boolean',
        'is_public' => 'boolean',
        'is_emergency_safe' => 'boolean',
        'published_at' => 'datetime',
    ];

    public function setTelegramKeywordsAttribute(?string $value): void
    {
        $keywords = collect(explode(',', $value ?? ''))
            ->map(fn (string $keyword): string => trim($keyword))
            ->filter(fn (string $keyword): bool => $keyword !== '')
            ->unique(fn (string $keyword): string => mb_strtolower($keyword))
            ->values();

        $this->attributes['telegram_keywords'] = $keywords->isEmpty()
            ? null
            : $keywords->implode(',');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(InstructionCategory::class, 'instruction_category_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function isPublished(): bool
    {
        return $this->status === 'published' && $this->published_at !== null;
    }

    public function tags()
    {
        return $this->morphToMany(\App\Models\Tag::class, 'taggable');
    }
}
