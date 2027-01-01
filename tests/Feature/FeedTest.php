<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\BlogSlide;
use App\Models\Category;
use App\Models\Dopa;
use App\Models\ReelRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function blog(User $user, string $title, array $attributes = []): Blog
    {
        return $user->blogs()->create(['title' => $title, 'content' => '<p>本文</p>', 'published_at' => now(), ...$attributes]);
    }

    private function fakeGemini(array $result): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($result)]]]]],
        ])]);
    }

    public function test_feed_pages_do_not_overlap_and_skip_drafts(): void
    {
        $user = User::factory()->create();
        $ids = collect(range(1, 18))->map(fn ($i) => $this->blog($user, "記事{$i}", ['published_at' => now()->subDays($i * 2)])->id);
        $this->blog($user, '下書き', ['published_at' => null]);

        $pages = collect([1, 2, 3])->map(fn ($page) => $this->getJson("/api/feed?seed=7&page={$page}")->assertOk());
        $this->assertSame([2, 3, null], $pages->map->json('next_page')->all());
        $this->assertEqualsCanonicalizing($ids->all(), $pages->flatMap(fn ($page) => array_column($page->json('items'), 'id'))->all());

        $order = fn ($seed) => array_column($this->getJson("/api/feed?seed={$seed}")->json('items'), 'id');
        $this->assertSame($order(7), $order(7));
        $this->assertNotSame($order(7), $order(8));
        $this->getJson('/api/feed')->assertUnprocessable();
    }

    public function test_seen_articles_come_last(): void
    {
        $user = User::factory()->create();
        $new = collect(range(1, 10))->map(fn ($n) => $this->blog($user, "新しい{$n}")->id);
        $old = collect(range(1, 5))->map(fn ($n) => $this->blog($user, "古い{$n}", ['published_at' => now()->subYear()])->id);

        // 見た記事は、新しくても、まだ見ていない古い記事より後ろに回る
        $seen = $new->implode(',').',99999';
        $first = $this->getJson("/api/feed?seed=5&seen={$seen}")->assertOk()->json('items.*.id');
        $second = $this->getJson("/api/feed?seed=5&page=2&seen={$seen}")->assertOk()->json('items.*.id');
        $this->assertEqualsCanonicalizing($old->all(), array_slice($first, 0, 5));
        $this->assertEqualsCanonicalizing($new->merge($old)->all(), [...$first, ...$second]);

        foreach (['abc', '1,,2', '1,2,', "1\n", str_repeat('1,', 3001).'1'] as $bad) {
            $this->getJson('/api/feed?'.http_build_query(['seed' => 5, 'seen' => $bad.'x']))->assertUnprocessable();
        }
    }

    public function test_feed_can_start_from_an_article(): void
    {
        $user = User::factory()->create();
        $ids = collect(range(1, 12))->map(fn ($n) => $this->blog($user, "記事{$n}", ['published_at' => now()->subYear()])->id);
        $draft = $this->blog($user, '下書き', ['published_at' => null]);
        $first = $ids[7];

        // もう見た記事でも、最初に出す。次のページにもう一度出ることはない
        $url = "/api/feed?seed=3&first={$first}&seen={$first}";
        $all = [...$this->getJson($url)->assertOk()->json('items.*.id'), ...$this->getJson("{$url}&page=2")->json('items.*.id')];
        $this->assertSame($first, $all[0]);
        $this->assertEqualsCanonicalizing($ids->all(), $all);

        $this->assertNotContains($draft->id, $this->getJson("/api/feed?seed=3&first={$draft->id}")->assertOk()->json('items.*.id'));
    }

    public function test_feed_shows_my_likes_and_only_public_dopas(): void
    {
        $writer = User::factory()->create(['allow_dopa_talks' => false]);
        Dopa::create(['user_id' => $writer->id, 'experience' => 0, 'level' => 1, 'stage' => 'egg', 'type' => 'normal', 'name' => 'ひみつの名前']);
        $category = Category::create(['name' => 'グルメ', 'color' => '#ff2b80']);
        $blog = $this->blog($writer, '記事', ['category_id' => $category->id]);
        $me = User::factory()->create();
        $me->favorites()->create(['blog_id' => $blog->id]);
        $me->bookmarkedBlogs()->attach($blog->id);

        $this->getJson('/api/feed?seed=1')->assertOk()
            ->assertJsonPath('items.0.is_favorited', false)
            ->assertJsonPath('items.0.is_bookmarked', false)
            ->assertJsonPath('items.0.favorites_count', 1)
            ->assertJsonPath('items.0.dopa', null)
            ->assertJsonPath('items.0.category', ['id' => $category->id, 'name' => 'グルメ', 'color' => '#ff2b80'])
            ->assertJsonPath('items.0.user', ['id' => $writer->id, 'name' => $writer->name, 'icon' => null]);

        $writer->forceFill(['allow_dopa_talks' => true])->save();
        $response = $this->actingAs($me)->getJson('/api/feed?seed=1')->assertOk()
            ->assertJsonPath('items.0.is_favorited', true)
            ->assertJsonPath('items.0.is_bookmarked', true)
            ->assertJsonPath('items.0.dopa', ['stage' => 'egg', 'type' => 'normal']);
        $this->assertStringNotContainsString('ひみつの名前', json_encode($response->json(), JSON_UNESCAPED_UNICODE));
    }

    public function test_command_makes_slides_once_and_edits_make_them_stale(): void
    {
        $user = User::factory()->create();
        $blog = $this->blog($user, '新しい記事');
        $this->blog($user, '古い記事', ['published_at' => now()->subDay()]);
        $this->blog($user, '下書き', ['published_at' => null]);
        $this->fakeGemini(['tone' => 'fun', 'texts' => ['2時間並んだ', '', '寒かった', 'でも…', '4枚目', '5枚目']]);

        $this->artisan('blogs:generate-slides', ['--limit' => 1])->assertSuccessful();
        $this->assertSame([$blog->id], BlogSlide::pluck('blog_id')->all());
        $this->artisan('blogs:generate-slides')->assertSuccessful();
        $this->artisan('blogs:generate-slides')->assertSuccessful();
        Http::assertSentCount(2);

        $slides = fn () => collect($this->getJson('/api/feed?seed=1')->json('items'))->firstWhere('id', $blog->id)['slides'];
        $this->assertSame(['tone' => 'fun', 'texts' => ['2時間並んだ', '寒かった', 'でも…', '4枚目']], $slides());

        $blog->update(['content' => '<p>書き直した</p>']);
        $this->assertNull($slides());

        $blog->delete();
        $this->assertDatabaseMissing('blog_slides', ['blog_id' => $blog->id]);
    }

    public function test_publishing_makes_slides_after_the_response(): void
    {
        $this->withoutDefer();
        $this->fakeGemini(['tone' => 'fun', 'texts' => ['ツカミ', '見どころ']]);
        $user = User::factory()->create();
        $slideRequests = fn () => Http::recorded(fn (Request $request) => str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '紙芝居'))->count();

        // 下書きでは作らず、公開したときに作る
        $id = $this->actingAs($user)->postJson('/api/blogs', ['title' => '下書き', 'content' => '<p>本文</p>', 'draft' => true])->assertCreated()->json('id');
        $this->assertSame(0, $slideRequests());
        $this->putJson("/api/blogs/{$id}", ['title' => '公開', 'content' => '<p>本文</p>', 'draft' => false])->assertOk();
        $this->assertSame(['ツカミ', '見どころ'], BlogSlide::firstWhere('blog_id', $id)->texts);
        $this->assertSame(1, $slideRequests());

        // 中身が変わらない保存では作り直さず、書き直したら作り直す
        $this->putJson("/api/blogs/{$id}", ['title' => '公開', 'content' => '<p>本文</p>'])->assertOk();
        $this->assertSame(1, $slideRequests());
        $this->putJson("/api/blogs/{$id}", ['title' => '公開', 'content' => '<p>書き直した</p>'])->assertOk();
        $this->assertSame(2, $slideRequests());
        $this->assertSame(BlogSlide::hashOf(Blog::find($id)), BlogSlide::firstWhere('blog_id', $id)->content_hash);

        // はじめから公開したとき
        $id = $this->postJson('/api/blogs', ['title' => 'すぐ公開', 'content' => '<p>本文</p>'])->assertCreated()->json('id');
        $this->assertDatabaseHas('blog_slides', ['blog_id' => $id]);
    }

    public function test_publishing_works_when_slides_fail(): void
    {
        $this->withoutDefer();
        Http::fake(['*' => Http::response([], 403)]);
        $this->actingAs(User::factory()->create())->postJson('/api/blogs', ['title' => '記事', 'content' => '<p>本文</p>'])->assertCreated();
        $this->assertDatabaseCount('blogs', 1);
        $this->assertDatabaseCount('blog_slides', 0);
    }

    public function test_command_reports_broken_answers(): void
    {
        $this->blog(User::factory()->create(), '記事');
        $this->fakeGemini(['tone' => 'fun', 'texts' => 'こわれた返事']);
        $this->artisan('blogs:generate-slides')->assertFailed();
        $this->assertDatabaseCount('blog_slides', 0);
    }

    public function test_videos_come_a_little_earlier(): void
    {
        $user = User::factory()->create();
        $ids = collect(range(1, 40))->map(fn ($i) => $this->blog($user, "記事{$i}", ['published_at' => now()->subDays(30)])->id);
        $addVideo = fn (int $id, $publishedAt) => (new ReelRequest)->forceFill([
            'blog_id' => $id, 'requested_at' => now(), 'status' => 'done', 'video_path' => "reels/{$id}.mp4", 'video_published_at' => $publishedAt,
        ])->save();
        $videos = $ids->slice(0, 3)->values();
        $videos->each(fn ($id) => $addVideo($id, now()));
        $addVideo($hidden = $ids[10], null);

        $order = function (string $query) {
            $result = [];
            for ($page = 1; $page; $page = $response['next_page']) {
                $response = $this->getJson("/api/feed?{$query}&page={$page}")->assertOk()->json();
                array_push($result, ...array_column($response['items'], 'id'));
            }

            return $result;
        };
        $positions = fn (array $order, $targets) => collect($targets)->map(fn ($id) => array_search($id, $order, true))->sort()->values();

        $firstPlaces = [];
        $hiddenPlaces = [];
        foreach (range(1, 15) as $seed) {
            $list = $order("seed={$seed}");
            // 何ページかに分けて読み込んでも、重なりも抜けもない
            $this->assertEqualsCanonicalizing($ids->all(), $list);
            $places = $positions($list, $videos);
            foreach ($places as $i => $place) {
                $this->assertLessThan(3 * ($i + 1), $place);
            }
            $firstPlaces[] = $places[0];
            $hiddenPlaces[] = array_search($hidden, $list, true);
        }
        // いつも先頭に出るわけではない。公開前の動画は、ふつうの記事と同じ
        $this->assertSame(3, count(array_unique($firstPlaces)));
        $this->assertGreaterThan(20, max($hiddenPlaces));

        // もう見た動画も前のほうに出るが、まだ見ていない動画が先。指定した記事は先頭のまま
        $list = $order("seed=1&first={$ids[20]}&seen={$videos[0]},{$videos[1]},{$ids[30]}");
        $this->assertSame($ids[20], $list[0]);
        $this->assertLessThan(4, array_search($videos[2], $list, true));
        foreach ($positions($list, [$videos[0], $videos[1]]) as $i => $place) {
            $this->assertGreaterThanOrEqual(3 * ($i + 1) + 1, $place);
            $this->assertLessThan(3 * ($i + 2) + 1, $place);
        }
        // 動画ではない記事は、見たら後ろに回る
        $this->assertSame($ids[30], end($list));

        // 全部見たあとでも、開くたびに動画が前に出る
        $list = $order('seed=2&seen='.$ids->implode(','));
        $this->assertEqualsCanonicalizing($ids->all(), $list);
        $this->assertLessThan(9, $positions($list, $videos)->max());
    }
}
