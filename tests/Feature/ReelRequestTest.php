<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\ReelRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReelRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private User $admin;

    private Blog $blog;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->author = User::factory()->create();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->blog = $this->author->blogs()->create(['title' => '記事', 'content' => '<p>本文</p>', 'published_at' => now()]);
    }

    private function mp4(int $kilobytes = 100): UploadedFile
    {
        return UploadedFile::fake()->create('a.mp4', $kilobytes, 'video/mp4');
    }

    private function request(array $attributes = []): ReelRequest
    {
        return ReelRequest::create(['blog_id' => $this->blog->id, 'requested_at' => now(), ...$attributes]);
    }

    public function test_author_can_request_once_and_cancel(): void
    {
        $url = "/api/blogs/{$this->blog->id}/reel-request";
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
        $this->postJson($url)->assertForbidden();
        $this->deleteJson($url)->assertForbidden();

        $this->actingAs($this->author)->getJson($url)->assertOk()->assertExactJson(['request' => null]);
        $this->postJson($url, ['note' => str_repeat('あ', 501)])->assertUnprocessable();
        $this->postJson($url, ['note' => '明るく'])->assertCreated()->assertJsonPath('request.status', 'pending');
        $this->postJson($url)->assertConflict();
        $this->assertSame('/admin/reel-requests', $this->admin->notifications()->sole()->data['url']);

        $this->deleteJson($url)->assertOk()->assertJsonPath('request', null);
        $this->deleteJson($url)->assertConflict();

        $this->request(['status' => 'working']);
        $this->deleteJson($url)->assertConflict();
        ReelRequest::query()->update(['status' => 'declined']);
        $this->postJson($url)->assertCreated()->assertJsonPath('request.status', 'pending');

        $draft = $this->author->blogs()->create(['title' => '下書き', 'content' => '']);
        $this->postJson("/api/blogs/{$draft->id}/reel-request")->assertUnprocessable();
    }

    public function test_only_admin_can_manage_requests(): void
    {
        $id = $this->request()->id;
        $this->actingAs($this->author);
        $this->getJson('/api/admin/reel-requests?status=pending')->assertForbidden();
        $this->patchJson("/api/admin/reel-requests/{$id}", ['status' => 'done'])->assertForbidden();
        $this->postJson("/api/admin/reel-requests/{$id}/video", ['video' => $this->mp4()])->assertForbidden();
        $this->postJson("/api/admin/reel-requests/{$id}/publish")->assertForbidden();
        $this->deleteJson("/api/admin/reel-requests/{$id}/video")->assertForbidden();
        $this->assertSame([], Storage::disk('public')->allFiles());

        $this->actingAs($this->admin);
        $this->getJson('/api/admin/reel-requests?status=pending')->assertOk()
            ->assertJsonPath('data.0.blog.title', '記事')->assertJsonPath('counts.pending', 1);
        $this->getJson('/api/admin/reel-requests?status=x')->assertUnprocessable();
        $this->patchJson("/api/admin/reel-requests/{$id}", ['status' => 'declined'])->assertOk();
        $this->assertStringContainsString('見送り', $this->author->notifications()->sole()->data['message']);
    }

    public function test_video_appears_in_feed_only_after_publishing(): void
    {
        $url = '/api/admin/reel-requests/'.$this->request()->id;
        $video = fn () => $this->getJson('/api/feed?seed=1')->json('items.0.video');
        $this->actingAs($this->admin);

        $this->postJson("{$url}/publish")->assertUnprocessable();
        $this->postJson("{$url}/video", ['video' => UploadedFile::fake()->create('a.mov', 100, 'video/quicktime')])->assertUnprocessable();
        $this->postJson("{$url}/video", ['video' => $this->mp4(30721)])->assertUnprocessable();

        $first = $this->postJson("{$url}/video", ['video' => $this->mp4()])->assertCreated()->json('video_path');
        $this->assertNull($video());
        $this->postJson("{$url}/publish")->assertOk()->assertJsonPath('status', 'done');
        $this->postJson("{$url}/publish")->assertOk();
        $this->assertSame($first, $video());
        $this->assertCount(1, $this->author->notifications()->get());

        // 記事を書き直しても動画は残し、管理者に知らせる
        $this->blog->update(['content' => '<p>書き直し</p>']);
        $this->assertSame($first, $video());
        $this->getJson('/api/admin/reel-requests?status=done')->assertJsonPath('data.0.is_outdated', true);

        // 入れ替えると前の動画は消え、確認するまで出ない
        $second = $this->postJson("{$url}/video", ['video' => $this->mp4()])->assertJsonPath('is_outdated', false)->json('video_path');
        $this->assertNull($video());
        $this->assertSame([$second], Storage::disk('public')->allFiles());

        $this->deleteJson("{$url}/video")->assertOk()->assertJsonPath('video_path', null);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_video_is_deleted_with_article_and_account(): void
    {
        Storage::disk('public')->put('reels/a.mp4', 'x');
        $this->request(['video_path' => 'reels/a.mp4']);
        $this->actingAs($this->author)->deleteJson("/api/blogs/{$this->blog->id}")->assertOk();
        Storage::disk('public')->assertMissing('reels/a.mp4');

        foreach ([true, false] as $keep) {
            $user = User::factory()->create();
            $blog = $user->blogs()->create(['title' => '記事', 'content' => '', 'published_at' => now()]);
            Storage::disk('public')->put('reels/b.mp4', 'x');
            ReelRequest::create(['blog_id' => $blog->id, 'requested_at' => now(), 'note' => '要望', 'video_path' => 'reels/b.mp4']);
            app(\App\Services\AccountDeletionService::class)->delete($user, $keep);
            $this->assertSame($keep, Storage::disk('public')->exists('reels/b.mp4'));
            $this->assertSame(0, ReelRequest::whereNotNull('note')->count());
        }
    }
}
