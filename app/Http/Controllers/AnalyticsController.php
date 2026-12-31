<?php

namespace App\Http\Controllers;

use App\Models\AiFetch;
use App\Models\Blog;
use App\Models\BlogView;
use App\Services\AnalyticsInsightService;
use App\Services\SearchConsoleService;
use App\Support\AiServices;
use App\Support\SearchEngines;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AnalyticsController extends Controller
{
    /** 日付の区切りは日本時間 */
    private const TIMEZONE = 'Asia/Tokyo';

    /**
     * サイト全体のアクセス状況（ログインしている人だけ）
     */
    public function index(Request $request)
    {
        $days = $this->days($request);
        $firstDay = Carbon::now(self::TIMEZONE)->startOfDay()->subDays($days - 1);
        // DBの日時はアプリのタイムゾーンで保存されている
        $since = $firstDay->copy()->setTimezone(config('app.timezone'));

        $views = BlogView::where('viewed_at', '>=', $since)
            ->get(['blog_id', 'visitor_id', 'referrer', 'viewed_at']);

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
            ->take(50)
            ->map(fn ($count, $referrer) => ['referrer' => $referrer, 'views' => $count])
            ->values();

        $blogs = Blog::published()
            ->select('id', 'title', 'category_id')
            ->with('category')
            ->withCount([
                'viewLogs as period_views' => fn ($query) => $query->where('viewed_at', '>=', $since),
                'comments',
                'favorites',
            ])
            ->orderByDesc('period_views')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'days' => $days,
            'total_views' => $views->count(),
            'unique_visitors' => $views->unique('visitor_id')->count(),
            'daily' => $daily,
            'referrers' => $referrers,
            'blogs' => $blogs->map->only(['id', 'title', 'period_views', 'comments_count', 'favorites_count']),
            'categories' => $this->categories($views, $blogs),
            'ai' => [
                'visits' => $this->aiVisits($views),
                'fetches' => $this->aiFetches($since),
            ],
        ]);
    }

    /**
     * Googleで検索された言葉と、検索に出ている記事
     */
    public function search(Request $request, SearchConsoleService $searchConsole)
    {
        return response()->json($searchConsole->report($this->days($request)));
    }

    /**
     * 検索やAIから見られている記事の傾向と、次に書く記事の案
     */
    public function insights(AnalyticsInsightService $insights)
    {
        return response()->json($insights->today());
    }

    private function days(Request $request): int
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'in:7,30,90'],
        ]);

        return (int) ($validated['days'] ?? 30);
    }

    /**
     * カテゴリごとに、検索やAIからどれだけ見られているか
     */
    private function categories(Collection $views, Collection $blogs): array
    {
        $names = $blogs->mapWithKeys(fn ($blog) => [$blog->id => $blog->category?->name ?? 'カテゴリなし']);
        $rows = $names->countBy()->map(fn ($count, $name) => [
            'name' => $name,
            'blogs' => $count,
            'views' => 0,
            'search_views' => 0,
            'ai_views' => 0,
        ])->all();

        foreach ($views as $view) {
            if (! $name = $names[$view->blog_id] ?? null) {
                continue;
            }
            $rows[$name]['views']++;
            if (AiServices::fromReferrer($view->referrer)) {
                $rows[$name]['ai_views']++;
            } elseif (SearchEngines::matches($view->referrer)) {
                $rows[$name]['search_views']++;
            }
        }

        return collect($rows)->sortByDesc('search_views')->values()->all();
    }

    /**
     * AIの回答にあるリンクから読みに来た人
     */
    private function aiVisits(Collection $views): array
    {
        $visits = $views
            ->map(fn ($view) => [
                'service' => AiServices::fromReferrer($view->referrer),
                'visitor_id' => $view->visitor_id,
                'blog_id' => $view->blog_id,
            ])
            ->whereNotNull('service');

        $counts = $visits->countBy('blog_id')->sortDesc()->take(50);
        // 会員にも見せるため、下書きの題名は出さない
        $titles = Blog::published()->whereKey($counts->keys())->pluck('title', 'id');

        return [
            'views' => $visits->count(),
            'visitors' => $visits->unique('visitor_id')->count(),
            'services' => $visits->groupBy('service')
                ->map(fn ($rows, $service) => [
                    'service' => $service,
                    'views' => $rows->count(),
                    'visitors' => $rows->unique('visitor_id')->count(),
                ])
                ->sortByDesc('views')
                ->values(),
            'blogs' => $counts
                ->filter(fn ($count, $id) => isset($titles[$id]))
                ->map(fn ($count, $id) => ['id' => $id, 'title' => $titles[$id], 'views' => $count])
                ->values(),
        ];
    }

    /**
     * AIがページを読みに来た回数
     */
    private function aiFetches(Carbon $since): array
    {
        $empty = ['answer' => 0, 'search' => 0, 'training' => 0];
        $services = [];

        $bots = AiFetch::where('fetched_at', '>=', $since)
            ->selectRaw('bot, count(*) as total')
            ->groupBy('bot')
            ->pluck('total', 'bot');

        foreach ($bots as $bot => $total) {
            if (! isset(AiServices::BOTS[$bot])) {
                continue;
            }
            [$service, $purpose] = AiServices::BOTS[$bot];
            $services[$service] ??= ['service' => $service, ...$empty];
            $services[$service][$purpose] += (int) $total;
        }

        $pages = AiFetch::where('fetched_at', '>=', $since)
            ->whereIn('bot', AiServices::answerBots())
            ->selectRaw('path, max(blog_id) as blog_id, count(*) as total')
            ->groupBy('path')
            ->orderByDesc('total')
            ->orderBy('path')
            ->limit(50)
            ->get();
        $titles = Blog::published()->whereKey($pages->pluck('blog_id')->filter())->pluck('title', 'id');

        return [
            'answer' => collect($services)->sum('answer'),
            'services' => collect($services)
                ->sortByDesc(fn ($row) => [$row['answer'], $row['search'], $row['training']])
                ->values(),
            'pages' => $pages->map(fn ($page) => [
                'path' => $page->path,
                'title' => $titles[$page->blog_id] ?? null,
                'count' => (int) $page->total,
            ]),
        ];
    }
}
