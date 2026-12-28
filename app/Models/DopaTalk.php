<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class DopaTalk extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'messages' => 'array',
    ];

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'starter_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'partner_id');
    }

    public function starterBlog(): BelongsTo
    {
        return $this->belongsTo(Blog::class, 'starter_blog_id');
    }

    public function partnerBlog(): BelongsTo
    {
        return $this->belongsTo(Blog::class, 'partner_blog_id');
    }

    /** 2人とも会話に参加している（どちらかが参加をやめたら、過去の会話も隠す） */
    public function scopeVisible(Builder $query): void
    {
        $query
            ->whereHas('starter', fn ($user) => $user->where('allow_dopa_talks', true))
            ->whereHas('partner', fn ($user) => $user->where('allow_dopa_talks', true));
    }

    public function scopeInvolving(Builder $query, User $user): void
    {
        $query->where(fn ($q) => $q
            ->where('starter_id', $user->id)
            ->orWhere('partner_id', $user->id));
    }

    public function involves(User $user): bool
    {
        return in_array($user->id, [$this->starter_id, $this->partner_id], true);
    }

    /** 内容を消してから削除する（回数を数えるための行だけ残る） */
    public function erase(): void
    {
        $this->update(['messages' => [], 'conclusion' => '']);
        $this->delete();
    }
}
