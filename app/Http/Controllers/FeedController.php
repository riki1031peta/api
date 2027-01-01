<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use App\Models\BlogSlide;
use App\Models\ReelRequest;
use Illuminate\Http\Request;
use Random\Engine\Mt19937;
use Random\Randomizer;

class FeedController extends Controller
{
    private const PER_PAGE = 8;

    /** この日数以内の記事は、少し出やすくする */
    private const NEW_DAYS = 14;

    /** まだ見ていない動画があるうちは、この件数に1本は動画を出す */
    private const VIDEO_EVERY = 5;

    /**
     * 流し見用に、記事をまぜて少しずつ返す（未ログインでも見られる）。
     * 同じ seed なら並びが同じなので、続きを読み込んでも重ならない。
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'seed' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            // 記事のページから開いたとき、最初に出す記事
            'first' => ['nullable', 'integer', 'min:1'],
            // もう見た記事の番号（カンマ区切り）
            'seen' => ['nullable', 'string', 'max:6000', 'regex:/\A\d+(,\d+)*\z/'],
        ]);
        $page = (int) ($validated['page'] ?? 1);

        $ids = $this->shuffledIds(
            (int) $validated['seed'],
            array_flip(explode(',', $validated['seen'] ?? '')),
            (int) ($validated['first'] ?? 0),
        );
        $pageIds = array_slice($ids, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $userId = $request->user()?->id;

        $blogs = Blog::published()
            ->with(['user.dopa', 'category', 'slide', 'reelRequest'])
            ->withCount(['favorites', 'comments'])
            ->withExists([
                'favorites as is_favorited' => fn ($query) => $query->where('user_id', $userId ?? 0),
                'bookmarkedBy as is_bookmarked' => fn ($query) => $query->where('users.id', $userId ?? 0),
            ])
            ->findMany($pageIds)
            ->sortBy(fn (Blog $blog) => array_search($blog->id, $pageIds, true))
            ->values();

        return response()->json([
            'items' => $blogs->map(fn (Blog $blog) => $this->toArray($blog)),
            'next_page' => count($ids) > $page * self::PER_PAGE ? $page + 1 : null,
        ]);
    }

    /** @param  array<int|string, int>  $seen  もう見た記事の番号をキーにした配列。後ろに回す */
    private function shuffledIds(int $seed, array $seen, int $first): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $newSince = now()->subDays(self::NEW_DAYS);

        $blogs = Blog::published()
            ->orderBy('id')
            ->get(['id', 'published_at'])
            ->map(fn (Blog $blog) => [
                'id' => $blog->id,
                'rest' => $blog->id === $first ? 0 : 1,
                'seen' => isset($seen[$blog->id]) ? 1 : 0,
                'order' => $random->getInt(0, 1_000_000) * ($blog->published_at->gte($newSince) ? 0.4 : 1),
            ])
            ->sortBy([['rest', 'asc'], ['seen', 'asc'], ['order', 'asc'], ['id', 'asc']]);

        // 最初に出す記事と、もう見た記事の順番は変えない
        [$fresh, $others] = $blogs->partition(fn (array $blog) => $blog['rest'] === 1 && $blog['seen'] === 0);
        [$top, $seenBlogs] = $others->partition(fn (array $blog) => $blog['rest'] === 0);

        return [
            ...$top->pluck('id'),
            ...$this->bringVideosForward($fresh->pluck('id')->all(), $random),
            ...$seenBlogs->pluck('id'),
        ];
    }

    /**
     * 動画のない区切りに、後ろにある動画を1本ずつ持ってくる。区切りの中の何番目に出るかは毎回変わる
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function bringVideosForward(array $ids, Randomizer $random): array
    {
        $videos = ReelRequest::whereNotNull('video_published_at')->pluck('blog_id')->flip()->all();

        for ($start = 0; $start < count($ids); $start += self::VIDEO_EVERY) {
            $next = null;
            for ($i = $start; $i < count($ids); $i++) {
                if (isset($videos[$ids[$i]])) {
                    $next = $i;
                    break;
                }
            }

            if ($next === null) break;
            if ($next < $start + self::VIDEO_EVERY) continue;

            [$video] = array_splice($ids, $next, 1);
            array_splice($ids, $start + $random->getInt(0, self::VIDEO_EVERY - 1), 0, [$video]);
        }

        return $ids;
    }

    private function toArray(Blog $blog): array
    {
        $slide = $blog->slide;
        // 記事が書き直されていたら、古い紙芝居は使わない
        $isFresh = $slide && $slide->content_hash === BlogSlide::hashOf($blog);
        // ドパは、ほかの人に見せてよい人の分だけ
        $dopa = $blog->user?->allow_dopa_talks ? $blog->user->dopa : null;

        return [
            ...$blog->only(['id', 'user_id', 'title', 'content', 'author', 'thumbnail', 'published_at', 'favorites_count', 'comments_count']),
            'is_favorited' => (bool) $blog->is_favorited,
            'is_bookmarked' => (bool) $blog->is_bookmarked,
            'category' => $blog->getRelationValue('category')?->only(['id', 'name', 'color']),
            'user' => $blog->user?->only(['id', 'name', 'icon']),
            'dopa' => $dopa ? ['stage' => (string) $dopa->stage, 'type' => $dopa->type] : null,
            'slides' => $isFresh ? ['tone' => $slide->tone, 'texts' => $slide->texts] : null,
            'video' => $blog->reelRequest?->video_published_at ? $blog->reelRequest->video_path : null,
        ];
    }
}
