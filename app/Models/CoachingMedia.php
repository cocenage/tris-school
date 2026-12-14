<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CoachingMedia extends Model
{
    protected $table = 'coaching_media';

    protected $fillable = ['coaching_id', 'uploader_id', 'batch', 'upload_id', 'path', 'original_name', 'mime', 'size', 'received_size'];

    public function complete(): bool
    {
        return filled($this->mime) && (int) $this->received_size === (int) $this->size;
    }
}
