<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use App\Models\HasFactory;
// use App\Models\Admin;
use App\Models\User;
use App\Models\Category;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Blog extends Model
{
    protected $fillable = [
        'title',
        'content',
        'author',
        'thumbnail',
        'category',
        'seriousness',
        'category_id',
        'published_at',
    ];

    protected $casts = [
        'published_at' => 'datetime',
    ];

    /**
     * 公開済みの記事だけに絞る
     */
    public function scopePublished(Builder $query): void
    {
        $query->whereNotNull('published_at');
    }

    /** 本文のHTMLから、見えている文章だけを取り出す */
    public function plainText(): string
    {
        $text = preg_replace(['#<(script|style)\b.*?</\1>#is', '/<[^>]*>/'], ' ', $this->content ?? '');

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    public function isDraft(): bool
    {
        return $this->published_at === null;
    }

    /**
     * URLの {blog} から記事を探す処理。
     * 下書きは書いた本人以外には存在しないものとして扱う（404）。
     * 詳細・コメント・いいね・編集など、{blog} を使う全ルートに効く。
     */
    public function resolveRouteBinding($value, $field = null)
    {
        $blog = parent::resolveRouteBinding($value, $field);

        if ($blog?->isDraft() && (!$blog->user_id || auth()->id() !== $blog->user_id)) {
            return null;
        }

        return $blog;
    }

    /**
     * 閲覧数を増やす。
     * updated_at はサイトマップや構造化データの「更新日」に使うため、閲覧では変えない。
     */
    public function addView(): void
    {
        static::withoutTimestamps(fn () => $this->increment('views'));
    }

    public function viewLogs(): HasMany
    {
        return $this->hasMany(BlogView::class);
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    // public function admin()
    // {
    //     return $this->belongsTo(Admin::class);
    // }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function slide(): HasOne
    {
        return $this->hasOne(BlogSlide::class);
    }

    public function reelRequest(): HasOne
    {
        return $this->hasOne(ReelRequest::class);
    }

    public function bookmarkedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'bookmarks')->withTimestamps();
    }
}
