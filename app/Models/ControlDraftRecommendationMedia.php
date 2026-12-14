<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ControlDraftRecommendationMedia extends Model
{
    protected $table = 'control_draft_recommendation_media';

    protected $fillable = ['draft_id', 'path', 'original_name', 'mime', 'size'];
}
