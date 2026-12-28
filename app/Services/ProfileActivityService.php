<?php

namespace App\Services;

use App\Models\Blog;
use App\Models\BlogView;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * プロフィールに載せる「最近の動き」。
 * 本人が非表示にした項目は、集計せずnullを返す。
 */
class ProfileActivityService
{
    private const RECENT_VIEWS = 10;

    private const RECENT_COMMENTS = 5;

    public function for(User $user): array
    {
        return [
            'last_login_at' => $user->show_last_login ? $user->last_login_at : null,
            'recent_views' => $user->show_recent_views ? $this->recentViews($user) : null,
            'favorite_author' => $user->show_favorite_author ? $this->favoriteAuthor($user) : null,
            'recent_comments' => $user->show_recent_comments ? $this->recentComments($user) : null,
        ];
    }

    /** 直近に見た記事（同じ記事は1回だけ） */
    private function recentViews(User $user): Collection
    {
        $blogIds = $this->viewsOfOthers($user)
            ->select('blog_views.blog_id')
            ->groupBy('blog_views.blog_id')
            ->orderByRaw('MAX(blog_views.viewed_at) DESC')
            ->limit(self::RECENT_VIEWS)
            ->pluck('blog_id');

        return $this->blogsInOrder($blogIds);
    }

    /** いちばん多く記事を見ている相手 */
    private function favoriteAuthor(User $user): ?array
    {
        $authorId = $this->viewsOfOthers($user)
            ->select('blogs.user_id')
            ->groupBy('blogs.user_id')
            ->orderByRaw('COUNT(*) DESC, MAX(blog_views.viewed_at) DESC')
            ->value('user_id');

        return User::find($authorId)?->only(['id', 'name', 'icon']);
    }

    /** 最近コメントした記事。自分の記事に来たコメントへの返信は含めない */
    private function recentComments(User $user): Collection
    {
        $blogIds = $user->comments()
            ->join('blogs', 'blogs.id', '=', 'comments.blog_id')
            ->whereNotNull('blogs.published_at')
            ->where(fn ($query) => $query
                ->whereNull('comments.parent_id')
                ->orWhereNull('blogs.user_id')
                ->orWhere('blogs.user_id', '!=', $user->id))
            ->select('comments.blog_id')
            ->groupBy('comments.blog_id')
            ->orderByRaw('MAX(comments.created_at) DESC')
            ->limit(self::RECENT_COMMENTS)
            ->pluck('blog_id');

        return $this->blogsInOrder($blogIds);
    }

    /** 本人が見た、ほかの人の公開記事の閲覧記録 */
    private function viewsOfOthers(User $user): Builder
    {
        return BlogView::query()
            ->join('blogs', 'blogs.id', '=', 'blog_views.blog_id')
            ->where('blog_views.user_id', $user->id)
            ->whereNotNull('blogs.published_at')
            ->whereNotNull('blogs.user_id')
            ->where('blogs.user_id', '!=', $user->id);
    }

    private function blogsInOrder(Collection $ids): Collection
    {
        $blogs = Blog::published()
            ->select('id', 'title', 'thumbnail')
            ->findMany($ids)
            ->keyBy('id');

        return $ids->map(fn ($id) => $blogs->get($id))->filter()->values();
    }
}
