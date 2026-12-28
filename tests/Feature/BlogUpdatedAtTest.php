<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BlogUpdatedAtTest extends TestCase
{
    use RefreshDatabase;

    public function test_views_do_not_change_the_updated_date_but_edits_do(): void
    {
        $author = User::factory()->create();
        $blog = $author->blogs()->create(['title' => 'A', 'content' => 'a', 'published_at' => now()]);
        $updatedAt = $blog->fresh()->updated_at;

        $this->travel(1)->days();
        $this->getJson("/api/blogs/{$blog->id}")->assertOk();
        $this->postJson("/api/blogs/{$blog->id}/views", ['visitor_id' => (string) Str::uuid()])->assertNoContent();

        $this->assertSame(2, (int) $blog->fresh()->views);
        $this->assertEquals($updatedAt, $blog->fresh()->updated_at);

        $this->actingAs($author)->putJson("/api/blogs/{$blog->id}", ['title' => 'B', 'content' => 'a'])->assertOk();
        $this->assertTrue($blog->fresh()->updated_at->gt($updatedAt));
    }
}
