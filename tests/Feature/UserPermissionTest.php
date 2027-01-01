<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserPermissionTest extends TestCase
{
    use RefreshDatabase;

    private const PRIVATE_FIELDS = ['email', 'email_verified_at', 'role', 'line_user_id'];

    private const NEW_USER = ['name' => 'n', 'email' => 'new@example.com', 'password' => 'password'];

    public function test_guests_cannot_change_users(): void
    {
        $user = User::factory()->create();

        $this->deleteJson("/api/users/{$user->id}")->assertUnauthorized();
        $this->putJson("/api/users/{$user->id}", ['name' => 'x', 'email' => 'x@example.com'])->assertUnauthorized();
        $this->postJson('/api/users', self::NEW_USER)->assertUnauthorized();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_only_admins_can_create_and_delete_users(): void
    {
        $user = User::factory()->create();
        $target = User::factory()->create();

        $this->actingAs($user);
        $this->deleteJson("/api/users/{$target->id}")->assertForbidden();
        $this->postJson('/api/users', self::NEW_USER)->assertForbidden();
        $this->assertModelExists($target);

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->deleteJson("/api/users/{$target->id}")->assertOk();
        $this->postJson('/api/users', self::NEW_USER)->assertCreated();
        $this->assertModelMissing($target);
    }

    public function test_private_fields_are_only_shown_to_self_and_admins(): void
    {
        $user = User::factory()->create(['line_user_id' => 'line-secret']);
        $blog = $user->blogs()->create(['title' => 'A', 'content' => 'a']);
        // 下書き機能のブランチと合わせても公開記事として扱われるようにする
        if (method_exists($blog, 'isDraft')) {
            $blog->update(['published_at' => now()]);
        }
        $comment = $blog->comments()->create(['user_id' => $user->id, 'content' => 'c']);
        $blog->comments()->create(['user_id' => $user->id, 'content' => 'r', 'parent_id' => $comment->id]);

        $urls = ['/api/users', "/api/users/{$user->id}", '/api/blogs', "/api/blogs/{$blog->id}"];
        foreach ($urls as $url) {
            $this->assertNoPrivateFields($this->getJson($url)->assertOk()->json());
        }

        $this->actingAs(User::factory()->create());
        foreach ([...$urls, "/api/blogs/{$blog->id}/comments"] as $url) {
            $this->assertNoPrivateFields($this->getJson($url)->assertOk()->json());
        }

        $this->actingAs($user->fresh())->getJson('/api/user')
            ->assertJsonPath('email', $user->email)
            ->assertJsonPath('line_user_id', 'line-secret')
            ->assertJsonStructure(self::PRIVATE_FIELDS);

        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/users')
            ->assertJsonStructure(['*' => self::PRIVATE_FIELDS]);
    }

    public function test_users_can_still_update_themselves(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->putJson("/api/users/{$user->id}", ['name' => '新しい名前', 'email' => $user->email])
            ->assertOk()
            ->assertJsonPath('user.email', $user->email);
    }

    private function assertNoPrivateFields(array $json): void
    {
        array_walk_recursive($json, fn ($value, $key) => $this->assertNotContains($key, self::PRIVATE_FIELDS));
    }

    public function test_admins_choose_who_can_see_article_visitors(): void
    {
        $member = User::factory()->create();
        $own = $member->blogs()->create(['title' => 'a', 'content' => 'a', 'published_at' => now()]);
        $other = User::factory()->create()->blogs()->create(['title' => 'b', 'content' => 'b', 'published_at' => now()]);
        $admin = User::factory()->create(['role' => 'admin']);
        $url = "/api/admin/users/{$member->id}/visitor-access";

        $this->patchJson($url, ['visitor_access' => 'all'])->assertUnauthorized();
        $this->actingAs($member)->patchJson($url, ['visitor_access' => 'all'])->assertForbidden();
        // プロフィールの更新に混ぜても変わらない
        $this->putJson("/api/users/{$member->id}", ['name' => 'n', 'email' => $member->email, 'visitor_access' => 'all'])->assertOk();
        $this->assertNull($member->fresh()->visitor_access);

        $this->actingAs($admin);
        $this->patchJson($url, ['visitor_access' => 'x'])->assertUnprocessable();
        $this->patchJson($url, [])->assertUnprocessable();

        foreach ([[null, 403, 403], ['own', 200, 403], ['all', 200, 200], [null, 403, 403]] as [$access, $ownStatus, $otherStatus]) {
            $this->actingAs($admin)->patchJson($url, ['visitor_access' => $access])->assertOk()->assertJsonPath('visitor_access', $access);
            $this->actingAs($member->fresh());
            foreach (['stats', 'visitors'] as $page) {
                $this->getJson("/api/blogs/{$own->id}/views/{$page}")->assertStatus($ownStatus);
                $this->getJson("/api/blogs/{$other->id}/views/{$page}")->assertStatus($otherStatus);
            }
            $this->getJson('/api/user')->assertJsonPath('visitor_access', $access);
        }

        $this->actingAs($admin)->getJson("/api/blogs/{$own->id}/views/visitors")->assertOk();
        // ほかの人には、誰が見られるかを見せない
        $this->assertArrayNotHasKey('visitor_access', $this->actingAs($member)->getJson('/api/users')->json('0'));
    }
}
