<?php

namespace Tests\Feature;

use App\Models\DopaTalk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DopaTalkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function fakeGemini(?array $talk = null): void
    {
        $talk ??= [
            'messages' => array_map(fn ($i) => ['speaker' => $i % 2 ? 'B' : 'A', 'text' => "セリフ{$i}"], range(0, 11)),
            'conclusion' => '替え玉は消える',
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($talk)]]]]],
        ])]);
    }

    private function writer(string $name = '書き手', array $attributes = []): User
    {
        $user = User::factory()->create(['name' => $name, ...$attributes])->fresh();
        $user->blogs()->create(['title' => "{$name}の記事", 'content' => '<p>公開の本文</p>', 'published_at' => now()]);
        $user->blogs()->create(['title' => '秘密の下書き', 'content' => '下書きの本文']);

        return $user;
    }

    private function talk(User $from, User $to)
    {
        return $this->actingAs($from)->postJson("/api/users/{$to->id}/dopa-talk");
    }

    public function test_a_talk_is_saved_notified_and_public(): void
    {
        $this->fakeGemini();
        [$a, $b] = [$this->writer('たろう'), $this->writer('はなこ')];

        $id = $this->talk($a, $b)->assertCreated()
            ->assertJsonPath('starter.name', 'たろう')
            ->assertJsonPath('messages.1', ['speaker' => 'partner', 'text' => 'セリフ1'])
            ->assertJsonCount(2, 'topics')
            ->json('id');

        $this->assertSame("/dopa-talks/{$id}", $b->notifications()->first()->data['url']);
        $this->assertSame(0, $a->notifications()->count());

        auth()->forgetGuards();
        $this->getJson("/api/dopa-talks/{$id}")->assertOk()->assertJsonMissingPath('starter.email');
        $this->getJson('/api/dopa-talks')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/users/{$b->id}/profile")
            ->assertJsonPath('can_dopa_talk', true)
            ->assertJsonPath('dopa_talks.0.with', 'たろう');
    }

    public function test_only_public_material_is_sent_to_gemini(): void
    {
        $this->fakeGemini();
        [$a, $b] = [$this->writer('たろう'), $this->writer('はなこ')];
        // 名前がタイトルに入らない記事だけにする
        $a->blogs()->published()->update(['title' => 'ラーメン']);
        $b->blogs()->published()->update(['title' => 'Nuxt']);
        $a->dopa()->create(['name' => 'ひみつの名前', 'stage' => 'egg', 'type' => 'normal', 'level' => 1, 'experience' => 0]);

        $this->talk($a, $b)->assertCreated();

        Http::assertSent(function (Request $request) use ($a) {
            $prompt = $request['contents'][0]['parts'][0]['text'];
            $this->assertStringContainsString('公開の本文', $prompt);
            foreach (['下書き', 'たろう', 'はなこ', 'ひみつの名前', $a->email] as $secret) {
                $this->assertStringNotContainsString($secret, $prompt);
            }

            return true;
        });
    }

    public function test_it_refuses_when_someone_cannot_talk(): void
    {
        Http::fake();
        $a = $this->writer();
        $noBlogs = User::factory()->create()->fresh();
        $optedOut = $this->writer('不参加', ['allow_dopa_talks' => false]);

        $this->postJson("/api/users/{$a->id}/dopa-talk")->assertUnauthorized();
        $this->talk($a, $a)->assertUnprocessable();
        $this->talk($a, $noBlogs)->assertUnprocessable();
        $this->talk($noBlogs, $a)->assertUnprocessable();
        $this->talk($a, $optedOut)->assertUnprocessable();
        $this->talk($optedOut, $a)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_daily_limits_count_deleted_talks(): void
    {
        $this->fakeGemini();
        $a = $this->writer();
        $others = array_map(fn ($i) => $this->writer("相手{$i}"), range(1, 4));

        $id = $this->talk($a, $others[0])->assertCreated()->json('id');
        $this->actingAs($a)->deleteJson("/api/dopa-talks/{$id}")->assertNoContent();
        $this->talk($a, $others[0])->assertTooManyRequests();
        $this->talk($others[0], $a)->assertTooManyRequests(); // 逆向きでも同じ組み合わせ
        $this->talk($a, $others[1])->assertCreated();
        $this->talk($a, $others[2])->assertCreated();
        $this->travel(2)->minutes(); // 連打防止の制限を避ける
        $this->talk($a, $others[3])->assertTooManyRequests()->assertJsonPath('message', '今日はもう3回話しました。また明日!');

        config(['services.gemini.dopa_talk_daily_limit' => 3]);
        $this->talk($others[1], $others[2])->assertTooManyRequests();

        $this->travel(1)->days();
        $this->talk($a, $others[0])->assertCreated();
    }

    public function test_both_people_can_erase_a_talk_but_others_cannot(): void
    {
        $this->fakeGemini();
        [$a, $b, $other] = [$this->writer(), $this->writer(), $this->writer()];
        $id = $this->talk($a, $b)->json('id');

        $this->actingAs($other)->deleteJson("/api/dopa-talks/{$id}")->assertForbidden();
        $this->actingAs($b)->deleteJson("/api/dopa-talks/{$id}")->assertNoContent();
        $this->getJson("/api/dopa-talks/{$id}")->assertNotFound();
        $this->assertSame([], DopaTalk::withTrashed()->find($id)->messages);
    }

    public function test_opting_out_hides_past_talks(): void
    {
        $this->fakeGemini();
        [$a, $b] = [$this->writer(), $this->writer()];
        $id = $this->talk($a, $b)->json('id');

        $this->actingAs($b)->patchJson('/api/user/profile-settings', ['allow_dopa_talks' => false])->assertOk();

        $this->getJson("/api/dopa-talks/{$id}")->assertNotFound();
        $this->getJson('/api/dopa-talks')->assertJsonCount(0, 'data');
        $this->getJson("/api/users/{$a->id}/profile")->assertJsonCount(0, 'dopa_talks');
        $this->getJson("/api/users/{$b->id}/profile")->assertJsonPath('can_dopa_talk', false);
    }

    public function test_broken_ai_output_is_not_saved(): void
    {
        $this->fakeGemini(['messages' => [['speaker' => 'A', 'text' => 'ひとりごと']], 'conclusion' => 'x']);

        $this->talk($this->writer(), $this->writer())->assertStatus(502);
        $this->assertDatabaseCount('dopa_talks', 0);
        $this->assertDatabaseCount('notifications', 0);
    }
}
