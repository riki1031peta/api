<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private function save(User $user, array $data)
    {
        return $this->actingAs($user)->putJson("/api/users/{$user->id}", [
            'name' => $user->name,
            'email' => $user->email,
            ...$data,
        ]);
    }

    public function test_guests_can_see_a_profile_without_private_data_or_drafts(): void
    {
        $user = User::factory()->create(['bio' => 'よろしく', 'social_links' => ['x' => 'https://x.com/a'], 'line_user_id' => 'line-secret']);
        $user->dopa()->create(['name' => 'ドパ太郎', 'level' => 5, 'stage' => '1', 'type' => 'normal', 'experience' => 1700]);
        $blog = $user->blogs()->create(['title' => '公開', 'content' => 'a', 'published_at' => now()]);
        $user->blogs()->create(['title' => '秘密の下書き', 'content' => 'b']);
        User::factory()->create()->favorites()->create(['blog_id' => $blog->id]);

        $response = $this->getJson("/api/users/{$user->id}/profile")
            ->assertOk()
            ->assertJsonPath('bio', 'よろしく')
            ->assertJsonPath('social_links.x', 'https://x.com/a')
            ->assertJsonPath('dopa.stage_name', 'ドパ子丼')
            ->assertJsonCount(1, 'blogs')
            ->assertJsonPath('blogs_count', 1)
            ->assertJsonPath('favorites_count', 1);

        foreach ([$user->email, 'line-secret', '下書き', 'ドパ太郎'] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        }

        $this->getJson('/api/sitemap-routes')->assertJsonFragment(['loc' => "/users/{$user->id}"])->assertJsonCount(2);
    }

    public function test_an_empty_profile_works_and_missing_users_are_404(): void
    {
        $user = User::factory()->create();

        $this->getJson("/api/users/{$user->id}/profile")->assertOk()
            ->assertJsonPath('dopa', null)->assertJsonPath('blogs', []);
        $this->assertStringContainsString('"social_links":{}', $this->getJson("/api/users/{$user->id}/profile")->content());
        $this->getJson('/api/users/9999/profile')->assertNotFound();
    }

    public function test_users_can_edit_and_clear_their_profile(): void
    {
        $user = User::factory()->create();

        $this->save($user, ['bio' => 'こんにちは', 'social_links' => ['github' => 'https://github.com/a', 'x' => '']])->assertOk();
        $this->assertSame(['github' => 'https://github.com/a'], $user->fresh()->social_links);

        // 項目を送らない更新では消えない
        $this->save($user, [])->assertOk();
        $this->assertSame('こんにちは', $user->fresh()->bio);

        $this->save($user, ['bio' => '', 'social_links' => ['github' => '']])->assertOk();
        $this->assertNull($user->fresh()->bio);
        $this->assertNull($user->fresh()->social_links);
    }

    #[DataProvider('invalidLinks')]
    public function test_unsafe_links_are_rejected(array $links): void
    {
        $user = User::factory()->create();

        $this->save($user, ['social_links' => $links])->assertUnprocessable();
        $this->assertNull($user->fresh()->social_links);
    }

    public static function invalidLinks(): array
    {
        return [
            'script' => [['website' => 'javascript:alert(1)']],
            'http' => [['website' => 'http://example.com']],
            'other host' => [['x' => 'https://evil.example/x.com/']],
            'lookalike' => [['x' => 'https://x.com.evil.example/a']],
            'userinfo' => [['github' => 'https://github.com@evil.example/']],
            'spotify track' => [['spotify' => 'https://open.spotify.com/track/abc123']],
            'spotify lookalike' => [['spotify' => 'https://open.spotify.com.evil.example/playlist/abc123']],
            'spotify path' => [['spotify' => 'https://open.spotify.com/playlist/abc/../../x']],
            'apple library' => [['apple_music' => 'https://music.apple.com/jp/library/playlist/p.abc']],
            'apple lookalike' => [['apple_music' => 'https://evil.example/music.apple.com/jp/playlist/pl.u-abc']],
            'soundcloud track' => [['soundcloud' => 'https://soundcloud.com/dopa/track']],
            'soundcloud secret' => [['soundcloud' => 'https://soundcloud.com/dopa/sets/mix/s-AbC123']],
            'soundcloud lookalike' => [['soundcloud' => 'https://soundcloud.com.evil.example/dopa/sets/mix']],
            'soundcloud short lookalike' => [['soundcloud' => 'https://on.soundcloud.com@evil.example/abc']],
            'soundcloud array' => [['soundcloud' => ['https://soundcloud.com/dopa/sets/mix']]],
            'unknown key' => [['foo' => 'https://example.com']],
        ];
    }

    public function test_playlists_can_be_saved_and_are_public(): void
    {
        $user = User::factory()->create();
        $links = [
            'spotify' => 'https://open.spotify.com/intl-ja/playlist/37i9dQZF1DXcBWIGoYBM5M?si=abc_123',
            'apple_music' => 'https://music.apple.com/jp/playlist/' . str_repeat('%E3%81%82', 40) . '/pl.u-aB1-xyz',
        ];

        $this->save($user, ['social_links' => $links])->assertOk();
        $this->getJson("/api/users/{$user->id}/profile")->assertJsonPath('social_links', $links);

        $this->save($user, ['social_links' => ['spotify' => 'https://spotify.link/abc']])
            ->assertUnprocessable()
            ->assertJsonFragment(['SpotifyのプレイリストのURL（https://open.spotify.com/playlist/...）を入力してください。']);
    }

    #[DataProvider('soundcloudLinks')]
    public function test_soundcloud_links_are_normalized(string $url): void
    {
        Http::preventStrayRequests();
        Http::fake(['on.soundcloud.com/AbC123' => Http::response('', 302, [
            'Location' => 'https://soundcloud.com/dopa_1/sets/my-mix?si=abc&utm_source=clipboard',
        ])]);
        $user = User::factory()->create();

        $this->save($user, ['social_links' => ['soundcloud' => $url]])->assertOk();
        $this->assertSame(['soundcloud' => 'https://soundcloud.com/dopa_1/sets/my-mix'], $user->fresh()->social_links);
    }

    public static function soundcloudLinks(): array
    {
        return [
            'pc' => ['https://soundcloud.com/dopa_1/sets/my-mix?si=abc&utm_source=clipboard'],
            'mobile' => ['https://m.soundcloud.com/dopa_1/sets/my-mix/'],
            'app' => ['https://on.soundcloud.com/AbC123'],
        ];
    }

    public function test_bad_soundcloud_short_links_are_rejected(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'on.soundcloud.com/outside' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest']),
            'on.soundcloud.com/track' => Http::response('', 302, ['Location' => 'https://soundcloud.com/dopa/track']),
            'on.soundcloud.com/none' => Http::response('ok'),
            'on.soundcloud.com/loop' => Http::response('', 302, ['Location' => 'https://on.soundcloud.com/loop']),
            'on.soundcloud.com/down' => fn () => throw new ConnectionException('timeout'),
        ]);
        $user = User::factory()->create();

        foreach (['outside', 'track', 'none', 'loop', 'down'] as $path) {
            $this->save($user, ['social_links' => ['soundcloud' => "https://on.soundcloud.com/{$path}"]])
                ->assertUnprocessable()
                ->assertJsonFragment(['SoundCloudの公開プレイリストのURL（https://soundcloud.com/ユーザー名/sets/...）を入力してください。']);
        }
        $this->assertNull($user->fresh()->social_links);
    }

    public function test_long_bio_is_rejected(): void
    {
        $this->save(User::factory()->create(), ['bio' => str_repeat('あ', 101)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.bio.0', '一言コメントは100文字以内で入力してください。');
    }
}
