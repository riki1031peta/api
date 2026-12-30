<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\Comment;
use App\Models\DopaTalk;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SafetyTest extends TestCase
{
    use RefreshDatabase;

    private const IMAGE_A = 'blogs/content/11111111-1111-1111-1111-111111111111.webp';

    private const IMAGE_B = 'blogs/content/22222222-2222-2222-2222-222222222222.webp';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.line.me/*' => Http::response([])]);
        Storage::fake('public');
        $this->withHeader('Origin', 'http://localhost');
    }

    private function writer(string $name = '書き手', array $attributes = []): User
    {
        $user = User::factory()->create(['name' => $name, ...$attributes])->fresh();
        $user->blogs()->create(['title' => "{$name}の記事", 'content' => '<p>本文</p>', 'author' => $name, 'published_at' => now()]);

        return $user;
    }

    private function talk(User $a, User $b): DopaTalk
    {
        return DopaTalk::create([
            'starter_id' => $a->id, 'partner_id' => $b->id,
            'starter_stage' => 'egg', 'starter_type' => 'normal', 'partner_stage' => 'egg', 'partner_type' => 'normal',
            'messages' => [['speaker' => 'starter', 'text' => 'やあ']], 'conclusion' => '結論',
        ]);
    }

    private function report(User $user, string $type, int $id, array $extra = [])
    {
        return $this->actingAs($user)->postJson('/api/reports', [
            'target_type' => $type, 'target_id' => $id, 'reason' => 'spam', ...$extra,
        ]);
    }

    public function test_every_kind_of_content_can_be_reported(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $writer = $this->writer();
        $reader = User::factory()->create();
        $blog = $writer->blogs()->first();
        $comment = Comment::create(['blog_id' => $blog->id, 'user_id' => $writer->id, 'content' => 'ひどいコメント']);
        $talk = $this->talk($writer, $this->writer('相手'));

        $this->report($reader, 'blog', $blog->id)->assertCreated();
        $this->report($reader, 'comment', $comment->id, ['reason' => 'harassment', 'detail' => '困っています'])->assertCreated();
        $this->report($reader, 'user', $writer->id)->assertCreated();
        $this->report($reader, 'dopa_talk', $talk->id)->assertCreated();

        $this->assertSame(4, $admin->notifications()->count());
        $this->assertSame(0, $writer->notifications()->count());

        $comment->delete();
        $rows = collect($this->actingAs($admin)->getJson('/api/admin/reports')->assertOk()->json('data'))->keyBy('target_type');
        $this->assertCount(4, $rows);
        $this->assertSame('ひどいコメント', $rows['comment']['snapshot']);
        $this->assertFalse($rows['comment']['target_exists']);
        $this->assertTrue($rows['blog']['target_exists']);
        $this->assertTrue($rows['dopa_talk']['target_exists']);
        $this->assertSame("/blogs/{$blog->id}", $rows['comment']['url']);
        $this->assertSame($writer->id, $rows['blog']['target_user']['id']);
        $this->assertArrayNotHasKey('email', $rows['blog']['target_user']);
    }

    public function test_reports_are_validated_and_not_duplicated(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $writer = $this->writer();
        $reader = User::factory()->create();
        $blog = $writer->blogs()->first();
        $draft = $writer->blogs()->create(['title' => '下書き', 'content' => '']);

        $this->postJson('/api/reports', [])->assertUnauthorized();
        $this->report($writer, 'blog', $blog->id)->assertStatus(422);
        $this->report($reader, 'blog', $draft->id)->assertNotFound();
        $this->report($reader, 'blog', 9999)->assertNotFound();
        $this->report($reader, 'category', 1)->assertStatus(422);
        $this->report($reader, 'blog', $blog->id, ['reason' => 'なんとなく'])->assertStatus(422);

        $this->report($reader, 'blog', $blog->id)->assertCreated();
        Report::query()->update(['handled_at' => now()]);
        $this->report($reader, 'blog', $blog->id, ['reason' => 'sexual'])->assertCreated();

        $report = Report::sole();
        $this->assertSame('sexual', $report->reason);
        $this->assertNull($report->handled_at);
        $this->assertSame(1, $admin->notifications()->count());
    }

    public function test_only_admins_can_handle_reports(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $reader = User::factory()->create();
        $this->report($reader, 'user', $this->writer()->id);
        $id = Report::sole()->id;

        $this->actingAs($reader)->getJson('/api/admin/reports')->assertForbidden();
        $this->actingAs($reader)->patchJson("/api/admin/reports/{$id}", ['handled' => true])->assertForbidden();

        $this->actingAs($admin)->patchJson("/api/admin/reports/{$id}", ['handled' => true])->assertNoContent();
        $this->getJson('/api/admin/reports')->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/reports?handled=1')->assertJsonCount(1, 'data');
    }

    public function test_blocking_can_be_turned_on_and_off(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($me)->postJson("/api/users/{$other->id}/block")->assertNoContent();
        $this->postJson("/api/users/{$other->id}/block")->assertNoContent();
        $this->postJson("/api/users/{$me->id}/block")->assertStatus(422);
        $this->getJson('/api/user')->assertJsonPath('blocked_user_ids', [$other->id]);
        $this->getJson('/api/user/blocks')->assertExactJson([['id' => $other->id, 'name' => $other->name, 'icon' => null]]);

        // 相手には知らせない
        $this->assertSame(0, $other->notifications()->count());
        $this->actingAs($other)->getJson('/api/user')->assertJsonPath('blocked_user_ids', []);

        $this->actingAs($me)->deleteJson("/api/users/{$other->id}/block")->assertNoContent();
        $this->getJson('/api/user/blocks')->assertExactJson([]);
    }

    public function test_blocked_people_cannot_reach_each_other(): void
    {
        $me = $this->writer('わたし');
        $other = $this->writer('相手');
        $third = $this->writer('第三者');
        $myBlog = $me->blogs()->first();
        $thirdBlog = $third->blogs()->first();
        $myComment = Comment::create(['blog_id' => $thirdBlog->id, 'user_id' => $me->id, 'content' => 'こんにちは']);
        $me->blockedUsers()->attach($other);

        $this->actingAs($other)->postJson("/api/blogs/{$myBlog->id}/comments", ['content' => 'a'])->assertForbidden();
        $this->postJson("/api/blogs/{$thirdBlog->id}/comments", ['content' => 'a', 'parent_id' => $myComment->id])->assertForbidden();
        $this->postJson("/api/blogs/{$myBlog->id}/favorite")->assertForbidden();
        $this->postJson("/api/users/{$me->id}/dopa-talk")->assertStatus(422)
            ->assertJsonPath('message', 'このドパは会話に参加していません。');
        $this->postJson("/api/blogs/{$thirdBlog->id}/comments", ['content' => 'a'])->assertCreated();

        $this->actingAs($me)->postJson("/api/blogs/{$other->blogs()->first()->id}/favorite")->assertForbidden();
        $this->assertSame(0, $me->notifications()->count());
        $this->assertSame(0, $other->notifications()->count());
    }

    public function test_line_and_ai_recommendations_skip_blocked_people(): void
    {
        config(['services.line.channel_access_token' => 'token']);
        $me = User::factory()->create(['line_user_id' => 'U-me']);
        User::factory()->create(['line_user_id' => 'U-friend']);
        $other = $this->writer('相手');
        $guest = Blog::create(['title' => 'ゲストの記事', 'content' => '本文', 'published_at' => now()]);
        $me->blockedUsers()->attach($other);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['blog_id' => $other->blogs()->first()->id, 'message' => 'これ'])]]]]],
        ])]);

        $this->actingAs($other)->postJson('/api/blogs', ['title' => '新しい記事', 'content' => '本文'])->assertCreated();
        $sent = Http::recorded(fn ($request) => str_contains($request->url(), 'line.me'))->map(fn ($pair) => $pair[0]->body())->implode(' ');
        $this->assertStringContainsString('U-friend', $sent);
        $this->assertStringNotContainsString('U-me', $sent);

        $this->actingAs($me)->postJson('/api/ai/recommend', ['message' => '暇'])->assertStatus(422);
        Http::assertSent(fn ($request) => str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), $guest->title));
    }

    /** 退会する人と、残る人 */
    private function leavingUser(): array
    {
        $leaver = $this->writer('やめる人', ['icon' => 'users/icons/me.webp', 'remember_token' => 'abc']);
        $stayer = $this->writer('残る人');
        $blog = $leaver->blogs()->first();
        $blog->update(['thumbnail' => 'blogs/thumb.webp', 'content' => '<img src="https://x/storage/' . self::IMAGE_A . '"><img src="https://x/storage/' . self::IMAGE_B . '">']);
        $draft = $leaver->blogs()->create(['title' => '下書き', 'content' => '', 'thumbnail' => 'blogs/draft.webp']);
        // ほかの人の記事でも使われている画像
        $stayer->blogs()->first()->update(['content' => '<img src="https://x/storage/' . self::IMAGE_B . '">']);

        foreach (['users/icons/me.webp', 'blogs/thumb.webp', 'blogs/draft.webp', self::IMAGE_A, self::IMAGE_B] as $file) {
            Storage::disk('public')->put($file, 'x');
        }

        $this->talk($leaver, $stayer);
        $this->actingAs($leaver)->postJson("/api/blogs/{$stayer->blogs()->first()->id}/comments", ['content' => 'やめる人のコメント'])->assertCreated();
        $this->actingAs($stayer)->postJson("/api/blogs/{$blog->id}/comments", ['content' => '残る人のコメント'])->assertCreated();
        $this->report($stayer, 'user', $leaver->id)->assertCreated();
        DB::table('sessions')->insert(['id' => 'phone', 'user_id' => $leaver->id, 'payload' => '', 'last_activity' => time()]);

        return [$leaver, $stayer, $blog, $draft];
    }

    private function leave(User $user, bool $keep, string $password = 'password')
    {
        // 前のリクエストで確認したログイン状態を忘れさせる
        Auth::forgetGuards();

        return $this->actingAs($user, 'web')->deleteJson('/api/user', ['password' => $password, 'keep_blogs' => $keep]);
    }

    private function assertAccountIsGone(User $leaver, User $stayer): void
    {
        $this->assertModelMissing($leaver);
        $this->assertDatabaseMissing('users', ['email' => $leaver->email]);
        $this->assertDatabaseMissing('comments', ['content' => 'やめる人のコメント']);
        $this->assertDatabaseCount('dopa_talks', 0);
        $this->assertDatabaseMissing('sessions', ['user_id' => $leaver->id]);
        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $leaver->id]);
        $this->assertStringNotContainsString('やめる人', json_encode($stayer->notifications->pluck('data'), JSON_UNESCAPED_UNICODE));
        $this->assertNull(Report::sole()->target_user_id);
        Storage::disk('public')->assertMissing(['users/icons/me.webp', 'blogs/draft.webp']);
        Storage::disk('public')->assertExists(self::IMAGE_B);
        $this->assertGuest('web');
    }

    public function test_leaving_can_keep_articles_as_a_guest(): void
    {
        [$leaver, $stayer, $blog, $draft] = $this->leavingUser();
        $updatedAt = $blog->fresh()->updated_at;
        $this->travel(1)->days();

        $this->leave($leaver, true)->assertNoContent();

        $this->assertAccountIsGone($leaver, $stayer);
        $this->assertModelMissing($draft);
        $this->assertDatabaseHas('comments', ['content' => '残る人のコメント']);
        Storage::disk('public')->assertExists(['blogs/thumb.webp', self::IMAGE_A]);
        $this->assertEquals($updatedAt, $blog->fresh()->updated_at);
        $this->getJson("/api/blogs/{$blog->id}")->assertOk()
            ->assertJsonPath('author', 'ゲスト')->assertJsonPath('user', null);

        // 残った記事には、これまでどおりコメントできる
        $this->actingAs($stayer)->postJson("/api/blogs/{$blog->id}/comments", ['content' => 'また読んだ'])->assertCreated();
        $this->postJson("/api/blogs/{$blog->id}/favorite")->assertCreated();
        $this->deleteJson("/api/blogs/{$blog->id}")->assertForbidden();
    }

    public function test_leaving_can_delete_articles(): void
    {
        [$leaver, $stayer, $blog, $draft] = $this->leavingUser();

        $this->leave($leaver, false)->assertNoContent();

        $this->assertAccountIsGone($leaver, $stayer);
        $this->assertModelMissing($blog);
        $this->assertModelMissing($draft);
        $this->assertDatabaseMissing('comments', ['content' => '残る人のコメント']);
        Storage::disk('public')->assertMissing(['blogs/thumb.webp', self::IMAGE_A]);
        $this->assertModelExists($stayer->blogs()->first());
    }

    public function test_leaving_needs_the_password_and_another_admin(): void
    {
        $user = $this->writer();
        $this->deleteJson('/api/user', ['password' => 'password', 'keep_blogs' => true])->assertUnauthorized();
        $this->leave($user, true, 'まちがい')->assertStatus(422)->assertJsonPath('errors.password.0', 'パスワードが違います。');
        $this->assertModelExists($user);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->leave($admin, true)->assertStatus(422)->assertJsonPath('message', '管理者が1人だけのため、退会できません。');
        $this->assertModelExists($admin);

        User::factory()->create(['role' => 'admin']);
        $this->leave($admin, true)->assertNoContent();
        $this->assertModelMissing($admin);
    }

    public function test_an_account_deleted_by_an_admin_leaves_articles_as_a_guest(): void
    {
        $writer = $this->writer();
        $blog = $writer->blogs()->first();

        $this->actingAs(User::factory()->create(['role' => 'admin']))->deleteJson("/api/users/{$writer->id}")->assertOk();

        $this->assertModelMissing($writer);
        $this->assertSame('ゲスト', $blog->fresh()->author);
    }
}
