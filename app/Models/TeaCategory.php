<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TeaCategory extends Model
{
    protected $fillable = ['name', 'questions', 'is_active'];

    protected $casts = ['questions' => 'array', 'is_active' => 'boolean'];

    public static function blocks(?array $questions): array
    {
        return array_values(array_map(fn ($item) => is_array($item)
            ? ['type' => $item['type'] ?? 'question', 'text' => $item['text'] ?? $item['question'] ?? '']
            : ['type' => 'question', 'text' => $item], $questions ?? []));
    }
}
