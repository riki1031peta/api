<?php

namespace Tests\Feature;

use App\Models\AiFetch;
use App\Models\Blog;
use App\Models\BlogView;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AnalyticsInsightTest extends TestCase
{
    use RefreshDatabase;

    private string $keyFile;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->keyFile = tempnam(sys_get_temp_dir(), 'gsc');
        config(['services.search_console.credentials' => $this->keyFile.'.none', 'services.gemini.api_key' => 'test']);
    }

    protected function tearDown(): void
    {
        @unlink($this->keyFile);
        parent::tearDown();
    }

    private function connect(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $private);
        $this->publicKey = openssl_pkey_get_details($key)['key'];
        file_put_contents($this->keyFile, json_encode(['client_email' => 'reader@example.com', 'private_key' => $private]));
        config(['services.search_console.credentials' => $this->keyFile]);
    }

    private function row(array $keys, int $clicks, int $impressions, float $position): array
    {
        return compact('keys', 'clicks', 'impressions', 'position') + ['ctr' => $clicks / $impressions];
    }

    private function fakeGoogle(array $byQuery, array $byPage, ?array $ai): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'token']),
            'www.googleapis.com/webmasters/*' => fn (Request $request) => match (true) {
                $request['scope'] === 'GENERATIVE_AI' => $ai === null ? Http::response([], 400) : Http::response(['rows' => $ai]),
                $request['dimensions'] === ['QUERY', 'PAGE'] => Http::response(['rows' => $byQuery]),
                default => Http::response($byPage ? ['rows' => $byPage] : []),
            },
        ]);
    }

    private function fakeGemini(mixed $result): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($result)]]]]],
        ])]);
    }

    private function blog(string $title, array $attributes = []): Blog
    {
        return User::factory()->create()->blogs()->create(['title' => $title, 'content' => "<p>{$title}の本文</p>", 'published_at' => now(), ...$attributes]);
    }

    private function addView(Blog $blog, ?string $referrer): void
    {
        BlogView::create(['blog_id' => $blog->id, 'visitor_id' => (string) Str::uuid(), 'referrer' => $referrer, 'viewed_at' => now()]);
    }

    private function insights(): array
    {
        return [
            'trends' => [['title' => 'ラーメン', 'description' => '多い', 'blog_ids' => [Blog::min('id'), 99999]]],
            'ideas' => [['title' => '案', 'reason' => '理由', 'points' => ['a', '', 'b']]],
        ];
    }

    public function test_guests_cannot_see_search_or_insights(): void
    {
        $this->getJson('/api/admin/analytics/search')->assertUnauthorized();
        $this->getJson('/api/admin/analytics/insights')->assertUnauthorized();
    }

    public function test_search_says_when_it_is_not_configured(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/admin/analytics/search')
            ->assertOk()->assertExactJson(['status' => 'not_configured']);
        $this->artisan('search-console:check')->assertFailed();
    }

    public function test_search_shows_queries_with_their_articles(): void
    {
        $this->connect();
        $blog = $this->blog('ラーメン');
        $draft = $this->blog('秘密の下書き', ['published_at' => null]);
        $url = "https://dopa-log.com/blogs/{$blog->id}";
        $this->fakeGoogle(
            [
                $this->row(['ラーメン 並ぶ', $url], 1, 10, 4),
                $this->row(['ラーメン 並ぶ', "{$url}/"], 1, 30, 8),
                $this->row(['ドパログ', 'https://dopa-log.com/'], 5, 100, 1),
                $this->row(['ラーメン 並ぶ', "https://dopa-log.com/blogs/{$draft->id}"], 0, 5, 9),
            ],
            [$this->row([$url], 2, 50, 7)],
            [$this->row([$url], 1, 3, 2), $this->row(['https://dopa-log.com/about'], 0, 2, 2)],
        );

        $user = User::factory()->create();
        $response = $this->actingAs($user)->getJson('/api/admin/analytics/search?days=7')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('has_ai', true)
            ->assertJsonPath('queries.0.query', 'ドパログ')
            ->assertJsonPath('queries.0.pages.0', ['path' => '/', 'clicks' => 5, 'impressions' => 100, 'position' => 1, 'blog_id' => null, 'title' => null])
            ->assertJsonPath('queries.1.impressions', 45)
            ->assertJsonPath('queries.1.position', 7.2)
            ->assertJsonPath('queries.1.pages.0', ['path' => "/blogs/{$blog->id}", 'clicks' => 2, 'impressions' => 40, 'position' => 7, 'blog_id' => $blog->id, 'title' => 'ラーメン'])
            ->assertJsonPath('pages.0.ai_impressions', 3)
            ->assertJsonPath('pages.1', ['path' => '/about', 'clicks' => 0, 'impressions' => 0, 'position' => null, 'ai_clicks' => 0, 'ai_impressions' => 2, 'blog_id' => null, 'title' => null]);
        $this->assertStringNotContainsString('秘密の下書き', json_encode($response->json(), JSON_UNESCAPED_UNICODE));

        // 鍵で正しく署名できている
        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'oauth2')) {
                return false;
            }
            [$header, $claims, $signature] = explode('.', $request['assertion']);
            $decode = fn ($value) => base64_decode(strtr($value, '-_', '+/'));

            return openssl_verify("{$header}.{$claims}", $decode($signature), $this->publicKey, OPENSSL_ALGO_SHA256) === 1
                && json_decode($decode($claims), true)['iss'] === 'reader@example.com';
        });
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/sites/sc-domain%3Adopa-log.com/searchAnalytics/query'));

        // 2回目はGoogleに問い合わせない
        Http::assertSentCount(4);
        $this->getJson('/api/admin/analytics/search?days=7')->assertOk()->assertJsonPath('status', 'ok');
        Http::assertSentCount(4);
        $this->artisan('search-console:check')->assertSuccessful();
    }

    public function test_search_reports_google_errors(): void
    {
        $this->connect();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'token']),
            'www.googleapis.com/*' => Http::response(['error' => ['message' => 'no permission']], 403),
        ]);

        $this->actingAs(User::factory()->create())->getJson('/api/admin/analytics/search')
            ->assertOk()->assertExactJson(['status' => 'forbidden']);
        $this->artisan('search-console:check')->assertFailed();
    }

    public function test_search_works_without_ai_numbers(): void
    {
        $this->connect();
        $this->fakeGoogle([], [], null);
        $this->actingAs(User::factory()->create())->getJson('/api/admin/analytics/search')
            ->assertOk()->assertExactJson(['status' => 'ok', 'has_ai' => false, 'queries' => [], 'pages' => []]);
    }

    public function test_analytics_groups_search_and_ai_views_by_category(): void
    {
        $category = Category::create(['name' => 'グルメ', 'color' => '#ffffff']);
        $ramen = $this->blog('ラーメン', ['category_id' => $category->id]);
        $diary = $this->blog('日記');
        foreach (['www.google.com', 'search.yahoo.co.jp', 'www.google.co.jp', 'chatgpt.com', 'mail.google.com'] as $referrer) {
            $this->addView($ramen, $referrer);
        }
        $this->addView($diary, 'gemini.google.com');
        $this->addView($diary, null);

        $this->actingAs(User::factory()->create())->getJson('/api/admin/analytics')
            ->assertOk()
            ->assertJsonPath('categories', [
                ['name' => 'グルメ', 'blogs' => 1, 'views' => 5, 'search_views' => 3, 'ai_views' => 1],
                ['name' => 'カテゴリなし', 'blogs' => 1, 'views' => 2, 'search_views' => 0, 'ai_views' => 1],
            ])
            ->assertJsonPath('blogs.0', ['id' => $ramen->id, 'title' => 'ラーメン', 'period_views' => 5, 'comments_count' => 0, 'favorites_count' => 0]);
    }

    public function test_insights_are_made_once_a_day_from_public_articles(): void
    {
        $category = Category::create(['name' => 'グルメ', 'color' => '#ffffff']);
        $blogs = collect(['ラーメン', 'カフェ', '映画'])->map(fn ($title) => $this->blog($title, ['category_id' => $category->id]));
        $draft = $this->blog('秘密の下書き', ['published_at' => null]);
        $blogs->push($draft)->each(fn ($blog) => $this->addView($blog, 'www.google.com'));
        AiFetch::create(['bot' => 'ChatGPT-User', 'path' => "/blogs/{$blogs[1]->id}", 'blog_id' => $blogs[1]->id, 'fetched_at' => now()]);
        $this->fakeGemini($this->insights());

        $this->actingAs(User::factory()->create())->getJson('/api/admin/analytics/insights')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('trends', [['title' => 'ラーメン', 'description' => '多い', 'blogs' => [['id' => $blogs[0]->id, 'title' => 'ラーメン']]]])
            ->assertJsonPath('ideas', [['title' => '案', 'reason' => '理由', 'points' => ['a', 'b']]]);
        Http::assertSent(fn (Request $request) => str_contains($request->body(), 'AIが回答のために開いた回数')
            || str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'AIが回答のために開いた回数'));
        Http::assertSent(fn (Request $request) => str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'グルメ'));
        Http::assertNotSent(fn (Request $request) => str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '秘密の下書き'));

        $blogs[0]->update(['published_at' => null]);
        $this->getJson('/api/admin/analytics/insights')->assertOk()->assertJsonPath('trends.0.blogs', []);
        Http::assertSentCount(1);
    }

    public function test_insights_wait_until_there_is_enough_data(): void
    {
        $this->addView($this->blog('ラーメン'), 'www.google.com');
        $this->actingAs(User::factory()->create())->getJson('/api/admin/analytics/insights')
            ->assertOk()->assertExactJson(['status' => 'not_enough']);
    }

    public function test_insights_report_broken_ai_answers(): void
    {
        collect(range(1, 3))->each(fn ($i) => $this->addView($this->blog("記事{$i}"), 'www.google.com'));
        $this->fakeGemini(['trends' => 'こわれた返事']);
        $this->actingAs(User::factory()->create())->getJson('/api/admin/analytics/insights')
            ->assertOk()->assertExactJson(['status' => 'error']);
    }
}
