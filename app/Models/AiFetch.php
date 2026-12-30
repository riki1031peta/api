<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** AIがページを読みに来た記録 */
class AiFetch extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'bot',
        'path',
        'blog_id',
        'fetched_at',
    ];

    protected $casts = [
        'fetched_at' => 'datetime',
    ];
}
