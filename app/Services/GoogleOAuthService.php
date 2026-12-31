<?php

namespace App\Services;

use App\Exceptions\GoogleReconnectException;
use App\Models\SearchConsoleConnection;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** 自分のGoogleアカウントで、Search Consoleを読む許可をもらう */
class GoogleOAuthService
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    private const SITES_URL = 'https://www.googleapis.com/webmasters/v3/sites';

    /** 読むだけの許可 */
    private const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

    /** Search Consoleでの登録のしかた。上から順に探す */
    private const SITES = ['sc-domain:dopa-log.com', 'https://dopa-log.com/', 'https://www.dopa-log.com/'];

    public function isReady(): bool
    {
        return config('services.google.client_id') && config('services.google.client_secret');
    }

    public function authorizationUrl(string $state): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => config('services.google.redirect_uri'),
            'scope' => self::SCOPE,
            'state' => $state,
            // あとから読み続けるためのトークンを、つなぎ直しのときも必ずもらう
            'access_type' => 'offline',
            'prompt' => 'consent',
        ]);
    }

    /** 許可のあとの処理。結果を success / no_permission / no_site で返す */
    public function connect(int $userId, string $code): string
    {
        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => config('services.google.redirect_uri')]);

        // 許可の画面で、チェックを外したまま進んだとき
        if (empty($tokens['refresh_token']) || ! in_array(self::SCOPE, explode(' ', $tokens['scope'] ?? ''), true)) {
            return 'no_permission';
        }

        $mine = collect(Http::timeout(15)->withToken($tokens['access_token'])->get(self::SITES_URL)->throw()->json('siteEntry', []))
            ->where('permissionLevel', '!=', 'siteUnverifiedUser')
            ->pluck('siteUrl');
        $site = collect(self::SITES)->first(fn ($site) => $mine->contains($site));

        if (! $site) {
            return 'no_site';
        }

        DB::transaction(function () use ($userId, $site, $tokens) {
            SearchConsoleConnection::query()->delete();
            SearchConsoleConnection::create(['user_id' => $userId, 'site' => $site, 'refresh_token' => $tokens['refresh_token']]);
        });
        $this->forgetReports();

        return 'success';
    }

    public function disconnect(): void
    {
        foreach (SearchConsoleConnection::all() as $connection) {
            try {
                Http::timeout(10)->asForm()->post(self::REVOKE_URL, ['token' => $connection->refresh_token])->throw();
            } catch (\Throwable $e) {
                // もう取り消されているときなど。こちらの記録は必ず消す
                Log::warning('Googleの許可の取り消しに失敗', ['error' => $e->getMessage()]);
            }
            $connection->delete();
        }
        $this->forgetReports();
    }

    /** 短い間だけ使えるトークン */
    public function accessToken(SearchConsoleConnection $connection): string
    {
        try {
            $refreshToken = $connection->refresh_token;
        } catch (DecryptException) {
            throw new GoogleReconnectException('保存したGoogleの許可を読めません（APP_KEYが変わった可能性があります）。');
        }

        return $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken])['access_token'];
    }

    private function token(array $params): array
    {
        $response = Http::timeout(15)->asForm()->post(self::TOKEN_URL, [
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            ...$params,
        ]);

        if ($response->json('error') === 'invalid_grant') {
            throw new GoogleReconnectException('Googleの許可が切れています。アナリティクス画面からつなぎ直してください。');
        }

        $tokens = $response->throw()->json();

        return empty($tokens['access_token']) ? throw new \RuntimeException('Googleのトークンを取れませんでした。') : $tokens;
    }

    private function forgetReports(): void
    {
        foreach ([7, 30, 90] as $days) {
            Cache::forget("search-console:{$days}");
        }
    }
}
