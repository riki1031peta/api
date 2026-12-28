<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admins_can_see_analytics(): void
    {
        $this->getJson('/api/admin/analytics')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/admin/analytics')->assertForbidden();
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

        $this->actingAs($author)->getJson("/api/blogs/{$blog->id}/views/stats")
            ->assertOk()->assertJsonPath('total_views', 2);
    }
}
