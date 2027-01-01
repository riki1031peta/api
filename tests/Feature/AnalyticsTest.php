<?php

namespace Tests\Feature;

use App\Models\AiFetch;
use App\Models\BlogView;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_members_can_see_analytics_without_draft_titles(): void
    {
        $this->getJson('/api/admin/analytics')->assertUnauthorized();

        $draft = User::factory()->create()->blogs()->create(['title' => '下書き', 'content' => 'a']);
        BlogView::create(['blog_id' => $draft->id, 'visitor_id' => (string) Str::uuid(), 'referrer' => 'chatgpt.com', 'viewed_at' => now()]);
        AiFetch::create(['bot' => 'ChatGPT-User', 'path' => "/blogs/{$draft->id}", 'blog_id' => $draft->id, 'fetched_at' => now()]);

        $this->actingAs(User::factory()->create())->getJson('/api/admin/analytics')
            ->assertOk()
            ->assertJsonPath('total_views', 1)
            ->assertJsonCount(0, 'blogs')
            ->assertJsonPath('ai.visits.blogs', [])
            ->assertJsonPath('ai.fetches.pages.0.title', null);
    }

    public function test_it_summarises_views_by_japanese_date(): void
    {
        $author = User::factory()->create();
        $blog = $author->blogs()->create(['title' => 'A', 'content' => 'a', 'published_at' => now()]);
        $author->blogs()->create(['title' => '下書き', 'content' => 'b']);
        $visitor = (string) Str::uuid();

        // 日本時間では 12/27 23:30 と 12/28 00:30
        Carbon::setTestNow('2026-12-27 14:30:00');
        $this->postJson("/api/blogs/{$blog->id}/views", ['visitor_id' => $visitor, 'referrer' => 'www.google.com'])->assertNoContent();
        Carbon::setTestNow('2026-12-27 15:30:00');
        $this->postJson("/api/blogs/{$blog->id}/views", ['visitor_id' => $visitor])->assertNoContent();

        $admin = User::factory()->create(['role' => 'admin']);
        $response = $this->actingAs($admin)->getJson('/api/admin/analytics?days=7')
            ->assertOk()
            ->assertJsonCount(7, 'daily')
            ->assertJsonPath('daily.5', ['date' => '2026-12-27', 'views' => 1, 'visitors' => 1])
            ->assertJsonPath('daily.6', ['date' => '2026-12-28', 'views' => 1, 'visitors' => 1])
            ->assertJsonPath('total_views', 2)
            ->assertJsonPath('unique_visitors', 1)
            ->assertJsonCount(1, 'blogs')
            ->assertJsonPath('blogs.0.period_views', 2);
        $this->assertEqualsCanonicalizing(['www.google.com', '(unknown)'], array_column($response->json('referrers'), 'referrer'));

        $author->forceFill(['visitor_access' => 'own'])->save();
        $this->actingAs($author)->getJson("/api/blogs/{$blog->id}/views/stats")
            ->assertOk()->assertJsonPath('total_views', 2);
    }

    public function test_it_shows_visits_from_ai_services(): void
    {
        $blog = User::factory()->create()->blogs()->create(['title' => 'A', 'content' => 'a', 'published_at' => now()]);
        $visitor = (string) Str::uuid();
        $visits = [
            [$visitor, 'chatgpt.com'],
            [$visitor, 'chatgpt.com'],
            [(string) Str::uuid(), 'www.perplexity.ai'],
            [(string) Str::uuid(), 'www.google.com'],
            [(string) Str::uuid(), 'notclaude.ai'],
            [(string) Str::uuid(), null],
        ];
        foreach ($visits as [$id, $referrer]) {
            BlogView::create(['blog_id' => $blog->id, 'visitor_id' => $id, 'referrer' => $referrer, 'viewed_at' => now()]);
        }

        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/admin/analytics')
            ->assertOk()
            ->assertJsonPath('ai.visits', [
                'views' => 3,
                'visitors' => 2,
                'services' => [
                    ['service' => 'ChatGPT', 'views' => 2, 'visitors' => 1],
                    ['service' => 'Perplexity', 'views' => 1, 'visitors' => 1],
                ],
                'blogs' => [['id' => $blog->id, 'title' => 'A', 'views' => 3]],
            ])
            ->assertJsonPath('ai.fetches', ['answer' => 0, 'services' => [], 'pages' => []]);
    }

    public function test_it_counts_ai_fetches_by_purpose(): void
    {
        $author = User::factory()->create();
        $blog = $author->blogs()->create(['title' => 'A', 'content' => 'a', 'published_at' => now()]);
        $draft = $author->blogs()->create(['title' => '下書き', 'content' => 'b']);

        Carbon::setTestNow(now()->subDays(40));
        $this->postJson('/api/ai-fetches', ['bot' => 'ChatGPT-User', 'path' => '/about'])->assertNoContent();
        Carbon::setTestNow();
        $fetches = [
            ['ChatGPT-User', "/blogs/{$blog->id}"],
            ['ChatGPT-User', "/blogs/{$blog->id}"],
            ['GPTBot', '/about'],
            ['Claude-User', "/blogs/{$draft->id}"],
            ['PerplexityBot', '/'],
        ];
        foreach ($fetches as [$bot, $path]) {
            $this->postJson('/api/ai-fetches', ['bot' => $bot, 'path' => $path])->assertNoContent();
        }
        $this->postJson('/api/ai-fetches', ['bot' => 'Unknown', 'path' => '/'])->assertUnprocessable();
        $this->postJson('/api/ai-fetches', ['bot' => 'GPTBot', 'path' => 'about'])->assertUnprocessable();

        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/admin/analytics')
            ->assertOk()
            ->assertJsonPath('ai.fetches', [
                'answer' => 3,
                'services' => [
                    ['service' => 'ChatGPT', 'answer' => 2, 'search' => 0, 'training' => 1],
                    ['service' => 'Claude', 'answer' => 1, 'search' => 0, 'training' => 0],
                    ['service' => 'Perplexity', 'answer' => 0, 'search' => 1, 'training' => 0],
                ],
                'pages' => [
                    ['path' => "/blogs/{$blog->id}", 'title' => 'A', 'count' => 2],
                    ['path' => "/blogs/{$draft->id}", 'title' => null, 'count' => 1],
                ],
            ]);

        $blog->delete();
        $this->assertDatabaseCount('ai_fetches', 6);
    }
}
