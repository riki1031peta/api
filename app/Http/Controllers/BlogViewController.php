<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use App\Models\BlogView;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;

class BlogViewController extends Controller
{
    use AuthorizesRequests;

    /**
     * 同じ人が連続でリロードしたときの二重記録を防ぐ間隔（分）。
     * 0にすると、すべてのアクセスを記録します。
     */
    private const RELOAD_GUARD_MINUTES = 5;

    /**
     * 閲覧を記録（未ログインでも呼べる）
     */
    public function store(Request $request, Blog $blog)
    {
        $data = $request->validate([
            'visitor_id' => ['required', 'uuid'],
            'referrer' => ['nullable', 'string', 'max:255'],
        ]);

        // ボットは記録しない
        if (preg_match('/bot|crawl|spider|slurp|preview/i', $request->userAgent() ?? '')) {
            return response()->noContent();
        }

        $user = $request->user(); // 未ログインならnull

        // 自分の記事は数えない
        if ($user && $user->id === $blog->user_id) {
            return response()->noContent();
        }

        // 未ログインで読んでいた人が登録・ログインしたら、過去の記録も本人に紐づける
        if ($user) {
            BlogView::where('visitor_id', $data['visitor_id'])
                ->whereNull('user_id')
                ->update(['user_id' => $user->id]);
        }

        // 直前のリロード連打を除外
        if (self::RELOAD_GUARD_MINUTES > 0) {
            $recent = BlogView::where('blog_id', $blog->id)
                ->where('visitor_id', $data['visitor_id'])
                ->where('viewed_at', '>', now()->subMinutes(self::RELOAD_GUARD_MINUTES))
                ->exists();

            if ($recent) {
                return response()->noContent();
            }
        }

        BlogView::create([
            'blog_id'    => $blog->id,
            'user_id'    => $user?->id,
            'visitor_id' => $data['visitor_id'],
            'referrer'   => $data['referrer'] ?? null,
            'viewed_at'  => now(),
        ]);

        $blog->increment('views');

        return response()->noContent();
    }

    /**
     * 閲覧状況のサマリー（書き手だけ）
     */
    public function stats(Request $request, Blog $blog)
    {
        // $this->ensureAdmin($request);
        $this->authorize('update', $blog);

        $logs = $blog->viewLogs();

        return response()->json([
            'total_views'     => $logs->count(),
            'unique_visitors' => (clone $logs)->distinct()->count('visitor_id'),
            'member_viewers'  => (clone $logs)->whereNotNull('user_id')->distinct()->count('user_id'),
            'guest_viewers'   => (clone $logs)->whereNull('user_id')->distinct()->count('visitor_id'),
        ]);
    }

    /**
     * 誰が何回見に来たか（書き手だけ）
     */
    public function visitors(Request $request, Blog $blog)
    {
        // $this->ensureAdmin($request);
        $this->authorize('update', $blog);

        // ログインユーザー：ユーザーごとに集計
        $members = BlogView::where('blog_id', $blog->id)
            ->whereNotNull('user_id')
            ->selectRaw('user_id, COUNT(*) as visit_count, MIN(viewed_at) as first_viewed_at, MAX(viewed_at) as last_viewed_at')
            ->groupBy('user_id')
            ->with('user:id,name')
            ->orderByDesc('visit_count')
            ->get()
            ->map(fn ($row) => [
                'user_id'         => $row->user_id,
                'name'            => $row->user?->name,
                'visit_count'     => $row->visit_count,
                'first_viewed_at' => $row->first_viewed_at,
                'last_viewed_at'  => $row->last_viewed_at,
            ]);

        // ゲスト：ブラウザごとに集計（名前は分からない）
        $guests = BlogView::where('blog_id', $blog->id)
            ->whereNull('user_id')
            ->selectRaw('visitor_id, COUNT(*) as visit_count, MIN(viewed_at) as first_viewed_at, MAX(viewed_at) as last_viewed_at')
            ->groupBy('visitor_id')
            ->orderByDesc('visit_count')
            ->get()
            ->values()
            ->map(fn ($row, $i) => [
                'label'           => 'ゲスト' . ($i + 1),
                'visit_count'     => $row->visit_count,
                'first_viewed_at' => $row->first_viewed_at,
                'last_viewed_at'  => $row->last_viewed_at,
            ]);

        return response()->json([
            'members' => $members,
            'guests'  => $guests,
        ]);
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403);
    }
}