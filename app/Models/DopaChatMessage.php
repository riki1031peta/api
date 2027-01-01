<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 飼い主と、自分のドパとのやりとり。本人にしか返さない */
class DopaChatMessage extends Model
{
    protected $fillable = ['user_id', 'from_dopa', 'content', 'blog_id', 'care'];

    protected $casts = [
        'from_dopa' => 'boolean',
        'content' => 'encrypted',
        'care' => 'boolean',
    ];

    public function blog()
    {
        return $this->belongsTo(Blog::class);
    }
}
