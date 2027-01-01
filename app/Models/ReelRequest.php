<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** リールを動画にする申請と、できた動画 */
class ReelRequest extends Model
{
    public const STATUSES = ['pending', 'working', 'done', 'declined'];

    protected $guarded = ['id'];

    protected $casts = [
        'requested_at' => 'datetime',
        'video_published_at' => 'datetime',
    ];

    public function blog(): BelongsTo
    {
        return $this->belongsTo(Blog::class);
    }
}
