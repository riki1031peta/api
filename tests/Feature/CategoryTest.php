<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_counts_include_drafts_only_for_admins(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();
        $category = Category::create(['name' => '日記', 'color' => '#ffb0c3']);
        $admin->blogs()->create(['title' => 'a', 'content' => 'a', 'category_id' => $category->id, 'published_at' => now()]);
        $admin->blogs()->create(['title' => 'b', 'content' => 'b', 'category_id' => $category->id]);

        $this->getJson('/api/categories')->assertOk()
            ->assertJsonPath('0.blogs_count', 1)
            ->assertJsonMissingPath('0.drafts_count');
        $this->actingAs($admin)->getJson('/api/categories')->assertJsonPath('0.drafts_count', 1);
    }

    public function test_admins_get_readable_errors_and_others_are_refused(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();
        $category = Category::create(['name' => '日記']);

        $this->actingAs($admin)->postJson('/api/categories', ['name' => '日記'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', '同じ名前のカテゴリがすでにあります。');
        // 名前を変えずに色だけ変えられる
        $this->putJson("/api/categories/{$category->id}", ['name' => '日記', 'color' => '#abcdef'])->assertOk();

        $this->actingAs(User::factory()->create())->postJson('/api/categories', ['name' => 'x'])->assertForbidden();
    }

    public function test_deleting_a_category_keeps_its_blogs(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();
        $category = Category::create(['name' => '日記']);
        $blog = $admin->blogs()->create(['title' => 'a', 'content' => 'a', 'category_id' => $category->id, 'published_at' => now()]);

        $this->actingAs($admin)->deleteJson("/api/categories/{$category->id}")->assertNoContent();
        $this->assertNull($blog->fresh()->category_id);
    }
}
