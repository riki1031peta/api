<?php

namespace App\Services;

use App\Models\Blog;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Google Search Console から、検索された言葉と記事の数字を取る
 */
class SearchConsoleService
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const API_URL = 'https://www.googleapis.com/webmasters/v3/sites';

    private const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

    /** 数字は1日単位でしか変わらないため、しばらく使い回す */
    private const CACHE_HOURS = 6;

    /** つながらないときに、開くたびに何度も問い合わせない */
    private const ERROR_CACHE_MINUTES = 2;

    private const MAX_QUERIES = 300;

    public function isConfigured(): bool
    {
        return is_file($this->credentialsPath());
    }

    /**
     * status は ok / not_configured / forbidden / error
     *
     * @return array{status: string, queries?: array, pages?: array, has_ai?: bool}
     */
    public function report(int $days): array
    {
        if (! $this->isConfigured()) {
            return ['status' => 'not_configured'];
        }

        $key = "search-console:{$days}";
        $report = Cache::get($key);

        if (! $report) {
            $report = $this->fetchReport($days);
            Cache::put($key, $report, $report['status'] === 'ok'
                ? now()->addHours(self::CACHE_HOURS)
                : now()->addMinutes(self::ERROR_CACHE_MINUTES));
        }

        return $report['status'] === 'ok' ? $this->withTitles($report) : $report;
    }

    /** 設定の確認用。うまくいかなければ例外を投げる */
    public function check(): int
    {
        return $this->query($this->accessToken(), 28, ['PAGE'])->count();
    }

    private function fetchReport(int $days): array
    {
        try {
            $token = $this->accessToken();
            $queryRows = $this->query($token, $days, ['QUERY', 'PAGE']);
            $pageRows = $this->query($token, $days, ['PAGE']);
        } catch (\Throwable $e) {
            Log::warning('Search Consoleの読み込みに失敗', ['error' => $e->getMessage()]);
            $forbidden = $e instanceof RequestException && in_array($e->response->status(), [401, 403], true);

            return ['status' => $forbidden ? 'forbidden' : 'error'];
        }

        // GoogleのAIの分だけ取れなくても、ほかの数字は出す
        try {
            $aiRows = $this->query($token, $days, ['PAGE'], 'GENERATIVE_AI');
        } catch (\Throwable $e) {
            Log::warning('Search ConsoleのAIの数字の読み込みに失敗', ['error' => $e->getMessage()]);
            $aiRows = null;
        }

        $ai = $aiRows ? $this->sumByPath($aiRows, 0) : collect();
        $pages = $this->sumByPath($pageRows, 0);

        return [
            'status' => 'ok',
            'has_ai' => $aiRows !== null,
            'queries' => $queryRows
                ->groupBy(fn ($row) => $row['keys'][0])
                ->map(fn ($rows, $query) => [
                    'query' => (string) $query,
                    ...$this->sum($rows),
                    'pages' => $this->sumByPath($rows, 1)->sortByDesc('impressions')->take(5)->values()->all(),
                ])
                ->sortByDesc('impressions')
                ->take(self::MAX_QUERIES)
                ->values()
                ->all(),
            'pages' => $pages->keys()->merge($ai->keys())->unique()
                ->map(fn ($path) => [
                    'path' => $path,
                    'clicks' => $pages[$path]['clicks'] ?? 0,
                    'impressions' => $pages[$path]['impressions'] ?? 0,
                    'position' => $pages[$path]['position'] ?? null,
                    'ai_clicks' => $ai[$path]['clicks'] ?? 0,
                    'ai_impressions' => $ai[$path]['impressions'] ?? 0,
                ])
                ->sortByDesc('impressions')
                ->values()
                ->all(),
        ];
    }

    /** 同じページの行（http/httpsや末尾の違いなど）を1つにまとめる */
    private function sumByPath(Collection $rows, int $keyIndex): Collection
    {
        return $rows
            ->groupBy(function ($row) use ($keyIndex) {
                $path = parse_url($row['keys'][$keyIndex], PHP_URL_PATH) ?: '/';

                return $path === '/' ? $path : rtrim($path, '/');
            })
            ->map(fn ($rows, $path) => ['path' => (string) $path, ...$this->sum($rows)]);
    }

    private function sum(Collection $rows): array
    {
        $impressions = $rows->sum('impressions');

        return [
            'clicks' => (int) $rows->sum('clicks'),
            'impressions' => (int) $impressions,
            // 表示回数の多い行を重く見た平均の順位
            'position' => $impressions > 0
                ? round($rows->sum(fn ($row) => $row['position'] * $row['impressions']) / $impressions, 1)
                : null,
        ];
    }

    /** 記事の題名を付ける。題名は変わるので、使い回す分には入れない */
    private function withTitles(array $report): array
    {
        $blogId = fn (string $path) => preg_match('#^/blogs/(\d{1,18})$#', $path, $matches) ? (int) $matches[1] : null;
        $ids = collect($report['pages'])
            ->merge(collect($report['queries'])->flatMap(fn ($row) => $row['pages']))
            ->map(fn ($page) => $blogId($page['path']))
            ->filter()
            ->unique();
        $titles = Blog::published()->whereKey($ids)->pluck('title', 'id');
        $add = fn (array $page) => [
            ...$page,
            'blog_id' => $titles->has($blogId($page['path'])) ? $blogId($page['path']) : null,
            'title' => $titles[$blogId($page['path'])] ?? null,
        ];

        $report['pages'] = array_map($add, $report['pages']);
        $report['queries'] = array_map(
            fn ($row) => [...$row, 'pages' => array_map($add, $row['pages'])],
            $report['queries']
        );

        return $report;
    }

    private function query(string $token, int $days, array $dimensions, string $scope = 'OVERALL'): Collection
    {
        // Search Consoleの日付は太平洋時間
        $today = Carbon::now('America/Los_Angeles');

        return collect(Http::timeout(15)
            ->withToken($token)
            ->post(self::API_URL.'/'.rawurlencode(config('services.search_console.site')).'/searchAnalytics/query', [
                'startDate' => $today->copy()->subDays($days - 1)->toDateString(),
                'endDate' => $today->toDateString(),
                'dimensions' => $dimensions,
                'type' => 'WEB',
                'scope' => $scope,
                'rowLimit' => 5000,
            ])
            ->throw()
            ->json('rows', []));
    }

    /** サービスアカウントの鍵で署名して、短い間だけ使えるトークンをもらう */
    private function accessToken(): string
    {
        $credentials = json_decode((string) file_get_contents($this->credentialsPath()), true);

        if (empty($credentials['client_email']) || empty($credentials['private_key'])) {
            throw new \RuntimeException('Search Consoleの鍵ファイルの中身が正しくありません。');
        }

        $encode = fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $unsigned = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$encode(json_encode([
            'iss' => $credentials['client_email'],
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => time(),
            'exp' => time() + 3600,
        ]));

        if (! openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Search Consoleの鍵で署名できませんでした。');
        }

        return Http::timeout(15)
            ->asForm()
            ->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned.'.'.$encode($signature),
            ])
            ->throw()
            ->json('access_token') ?? throw new \RuntimeException('Googleのトークンを取れませんでした。');
    }

    private function credentialsPath(): string
    {
        return config('services.search_console.credentials') ?: storage_path('app/private/search-console.json');
    }
}
