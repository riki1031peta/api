<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlogListTest extends TestCase
{
    use RefreshDatabase;

    public function test_light_lists_leave_out_the_content(): void
    {
        $user = User::factory()->create(['bio' => 'ひとこと']);
        $category = Category::create(['name' => '日常', 'color' => '#ff0000']);
        $old = $user->blogs()->create(['title' => '古い', 'content' => '<style>p{}</style><p>あ&amp;い</p><p>う&nbsp; え</p>', 'category_id' => $category->id, 'published_at' => now()->subDay()]);
        $new = $user->blogs()->create(['title' => '新しい', 'content' => '<p>'.str_repeat('長', 300).'</p>', 'published_at' => now()]);
        $user->blogs()->create(['title' => '下書き', 'content' => '秘密']);

        $light = $this->getJson('/api/blogs?view=light')->assertOk()->assertJsonCount(2);
        $light->assertJsonPath('0.id', $new->id)->assertJsonPath('0.category', null);
        $this->assertEqualsCanonicalizing(
            ['id', 'user_id', 'category_id', 'title', 'author', 'thumbnail', 'views', 'published_at', 'user', 'category'],
            array_keys($light->json('1'))
        );
        $light->assertJsonPath('1.user', ['id' => $user->id, 'name' => $user->name])
            ->assertJsonPath('1.category', ['id' => $category->id, 'name' => '日常', 'color' => '#ff0000']);

        $this->getJson('/api/blogs?view=excerpt')->assertOk()
            ->assertJsonPath('0.excerpt', str_repeat('長', 100))
            ->assertJsonPath('1.excerpt', 'あ&い う え')
            ->assertJsonMissingPath('0.content');

        // 指定がなければ、今までどおり本文も返す
        $this->getJson('/api/blogs')->assertOk()->assertJsonPath('1.content', $old->content);

        $this->getJson('/api/blogs/texts')->assertOk()->assertJsonCount(2)
            ->assertJsonFragment(['id' => $old->id, 'text' => 'あ&い う え']);
    }
}
