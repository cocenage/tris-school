<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TeaCategory extends Model
{
    protected $fillable = ['name', 'questions'];

    protected $casts = ['questions' => 'array'];
}
