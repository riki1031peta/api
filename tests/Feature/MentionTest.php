<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\User;
use App\Notifications\BlogCommented;
use App\Notifications\UserMentioned;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MentionTest extends TestCase
{
    use RefreshDatabase;

    private User $writer;

    private User $me;

    private Blog $blog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutDefer();
        Http::preventStrayRequests();
        Http::fake(['api.line.me/*' => Http::response([])]);
        Notification::fake();
        $this->writer = User::factory()->create(['name' => '書き手']);
        $this->me = User::factory()->create(['name' => 'わたし']);
        $this->blog = $this->writer->blogs()->create(['title' => '記事', 'content' => '<p>本文</p>', 'published_at' => now()]);
    }

    private function say(string $content, array $mentions, ?Blog $blog = null)
    {
        $id = ($blog ?? $this->blog)->id;

        return $this->actingAs($this->me)->postJson("/api/blogs/{$id}/comments", ['content' => $content, 'mentions' => $mentions]);
    }

    private function candidates(string $search = ''): array
    {
        return $this->actingAs($this->me)
            ->getJson("/api/blogs/{$this->blog->id}/mention-candidates?".http_build_query(['q' => $search]))
            ->assertOk()->json('*.name');
    }

    private function block(User $from, User $to): void
    {
        $from->blockedUsers()->attach($to);
    }

    public function test_candidates_include_everyone_except_blocked_people(): void
    {
        $this->getJson("/api/blogs/{$this->blog->id}/mention-candidates")->assertUnauthorized();

        User::factory()->create(['name' => 'Aya_100%']);
        User::factory()->create(['name' => 'AI', 'email' => 'ai@dopa-log.com']);
        $this->block($this->me, User::factory()->create(['name' => 'A自分がブロック']));
        $this->block(User::factory()->create(['name' => 'A相手がブロック']), $this->me);

        // 記事を書いた人が先。自分は出ない
        $this->assertSame(['書き手', 'Aya_100%'], $this->candidates());
        $this->assertSame(['Aya_100%'], $this->candidates('aya'));
        $this->assertSame(['Aya_100%'], $this->candidates('0%'));
        $this->assertSame([], $this->candidates('%a'));

        $keys = $this->getJson("/api/blogs/{$this->blog->id}/mention-candidates")->json('0');
        $this->assertSame(['id', 'name', 'icon'], array_keys($keys));
    }

    public function test_mentioned_people_are_notified_once(): void
    {
        $friend = User::factory()->create(['name' => '友だち', 'line_user_id' => 'line-friend']);
        $erased = User::factory()->create(['name' => '消した人']);
        $blocker = User::factory()->create(['name' => 'ブロックした人']);
        $this->block($blocker, $this->me);

        $this->say('@友だち @書き手 @ブロックした人 見て！', [$friend->id, $friend->id, $this->writer->id, $erased->id, $blocker->id])
            ->assertCreated()
            ->assertJsonCount(2, 'mentions')
            ->assertJsonFragment(['user_id' => $friend->id, 'name' => '友だち']);

        Notification::assertSentToTimes($friend, UserMentioned::class, 1);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['to'] === 'line-friend');
        // 書いた人には、コメントの通知だけが届く
        Notification::assertSentToTimes($this->writer, BlogCommented::class, 1);
        Notification::assertNotSentTo([$this->writer, $erased, $blocker], UserMentioned::class);

        // 名前を変えても、書いたときの名前で残る
        $friend->update(['name' => '新しい名前']);
        $this->getJson("/api/blogs/{$this->blog->id}/comments")->assertOk()
            ->assertJsonFragment(['user_id' => $friend->id, 'name' => '友だち']);
    }

    public function test_mentions_are_limited(): void
    {
        $this->say('多すぎ', range(1, 6))->assertUnprocessable();

        $friends = User::factory()->count(5)->sequence(fn ($s) => ['name' => "友{$s->index}"])->create();
        foreach (range(1, 7) as $i) {
            $this->say('@友0 @友1 @友2 @友3 @友4', $friends->pluck('id')->all())->assertCreated();
        }
        // コメントは書けるが、通知は1時間に30件まで
        Notification::assertSentTimes(UserMentioned::class, 30);
    }

    public function test_drafts_do_not_notify(): void
    {
        $friend = User::factory()->create(['name' => '友だち']);
        $draft = $this->me->blogs()->create(['title' => '下書き', 'content' => '']);
        $this->say('@友だち', [$friend->id], $draft)->assertCreated();
        Notification::assertNotSentTo($friend, UserMentioned::class);
    }
}
