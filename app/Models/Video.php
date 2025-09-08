<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Video extends Model
{
    protected $fillable = [
        'original_name','size_bytes','mime','status','storage_path','meta'
    ];
    protected $casts = ['meta' => 'array'];
}
