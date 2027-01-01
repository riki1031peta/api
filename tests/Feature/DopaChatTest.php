<?php

namespace Tests\Feature;

use App\Models\DopaChatMessage;
use App\Models\User;
use App\Services\DopaChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DopaChatTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        $this->user = User::factory()->create(['name' => 'ひみつ太郎'])->fresh();
    }

    private function fakeGemini(array $answer = []): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['reply' => 'おなかすいた', 'blog_id' => null, 'care' => false, ...$answer])]]]]],
        ])]);
    }

    private function blog(string $title, string $content = '<p>本文</p>', int $daysAgo = 0, ?User $user = null)
    {
        return ($user ?? $this->user)->blogs()->create(['title' => $title, 'content' => $content, 'published_at' => now()->subDays($daysAgo)]);
    }

    private function say(string $message)
    {
        return $this->actingAs($this->user)->postJson('/api/dopa/chat', ['message' => $message]);
    }

    public function test_login_is_required(): void
    {
        $this->getJson('/api/dopa/chat')->assertUnauthorized();
        $this->postJson('/api/dopa/chat', ['message' => 'やあ'])->assertUnauthorized();
    }

    public function test_the_dopa_replies_and_the_talk_is_kept_encrypted(): void
    {
        $blog = $this->blog('ラーメンの話');
        $this->fakeGemini(['blog_id' => $blog->id]);

        $this->say('やあ')->assertCreated()
            ->assertJsonPath('messages.0.text', 'やあ')
            ->assertJsonPath('messages.1.text', 'おなかすいた')
            ->assertJsonPath('messages.1.blog.title', 'ラーメンの話')
            ->assertJsonPath('remaining', 19);

        $this->getJson('/api/dopa/chat')->assertOk()
            ->assertJsonPath('read_blogs', 1)
            ->assertJsonPath('dopa.stage', 'egg')
            ->assertJsonPath('messages.1.from_dopa', true)
            ->assertJsonCount(2, 'messages');
        $this->assertStringNotContainsString('やあ', DB::table('dopa_chat_messages')->value('content'));

        // 下書きに戻した記事は出さない
        $blog->update(['published_at' => null]);
        $this->getJson('/api/dopa/chat')->assertJsonPath('messages.1.blog', null);

        // ほかの人には見えない
        $this->actingAs(User::factory()->create()->fresh())->getJson('/api/dopa/chat')->assertJsonCount(0, 'messages');
    }

    public function test_only_own_public_blogs_are_sent(): void
    {
        $this->blog('自分の記事');
        $this->user->blogs()->create(['title' => '秘密の下書き', 'content' => 'まだ']);
        $other = $this->blog('他人の記事', user: User::factory()->create());
        $this->fakeGemini(['blog_id' => $other->id]);

        // 自分の記事でないIDが返ってきても、リンクにしない
        $this->say('やあ')->assertCreated()->assertJsonPath('messages.1.blog', null);

        Http::assertSent(function (Request $request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('自分の記事', $body);
            foreach (['秘密の下書き', '他人の記事', 'ひみつ太郎', $this->user->email] as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }

            return true;
        });
    }

    public function test_related_blogs_are_recalled_in_detail(): void
    {
        $long = fn (string $word) => '<p>' . $word . str_repeat('。あいう', 100) . "おわり{$word}</p>";
        $this->blog('さいきんのこと', $long('散歩'), 0);
        $this->blog('べつのはなし', $long('掃除'), 1);
        $this->blog('むかしのはなし', $long('釣り堀'), 2);
        $this->fakeGemini();

        $this->say('釣り堀の話おぼえてる？')->assertCreated();

        Http::assertSent(function (Request $request) {
            $instruction = $request['systemInstruction']['parts'][0]['text'];
            $this->assertStringContainsString('おわり釣り堀', $instruction);
            $this->assertStringContainsString('おわり散歩', $instruction);
            $this->assertStringNotContainsString('おわり掃除', $instruction);

            return true;
        });
    }

    public function test_the_previous_talk_is_sent_as_history(): void
    {
        $this->fakeGemini();
        $this->say('ひとつめ')->assertCreated();
        $this->say('ふたつめ')->assertCreated();

        $last = Http::recorded()->last()[0];
        $this->assertSame(['user', 'model', 'user'], array_column($last['contents'], 'role'));
        $this->assertSame('ふたつめ', $last['contents'][2]['parts'][0]['text']);
    }

    public function test_daily_limit_survives_forgetting(): void
    {
        $this->fakeGemini();
        $this->say('やあ')->assertCreated();
        $this->deleteJson('/api/dopa/chat')->assertNoContent();
        $this->assertSame(0, DopaChatMessage::count());
        $this->getJson('/api/dopa/chat')->assertJsonPath('remaining', 19);

        $key = 'dopa-chat-count:' . now('Asia/Tokyo')->toDateString() . ":user:{$this->user->id}";
        Cache::put($key, DopaChatService::DAILY_LIMIT_PER_USER, 600);
        $this->say('まだ話したい')->assertStatus(429)->assertJsonPath('message', '今日はもう20回話しました。また明日!');
        Http::assertSentCount(1);

        // 日本時間で日付が変わると、また話せる
        $this->travel(1)->days();
        $this->say('おはよう')->assertCreated();
    }

    public function test_site_wide_limit(): void
    {
        config(['services.gemini.dopa_chat_daily_limit' => 1]);
        $this->fakeGemini();
        $this->say('やあ')->assertCreated();
        $this->say('やあ')->assertStatus(429);
    }

    public function test_failure_is_not_saved_or_counted(): void
    {
        Http::fake(['*' => Http::response(['candidates' => []])]);
        $this->say('やあ')->assertStatus(502);
        $this->getJson('/api/dopa/chat')->assertJsonCount(0, 'messages')->assertJsonPath('remaining', 20);
    }

    public function test_painful_words_always_get_a_reply_with_care(): void
    {
        Http::fake(['*' => Http::response(['candidates' => []])]);
        $this->say('もう消えたい')->assertCreated()->assertJsonPath('messages.1.care', true);

        // AIが気づいたときも出す
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeGemini(['care' => true]);
        $this->say('家で殴られる')->assertCreated()->assertJsonPath('messages.1.care', true);
    }

    public function test_old_messages_are_dropped_and_length_is_checked(): void
    {
        foreach (range(1, 100) as $i) {
            DopaChatMessage::create(['user_id' => $this->user->id, 'from_dopa' => false, 'content' => "m{$i}"]);
        }
        $this->fakeGemini();
        $this->say('やあ')->assertCreated();
        $this->assertSame(100, DopaChatMessage::count());
        $this->assertSame('m3', DopaChatMessage::orderBy('id')->first()->content);

        $this->say(str_repeat('あ', 301))->assertUnprocessable();
        $this->say('   ')->assertUnprocessable();
    }

    public function test_messages_are_deleted_with_the_account(): void
    {
        DopaChatMessage::create(['user_id' => $this->user->id, 'from_dopa' => false, 'content' => 'やあ']);
        $this->user->delete();
        $this->assertSame(0, DopaChatMessage::count());
    }
}
