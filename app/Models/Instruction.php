<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Instruction extends Model
{
    use SoftDeletes;

    public const IMPORTANCE_OPTIONS = [
        'normal' => 'Обычная',
        'important' => 'Важная',
        'required' => 'Обязательная',
    ];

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
        'importance',
        'content_schema_version',
        'source_metadata',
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
        'content_schema_version' => 'integer',
        'source_metadata' => 'array',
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

    /** Extra discovery locations; the original category remains the access anchor. */
    public function additionalCategories(): BelongsToMany
    {
        return $this->belongsToMany(InstructionCategory::class, 'instruction_additional_categories');
    }

    public function matchesCategoryIds(iterable $ids): bool
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id);
        if ($this->instruction_category_id !== null && $ids->contains((int) $this->instruction_category_id)) {
            return true;
        }

        return $this->additionalCategories->contains(fn (InstructionCategory $category) => $ids->contains((int) $category->id));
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
