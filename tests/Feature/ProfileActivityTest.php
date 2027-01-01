<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\BlogView;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProfileActivityTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS = ['show_last_login', 'show_recent_views', 'show_favorite_author', 'show_recent_comments'];

    /** すべての項目を公開しているユーザー */
    private function openUser(): User
    {
        return User::factory()->create(array_fill_keys(self::SETTINGS, true));
    }

    private function blogOf(User $author, string $title = 'A', bool $published = true): Blog
    {
        return $author->blogs()->create(['title' => $title, 'content' => 'a', 'published_at' => $published ? now() : null]);
    }

    private function recordView(User $user, Blog $blog, int $minutesAgo): void
    {
        BlogView::create(['blog_id' => $blog->id, 'user_id' => $user->id, 'visitor_id' => (string) Str::uuid(), 'viewed_at' => now()->subMinutes($minutesAgo)]);
    }

    private function comment(User $user, Blog $blog, int $minutesAgo, ?int $parentId = null): int
    {
        $this->travel(-$minutesAgo)->minutes();
        $id = $user->comments()->create(['blog_id' => $blog->id, 'content' => 'c', 'parent_id' => $parentId])->id;
        $this->travelBack();

        return $id;
    }

    private function activity(User $user): array
    {
        return $this->getJson("/api/users/{$user->id}/profile")->assertOk()->json('activity');
    }

    public function test_recent_views_are_the_latest_ten_unique_published_blogs(): void
    {
        [$user, $author] = [$this->openUser(), User::factory()->create()];
        $blogs = collect(range(1, 12))->map(fn ($i) => $this->blogOf($author, "記事{$i}"));
        $blogs->each(fn ($blog, $i) => $this->recordView($user, $blog, 100 - $i));
        $this->recordView($user, $blogs[0], 1); // 最初の記事をもう一度見た
        $this->recordView($user, $this->blogOf($author, '下書き', false), 0);
        $this->recordView($user, $this->blogOf($user, '自分の記事'), 0);

        $this->assertSame(
            ['記事1', '記事12', '記事11', '記事10', '記事9', '記事8', '記事7', '記事6', '記事5', '記事4'],
            array_column($this->activity($user)['recent_views'], 'title')
        );
    }

    public function test_favorite_author_is_the_most_viewed_other_person(): void
    {
        [$user, $a, $b] = [$this->openUser(), ...User::factory(2)->create()];
        $own = $this->blogOf($user);
        $blogA = $this->blogOf($a);
        $this->recordView($user, $this->blogOf($b), 1);
        $this->recordView($user, $blogA, 20);
        $this->recordView($user, $blogA, 10);
        foreach (range(1, 5) as $i) {
            $this->recordView($user, $own, $i);
        }

        $this->assertSame(['id' => $a->id, 'name' => $a->name, 'icon' => null], $this->activity($user)['favorite_author']);
    }

    public function test_recent_comments_skip_replies_on_own_blogs(): void
    {
        [$user, $other] = [$this->openUser(), User::factory()->create()];
        $mine = $this->blogOf($user, '自分の記事');
        $mine2 = $this->blogOf($user, '自分の記事2');
        $theirs = $this->blogOf($other, '相手の記事');

        $parent = $this->comment($other, $mine, 50);
        $this->comment($user, $mine, 1, $parent);        // 除外
        $this->comment($user, $mine2, 30);               // 自分の記事への通常コメントは含む
        $theirParent = $this->comment($other, $theirs, 40);
        $this->comment($user, $theirs, 20, $theirParent); // 他人の記事での返信は含む
        $this->comment($user, $theirs, 10);              // 同じ記事は1回だけ

        $this->assertSame(['相手の記事', '自分の記事2'], array_column($this->activity($user)['recent_comments'], 'title'));

        foreach (range(1, 6) as $i) {
            $this->comment($user, $this->blogOf($other, "x{$i}"), 0);
        }
        $this->assertCount(5, $this->activity($user)['recent_comments']);
    }

    public function test_login_time_is_recorded(): void
    {
        $user = $this->openUser();
        $this->assertNull($this->activity($user)['last_login_at']);

        $this->freezeSecond();
        $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk();

        $this->assertEquals(now(), $user->fresh()->last_login_at);
        $this->assertNotNull($this->activity($user)['last_login_at']);
    }

    public function test_everything_is_off_by_default_and_each_item_can_be_shown(): void
    {
        [$user, $other] = User::factory(2)->create();
        $user->forceFill(['last_login_at' => now()])->save();
        $blog = $this->blogOf($other);
        $this->recordView($user, $blog, 1);
        $this->comment($user, $blog, 1);

        $this->patchJson('/api/user/profile-settings', ['show_last_login' => false])->assertUnauthorized();

        foreach (['last_login_at', 'recent_views', 'favorite_author', 'recent_comments'] as $i => $key) {
            $this->assertNull($this->activity($user)[$key]);
            $this->actingAs($user->fresh())
                ->patchJson('/api/user/profile-settings', [self::SETTINGS[$i] => true])
                ->assertOk()
                ->assertJsonPath(self::SETTINGS[$i], true);
            $this->assertNotEmpty($this->activity($user)[$key]);
        }

        $this->patchJson('/api/user/profile-settings', ['show_last_login' => 'abc'])->assertUnprocessable();
    }

    public function test_existing_users_are_turned_off_but_dopa_talks_are_kept(): void
    {
        $user = $this->openUser();
        $migration = require database_path('migrations/2026_12_30_000000_turn_off_profile_activity_by_default.php');

        $migration->down();
        $this->assertTrue(User::factory()->create()->fresh()->show_recent_views);

        $migration->up();
        foreach ([$user, User::factory()->create()] as $target) {
            foreach (self::SETTINGS as $setting) {
                $this->assertFalse($target->fresh()->$setting);
            }
            $this->assertTrue($target->fresh()->allow_dopa_talks);
        }
    }

    public function test_settings_and_login_time_do_not_leak_from_other_endpoints(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['last_login_at' => now()])->save();
        $blog = $this->blogOf($user);

        foreach (['/api/users', "/api/users/{$user->id}", '/api/blogs', "/api/blogs/{$blog->id}"] as $url) {
            $body = $this->getJson($url)->assertOk()->content();
            foreach (['last_login_at', ...self::SETTINGS] as $field) {
                $this->assertStringNotContainsString($field, $body);
            }
        }
    }

    public function test_only_admin_can_see_everyones_last_login_in_user_list(): void
    {
        $this->freezeSecond();
        // 本人がプロフィールで非公開にしていても、管理者には見える
        $user = User::factory()->create();
        $user->forceFill(['last_login_at' => now(), 'show_last_login' => false])->save();
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();

        $this->actingAs($user)->getJson('/api/users')->assertOk()->assertJsonMissingPath('0.last_login_at');

        $users = collect($this->actingAs($admin)->getJson('/api/users')->assertOk()->json())->keyBy('id');
        $this->assertEquals(now(), \Illuminate\Support\Carbon::parse($users[$user->id]['last_login_at']));
        $this->assertArrayHasKey('last_login_at', $users[$admin->id]);
        $this->assertNull($users[$admin->id]['last_login_at']);
    }
}
