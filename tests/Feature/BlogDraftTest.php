<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\User;
use App\Services\GeminiService;
use App\Services\LineMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class BlogDraftTest extends TestCase
{
    use RefreshDatabase;

    private function draftOf(User $user): Blog
    {
        return $user->blogs()->create(['title' => '下書き', 'content' => '秘密']);
    }

    private function expectAnnouncements(int $times): void
    {
        User::factory()->create(['line_user_id' => 'line-1']);
        $this->mock(LineMessageService::class, fn (MockInterface $m) => $m->shouldReceive('send')->times($times)->andReturn(true));
        $this->mock(GeminiService::class, fn (MockInterface $m) => $m->shouldReceive('commentOnBlog')->times($times)->andReturn('AI'));
    }

    public function test_saving_a_draft_does_not_announce_it(): void
    {
        $this->expectAnnouncements(0);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/api/blogs', ['title' => '書きかけ', 'draft' => 1])
            ->assertCreated()
            ->assertJsonPath('published_at', null);

        $this->assertNull($user->dopa);
        $this->getJson('/api/user/drafts')->assertOk()->assertJsonCount(1);
    }

    public function test_posting_without_draft_publishes_as_before(): void
    {
        $this->expectAnnouncements(1);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/blogs', ['title' => 'A'])->assertUnprocessable();
        $this->actingAs($user)->postJson('/api/blogs', ['title' => 'A', 'content' => 'B'])->assertCreated();

        $this->getJson('/api/blogs')->assertJsonCount(1);
        $this->assertSame(100, $user->dopa()->first()->experience);
    }

    public function test_draft_is_hidden_from_everyone_but_its_author(): void
    {
        $author = User::factory()->create();
        $draft = $this->draftOf($author);
        $others = [
            null,
            User::factory()->create(),
            User::factory()->create(['role' => 'admin']),
        ];

        foreach ($others as $other) {
            if ($other) {
                $this->actingAs($other);
            }
            $this->getJson('/api/blogs')->assertJsonCount(0);
            $this->getJson('/api/blogs?q=秘密')->assertJsonCount(0);
            $this->getJson('/api/sitemap-routes')->assertJsonCount(0);
            $this->getJson("/api/blogs/{$draft->id}")->assertNotFound();
            $this->putJson("/api/blogs/{$draft->id}", ['title' => 'x', 'content' => 'x'])->assertNotFound();
            $this->deleteJson("/api/blogs/{$draft->id}")->assertNotFound();
            if ($other) {
                $this->getJson('/api/user/drafts')->assertJsonCount(0);
                $this->getJson("/api/blogs/{$draft->id}/comments")->assertNotFound();
                $this->postJson("/api/blogs/{$draft->id}/favorite")->assertNotFound();
            }
        }

        $this->actingAs($author)->getJson("/api/blogs/{$draft->id}")->assertOk();
        $this->assertSame(0, (int) $draft->fresh()->views);
    }

    public function test_draft_is_announced_once_when_published(): void
    {
        $this->expectAnnouncements(1);
        $author = User::factory()->create();
        $draft = $this->draftOf($author);
        $url = "/api/blogs/{$draft->id}";
        $this->actingAs($author);

        $this->putJson($url, ['title' => '続き', 'draft' => 1])->assertOk();
        $this->putJson($url, ['title' => '続き', 'content' => 'x'])->assertOk();
        $this->assertTrue($draft->fresh()->isDraft());

        $this->putJson($url, ['title' => '完成', 'content' => '', 'draft' => 0])->assertUnprocessable();
        $this->putJson($url, ['title' => '完成', 'content' => '本文', 'draft' => 0])->assertOk();
        $publishedAt = $draft->fresh()->published_at;
        $this->assertNotNull($publishedAt);

        // 公開後の更新では再通知も非公開化もしない
        $this->travel(1)->hours();
        $this->putJson($url, ['title' => '修正', 'content' => '本文', 'draft' => 1])->assertOk();
        $this->assertEquals($publishedAt, $draft->fresh()->published_at);
    }
}
