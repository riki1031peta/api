<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// スマホの「リンクをコピー」で出る短縮URLから、動画の番号を調べる
class TiktokLinkController extends Controller
{
    private const MAX_HOPS = 3;

    public function show(Request $request): JsonResponse
    {
        $request->validate(['url' => ['required', 'string', 'max:500']]);

        $url = $this->shortUrl($request->query('url'));
        abort_if($url === null, 422, 'TikTokの短縮URLではありません。');

        $key = 'tiktok-link:' . sha1($url);
        $id = Cache::get($key);

        if (! $id) {
            $id = $this->resolve($url);
            abort_if($id === null, 422, 'TikTokの動画が見つかりませんでした。');
            Cache::put($key, $id, now()->addDay());
        }

        // 桁が多く、数値だとJSで丸められるので文字列で返す
        return response()->json(['id' => (string) $id]);
    }

    // 転送先は自分で確認しながらたどり、TikTokの短縮URL以外には接続しない
    private function resolve(string $url): ?string
    {
        for ($i = 0; $i < self::MAX_HOPS; $i++) {
            try {
                $location = Http::timeout(5)
                    ->withoutRedirecting()
                    ->get($url)
                    ->header('Location');
            } catch (HttpClientException) {
                return null;
            }

            if ($id = $this->videoId($location)) {
                return $id;
            }

            $url = $this->shortUrl($location);

            if ($url === null) {
                return null;
            }
        }

        return null;
    }

    private function videoId(string $url): ?string
    {
        return preg_match(
            '#^https://(?:www\.|m\.)?tiktok\.com/(?:@[^/?\#]*/video|v)/(\d{15,20})(?:\.html)?/?(?:[?\#]|$)#D',
            $url,
            $m
        ) ? $m[1] : null;
    }

    // 決まった形のURLだけを、余分な部分を落として組み立て直す
    private function shortUrl(string $url): ?string
    {
        return preg_match(
            '#^https?://(?:(v[mt]\.tiktok\.com)/(\w+)|(?:www\.|m\.)?tiktok\.com/t/(\w+))/?(?:[?\#]|$)#D',
            $url,
            $m
        ) ? ($m[1] !== '' ? "https://{$m[1]}/{$m[2]}/" : "https://www.tiktok.com/t/{$m[3]}/") : null;
    }
}
