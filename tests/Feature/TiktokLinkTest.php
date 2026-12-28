<?php

namespace Tests\Feature;

use App\Models\User;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TiktokLinkTest extends TestCase
{
    use RefreshDatabase;

    private const ID = '7301234567890123456';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function lookup(string $url)
    {
        return $this->actingAs(User::factory()->create())
            ->getJson('/api/tiktok-link?' . http_build_query(['url' => $url]));
    }

    public function test_短縮URLから動画の番号がわかり、2回目は問い合わせない(): void
    {
        Http::fake(['vt.tiktok.com/*' => Http::response('', 301, [
            'Location' => 'https://www.tiktok.com/@dopa.log/video/' . self::ID . '?_r=1',
        ])]);

        $this->lookup('https://vt.tiktok.com/ZSabc123/?x=1')->assertOk()->assertExactJson(['id' => self::ID]);
        $this->lookup('https://vt.tiktok.com/ZSabc123/')->assertOk();

        Http::assertSentCount(1);
    }

    public function test_短縮URLが続いてもたどれる(): void
    {
        Http::fake([
            'www.tiktok.com/t/*' => Http::response('', 301, ['Location' => 'https://vm.tiktok.com/ZMabc/']),
            'vm.tiktok.com/*' => Http::response('', 302, ['Location' => 'https://m.tiktok.com/v/' . self::ID . '.html?a=1']),
        ]);

        $this->lookup('https://www.tiktok.com/t/ZTabc/')->assertOk()->assertJson(['id' => self::ID]);
    }

    #[DataProvider('badUrls')]
    public function test_TikTok以外のURLには接続しない(string $url): void
    {
        Http::fake();

        $this->lookup($url)->assertUnprocessable();

        Http::assertNothingSent();
    }

    public static function badUrls(): array
    {
        return [
            ['http://127.0.0.1/abc'],
            ['https://vt.tiktok.com.example.com/abc'],
            ['https://vt.tiktok.com@example.com/abc'],
            ['https://vt.tiktok.com:8080/abc'],
            ['https://example.com/?u=https://vt.tiktok.com/abc'],
        ];
    }

    public function test_転送先がTikTok以外なら追わない(): void
    {
        Http::fake(['vt.tiktok.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest'])]);

        $this->lookup('https://vt.tiktok.com/abc/')->assertUnprocessable();

        Http::assertSentCount(1);
    }

    public function test_つながらない、転送されない、転送が終わらないときはエラーにする(): void
    {
        Http::fake([
            'vt.tiktok.com/down/' => fn () => throw new ConnectionException('timeout'),
            'vt.tiktok.com/refused/' => fn () => throw new RequestException(new Response(new Psr7Response(403))),
            'vt.tiktok.com/none/' => Http::response('ok'),
            'vt.tiktok.com/loop/' => Http::response('', 302, ['Location' => 'https://vt.tiktok.com/loop/']),
        ]);

        foreach (['down', 'refused', 'none', 'loop'] as $path) {
            $this->lookup("https://vt.tiktok.com/{$path}/")
                ->assertUnprocessable()
                ->assertJson(['message' => 'TikTokの動画が見つかりませんでした。']);
        }
    }

    public function test_ログインしていないと使えない(): void
    {
        $this->getJson('/api/tiktok-link?url=https://vt.tiktok.com/abc/')->assertUnauthorized();
    }
}
