<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KnowledgeImportMessage extends Model
{
    protected $fillable = [
        'source_key', 'message_id', 'topic', 'source_date', 'text',
        'media', 'archive_path', 'status', 'instruction_id',
    ];

    protected $casts = ['media' => 'array', 'message_id' => 'integer'];

    public function instruction(): BelongsTo
    {
        return $this->belongsTo(Instruction::class);
    }
}
