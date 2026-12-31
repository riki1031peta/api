<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\Comment;
use App\Models\User;
use App\Notifications\CommentReplied;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CommentReplyTest extends TestCase
{
    use RefreshDatabase;

    private User $writer;

    private User $reader;

    private Blog $blog;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.line.me/*' => Http::response([])]);
        Notification::fake();
        $this->writer = User::factory()->create(['name' => '書き手']);
        $this->reader = User::factory()->create(['name' => '読む人']);
        $this->blog = $this->writer->blogs()->create(['title' => '記事', 'content' => '<p>本文</p>', 'published_at' => now()]);
    }

    private function say(User $user, string $content, ?int $parentId = null)
    {
        return $this->actingAs($user)->postJson("/api/blogs/{$this->blog->id}/comments", ['content' => $content, 'parent_id' => $parentId]);
    }

    public function test_replies_can_be_answered_in_the_same_thread(): void
    {
        $root = $this->say($this->reader, 'コメント')->assertCreated()->json('id');
        $reply = $this->say($this->writer, '返信', $root)->assertCreated()->assertJsonPath('reply_to', null)->json('id');
        $third = User::factory()->create(['name' => '三人目']);

        $answer = $this->say($third, '返信への返信', $reply)->assertCreated()
            ->assertJsonPath('parent_id', $root)
            ->assertJsonPath('reply_to.user', ['id' => $this->writer->id, 'name' => '書き手'])
            ->json('id');

        // 知らせるのは、会話を始めた人ではなく、返信した相手
        Notification::assertSentToTimes($this->writer, CommentReplied::class, 1);
        Notification::assertSentToTimes($this->reader, CommentReplied::class, 1);

        $this->getJson("/api/blogs/{$this->blog->id}/comments")->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.reply_to', null)
            ->assertJsonPath('0.replies.*.id', [$reply, $answer])
            ->assertJsonPath('0.replies.1.reply_to.user', ['id' => $this->writer->id, 'name' => '書き手']);

        // 相手の返信が消えても、返信は残る
        Comment::find($reply)->delete();
        $this->getJson("/api/blogs/{$this->blog->id}/comments")
            ->assertJsonPath('0.replies.*.id', [$answer])
            ->assertJsonPath('0.replies.0.reply_to', null);
    }

    public function test_blocked_people_cannot_join_the_thread(): void
    {
        $root = $this->say($this->reader, 'コメント')->json('id');
        $reply = $this->say($this->writer, '返信', $root)->json('id');
        $blocked = User::factory()->create();
        $this->actingAs($this->reader)->postJson("/api/users/{$blocked->id}/block")->assertSuccessful();

        $this->say($blocked, '割り込み', $reply)->assertForbidden();
    }
}
