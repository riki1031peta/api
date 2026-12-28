<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use App\Models\BlogView;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AnalyticsController extends Controller
{
    /** 日付の区切りは日本時間 */
    private const TIMEZONE = 'Asia/Tokyo';

    /**
     * サイト全体のアクセス状況（管理者だけ）
     */
    public function index(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'in:7,30,90'],
        ]);
        $days = (int) ($validated['days'] ?? 30);

        $firstDay = Carbon::now(self::TIMEZONE)->startOfDay()->subDays($days - 1);
        // DBの日時はアプリのタイムゾーンで保存されている
        $since = $firstDay->copy()->setTimezone(config('app.timezone'));

        $views = BlogView::where('viewed_at', '>=', $since)
            ->get(['visitor_id', 'referrer', 'viewed_at']);

        $viewsByDate = $views->groupBy(
            fn ($view) => $view->viewed_at->copy()->setTimezone(self::TIMEZONE)->toDateString()
        );

        // アクセスのない日も0件として並べる
        $daily = collect(range(0, $days - 1))->map(function ($offset) use ($firstDay, $viewsByDate) {
            $date = $firstDay->copy()->addDays($offset)->toDateString();
            $rows = $viewsByDate->get($date, collect());

            return [
                'date' => $date,
                'views' => $rows->count(),
                'visitors' => $rows->unique('visitor_id')->count(),
            ];
        });

        $referrers = $views
            ->countBy(fn ($view) => $view->referrer ?? '(unknown)')
            ->sortDesc()
            ->take(10)
            ->map(fn ($count, $referrer) => ['referrer' => $referrer, 'views' => $count])
            ->values();

        $blogs = Blog::published()
            ->select('id', 'title')
            ->withCount([
                'viewLogs as period_views' => fn ($query) => $query->where('viewed_at', '>=', $since),
                'comments',
                'favorites',
            ])
            ->orderByDesc('period_views')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return response()->json([
            'days' => $days,
            'total_views' => $views->count(),
            'unique_visitors' => $views->unique('visitor_id')->count(),
            'daily' => $daily,
            'referrers' => $referrers,
            'blogs' => $blogs,
        ]);
    }
}
