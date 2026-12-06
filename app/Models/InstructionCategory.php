<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class InstructionCategory extends Model
{
    protected $fillable = [
        'parent_id',
        'title',
        'slug',
        'description',
        'icon',
        'emoji',
        'color',
        'sort_order',
        'card_size',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $category): void {
            if (! $category->isDirty('parent_id') || $category->parent_id === null) {
                return;
            }

            $parent = self::query()->find($category->parent_id);

            if (! $parent || $parent->parent_id !== null
                || ($category->exists && (string) $category->getKey() === (string) $parent->getKey())
                || ($category->exists && $category->children()->exists())) {
                throw ValidationException::withMessages([
                    'parent_id' => 'Допустимы только два уровня категорий. Выберите другую корневую категорию.',
                ]);
            }
        });
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function instructions(): HasMany
    {
        return $this->hasMany(Instruction::class);
    }
}
