<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    public function blogs(): HasMany
    {
        return $this->hasMany(Blog::class);
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function dopa()
    {
        return $this->hasOne(Dopa::class);
    }

    public function bookmarkedBlogs(): BelongsToMany
    {
        return $this->belongsToMany(Blog::class, 'bookmarks')
            ->withTimestamps()
            ->orderByPivot('created_at', 'desc');
    }

    /** 自分がブロックしている人 */
    public function blockedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_blocks', 'blocker_id', 'blocked_id')
            ->withTimestamps()
            ->orderByPivot('created_at', 'desc');
    }

    /** 自分をブロックしている人 */
    public function blockers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_blocks', 'blocked_id', 'blocker_id');
    }

    /** どちらかが相手をブロックしている */
    public function hasBlockWith(?User $other): bool
    {
        return $other !== null && (
            $this->blockedUsers()->whereKey($other->id)->exists()
            || $this->blockers()->whereKey($other->id)->exists()
        );
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'icon',
        'role',
        'line_user_id',
        'bio',
        'social_links',
        ...self::PROFILE_SETTINGS,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        ...self::PRIVATE_FIELDS,
    ];

    /** 記事の閲覧者を見られる範囲（管理者はいつも全部見られる） */
    public const VISITOR_ACCESS = ['own', 'all'];

    /** プロフィールの項目を公開するかどうかの設定 */
    public const PROFILE_SETTINGS = [
        'show_last_login',
        'show_recent_views',
        'show_favorite_author',
        'show_recent_comments',
        'allow_dopa_talks',
    ];

    /**
     * 本人と管理者にだけ返す項目。
     * 記事やコメントに付くユーザー情報から漏れないよう、標準では非表示にする。
     */
    private const PRIVATE_FIELDS = [
        'last_login_at',
        ...self::PROFILE_SETTINGS,
        'email',
        'email_verified_at',
        'role',
        'visitor_access',
        'line_user_id',
    ];

    public function withPrivateFields(): static
    {
        return $this->makeVisible(self::PRIVATE_FIELDS);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'social_links' => 'array',
            'last_login_at' => 'datetime',
            ...array_fill_keys(self::PROFILE_SETTINGS, 'boolean'),
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }
}
