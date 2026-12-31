<?php

namespace Tests\Feature;

use App\Models\SearchConsoleConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SearchConsoleConnectTest extends TestCase
{
    use RefreshDatabase;

    private const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.google.client_id' => 'client', 'services.google.client_secret' => 'secret',
            'services.google.return_url' => 'https://dopa-log.com/admin/analytics',
        ]);
        $this->admin = User::factory()->create();
        $this->admin->forceFill(['role' => 'admin'])->save();
    }

    private function start(): string
    {
        $url = $this->actingAs($this->admin)->postJson('/api/admin/search-console/connect')->assertOk()->json('url');
        $this->assertStringStartsWith('https://accounts.google.com/', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame([self::SCOPE, 'offline', 'consent'], [$query['scope'], $query['access_type'], $query['prompt']]);

        return $query['state'];
    }

    private function fakeGoogle(array $tokens = [], array $sites = ['sc-domain:dopa-log.com' => 'siteOwner']): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'access', 'refresh_token' => 'himitsu', 'scope' => self::SCOPE, ...$tokens,
            ]),
            'oauth2.googleapis.com/revoke' => Http::response([]),
            'www.googleapis.com/webmasters/v3/sites' => Http::response([
                'siteEntry' => collect($sites)->map(fn ($level, $url) => ['siteUrl' => $url, 'permissionLevel' => $level])->values()->all(),
            ]),
        ]);
    }

    private function back(array $query, string $result): void
    {
        $this->get('/api/search-console/callback?'.http_build_query($query))
            ->assertRedirect("https://dopa-log.com/admin/analytics?tab=search&google={$result}");
    }

    public function test_only_admins_can_connect_or_disconnect(): void
    {
        $this->postJson('/api/admin/search-console/connect')->assertUnauthorized();
        $this->actingAs(User::factory()->create());
        $this->postJson('/api/admin/search-console/connect')->assertForbidden();
        $this->deleteJson('/api/admin/search-console')->assertForbidden();

        config(['services.google.client_secret' => null]);
        $this->actingAs($this->admin)->postJson('/api/admin/search-console/connect')->assertUnprocessable();
    }

    public function test_admin_connects_and_disconnects(): void
    {
        $this->fakeGoogle(sites: ['https://other.example/' => 'siteOwner', 'https://dopa-log.com/' => 'siteFullUser']);
        Cache::put('search-console:30', ['status' => 'error'], 60);
        $state = $this->start();
        $this->back(['state' => $state, 'code' => 'abc'], 'success');

        $connection = SearchConsoleConnection::sole();
        $this->assertSame(['https://dopa-log.com/', 'himitsu'], [$connection->site, $connection->refresh_token]);
        // 暗号にして保存し、画面には返さない
        $this->assertStringNotContainsString('himitsu', DB::table('search_console_connections')->value('refresh_token'));
        $this->assertArrayNotHasKey('refresh_token', $connection->toArray());
        $this->assertNull(Cache::get('search-console:30'));

        // 同じURLは2回使えない。つなぎ直しても1件のまま
        $this->back(['state' => $state, 'code' => 'abc'], 'invalid');
        $this->back(['state' => $this->start(), 'code' => 'def'], 'success');
        $this->assertDatabaseCount('search_console_connections', 1);

        $this->deleteJson('/api/admin/search-console')->assertNoContent();
        $this->assertDatabaseCount('search_console_connections', 0);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/revoke') && $request['token'] === 'himitsu');
    }

    public function test_problems_are_explained_and_nothing_is_saved(): void
    {
        $this->back([], 'invalid');
        $this->back(['state' => 'nise', 'code' => 'abc'], 'invalid');
        $this->back(['state' => $this->start(), 'error' => 'access_denied'], 'cancelled');

        $state = $this->start();
        $this->admin->forceFill(['role' => 'user'])->save();
        $this->back(['state' => $state, 'code' => 'abc'], 'invalid');
        $this->assertDatabaseCount('search_console_connections', 0);
        Http::assertNothingSent();
    }

    public function test_missing_permission_or_site(): void
    {
        $this->fakeGoogle(['scope' => 'openid']);
        $this->back(['state' => $this->start(), 'code' => 'abc'], 'no_permission');
        $this->assertDatabaseCount('search_console_connections', 0);
    }

    public function test_site_must_be_verified(): void
    {
        $this->fakeGoogle(sites: ['sc-domain:dopa-log.com' => 'siteUnverifiedUser', 'https://other.example/' => 'siteOwner']);
        $this->back(['state' => $this->start(), 'code' => 'abc'], 'no_site');
        $this->assertDatabaseCount('search_console_connections', 0);
    }

    public function test_expired_permission_asks_to_reconnect(): void
    {
        SearchConsoleConnection::create(['user_id' => $this->admin->id, 'site' => 'sc-domain:dopa-log.com', 'refresh_token' => 'old']);
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        $this->actingAs(User::factory()->create())->getJson('/api/admin/analytics/search')
            ->assertOk()->assertExactJson(['status' => 'reconnect']);
        $this->artisan('search-console:check')->assertFailed();

        $this->admin->delete();
        $this->assertDatabaseCount('search_console_connections', 0);
    }
}
