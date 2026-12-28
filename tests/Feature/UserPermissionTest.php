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
}
