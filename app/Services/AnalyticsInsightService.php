<?php

namespace App\Services;

use App\Models\AiFetch;
use App\Models\Blog;
use App\Models\BlogView;
use App\Support\AiServices;
use App\Support\SearchEngines;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 検索やAIから見られている記事の傾向と、次に書く記事の案をAIに考えてもらう
 */
class AnalyticsInsightService
{
    /** 短い期間だと数が少なすぎるため、画面の期間に関わらず90日で見る */
    private const DAYS = 90;

    /** これより少ないと、傾向とは言えない */
    private const MIN_BLOGS = 3;

    private const MAX_BLOGS = 30;

    public function __construct(
        private SearchConsoleService $searchConsole,
        private GeminiService $gemini,
    ) {}

    /** AIを呼ぶのは1日1回。結果はみんなで同じものを見る */
    public function today(): array
    {
        $key = 'analytics-insights:'.Carbon::now('Asia/Tokyo')->toDateString()
            .($this->searchConsole->isConfigured() ? ':google' : '');

        if ($insights = Cache::get($key)) {
            return $this->visible($insights);
        }

        $lock = Cache::lock('analytics-insights', 90);
        if (! $lock->get()) {
            return ['status' => 'generating'];
        }

        try {
            // 待っている間に、ほかの人の分ができているかもしれない
            $insights = Cache::get($key);
            if (! $insights) {
                $insights = $this->generate();
                Cache::put($key, $insights, $insights['status'] === 'ok' ? now()->addDay() : now()->addMinutes(10));
            }
        } finally {
            $lock->release();
        }

        return $this->visible($insights);
    }

    private function generate(): array
    {
        $report = $this->searchConsole->report(self::DAYS);
        $blogs = $this->rankedBlogs($report);

        if ($blogs->count() < self::MIN_BLOGS) {
            return ['status' => 'not_enough'];
        }

        try {
            $result = $this->gemini->analyticsInsights([
                '期間' => '過去'.self::DAYS.'日間',
                '検索やAIから見られている記事' => $blogs->values()->all(),
                'Googleで検索された言葉' => collect($report['queries'] ?? [])->take(40)->map(fn ($row) => [
                    '言葉' => $row['query'],
                    '表示' => $row['impressions'],
                    'クリック' => $row['clicks'],
                    '平均順位' => $row['position'],
                ])->all(),
                '最近の記事の題名' => Blog::published()->latest('published_at')->limit(30)->pluck('title')->all(),
            ], $blogs->pluck('id')->all());
        } catch (\Throwable $e) {
            Log::warning('アナリティクスの傾向の生成に失敗', ['error' => $e->getMessage()]);

            return ['status' => 'error'];
        }

        return ['status' => 'ok', 'generated_at' => now()->toIso8601String(), ...$result];
    }

    /** 検索やAIから見られている順に記事を並べる */
    private function rankedBlogs(array $report): Collection
    {
        $since = now()->subDays(self::DAYS);
        $signals = [];
        $add = function (?int $id, string $name, int $count) use (&$signals) {
            if ($id && $count > 0) {
                $signals[$id][$name] = ($signals[$id][$name] ?? 0) + $count;
            }
        };

        $views = BlogView::where('viewed_at', '>=', $since)
            ->whereNotNull('referrer')
            ->selectRaw('blog_id, referrer, count(*) as total')
            ->groupBy('blog_id', 'referrer')
            ->get();
        foreach ($views as $view) {
            if (AiServices::fromReferrer($view->referrer)) {
                $add($view->blog_id, 'AIの回答から来た人', (int) $view->total);
            } elseif (SearchEngines::matches($view->referrer)) {
                $add($view->blog_id, '検索から来た人', (int) $view->total);
            }
        }

        $fetches = AiFetch::where('fetched_at', '>=', $since)
            ->whereIn('bot', AiServices::answerBots())
            ->whereNotNull('blog_id')
            ->selectRaw('blog_id, count(*) as total')
            ->groupBy('blog_id')
            ->pluck('total', 'blog_id');
        foreach ($fetches as $id => $total) {
            $add($id, 'AIが回答のために開いた回数', (int) $total);
        }

        foreach ($report['pages'] ?? [] as $page) {
            $add($page['blog_id'], 'Google検索での表示', $page['impressions']);
            $add($page['blog_id'], 'GoogleのAIでの表示', $page['ai_impressions']);
        }

        // 表示されただけの分は、実際に来た人より軽く見る
        $weights = ['Google検索での表示' => 0.05, 'GoogleのAIでの表示' => 0.5];
        $ranked = collect($signals)
            ->sortByDesc(fn ($row) => collect($row)->map(fn ($count, $name) => $count * ($weights[$name] ?? 1))->sum())
            ->take(self::MAX_BLOGS + 10);
        $blogs = Blog::published()->with('category')->findMany($ranked->keys())->keyBy('id');

        return $ranked
            ->filter(fn ($row, $id) => $blogs->has($id))
            ->take(self::MAX_BLOGS)
            ->map(fn ($row, $id) => [
                'id' => $id,
                '題名' => $blogs[$id]->title,
                'カテゴリ' => $blogs[$id]->getRelationValue('category')?->name ?? 'なし',
                '冒頭' => mb_substr(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($blogs[$id]->content), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, 150),
                ...$row,
            ]);
    }

    /** 作ったあとに消えたり下書きに戻ったりした記事は出さない */
    private function visible(array $insights): array
    {
        if ($insights['status'] !== 'ok') {
            return $insights;
        }

        $titles = Blog::published()
            ->whereKey(collect($insights['trends'])->flatMap(fn ($trend) => $trend['blog_ids'])->unique())
            ->pluck('title', 'id');

        $insights['trends'] = array_map(fn ($trend) => [
            'title' => $trend['title'],
            'description' => $trend['description'],
            'blogs' => collect($trend['blog_ids'])
                ->filter(fn ($id) => $titles->has($id))
                ->map(fn ($id) => ['id' => $id, 'title' => $titles[$id]])
                ->values()
                ->all(),
        ], $insights['trends']);

        return $insights;
    }
}
