<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\GoogleOAuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Search ConsoleとGoogleアカウントでつなぐ（管理者だけ） */
class SearchConsoleController extends Controller
{
    /** Googleの許可の画面のURLを返す */
    public function connect(Request $request, GoogleOAuthService $google)
    {
        abort_unless($request->user()->isAdmin(), 403);
        abort_unless($google->isReady(), 422, 'サーバーの .env に GOOGLE_CLIENT_ID と GOOGLE_CLIENT_SECRET がまだ入っていません。');

        $state = Str::random(64);
        Cache::put("google_connect:{$state}", $request->user()->id, now()->addMinutes(10));

        return response()->json(['url' => $google->authorizationUrl($state)]);
    }

    /** Googleから戻ってくるところ。ログインのCookieは届かないので、state で本人を確かめる */
    public function callback(Request $request, GoogleOAuthService $google)
    {
        $state = $request->query('state');
        $code = $request->query('code');
        $user = is_string($state) ? User::find(Cache::pull("google_connect:{$state}")) : null;

        if (! $user?->isAdmin()) {
            return $this->back('invalid');
        }
        if (! is_string($code)) {
            return $this->back('cancelled');
        }

        try {
            return $this->back($google->connect($user->id, $code));
        } catch (\Throwable $e) {
            Log::warning('Search Consoleとの接続に失敗', ['error' => $e->getMessage()]);

            return $this->back('error');
        }
    }

    public function disconnect(Request $request, GoogleOAuthService $google)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $google->disconnect();

        return response()->noContent();
    }

    private function back(string $result)
    {
        return redirect()->away(config('services.google.return_url').'?'.http_build_query(['tab' => 'search', 'google' => $result]));
    }
}
