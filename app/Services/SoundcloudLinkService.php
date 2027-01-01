<?php

namespace App\Services;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;

// SoundCloudのプレイリストのURLを、余分な部分のない形にそろえる
class SoundcloudLinkService
{
    private const MAX_HOPS = 3;

    /**
     * プレイリストのURLならそろえて返し、ちがうものはnullを返す。
     * スマホアプリの共有で出る短縮URLは、転送先を自分で確認しながらたどり、SoundCloudの短縮URL以外には接続しない。
     */
    public function playlistUrl(string $url): ?string
    {
        for ($i = 0; $i <= self::MAX_HOPS; $i++) {
            if ($playlist = $this->normalize($url)) {
                return $playlist;
            }

            $short = $this->shortUrl($url);

            if ($short === null || $i === self::MAX_HOPS) {
                return null;
            }

            try {
                $url = Http::timeout(5)->withoutRedirecting()->get($short)->header('Location');
            } catch (HttpClientException) {
                return null;
            }
        }

        return null;
    }

    private function normalize(string $url): ?string
    {
        return preg_match(
            '~^https://(?:www\.|m\.)?soundcloud\.com/([\w-]+)/sets/([\w-]+)/?(?:[?#]|$)~D',
            $url,
            $m
        ) ? "https://soundcloud.com/{$m[1]}/sets/{$m[2]}" : null;
    }

    private function shortUrl(string $url): ?string
    {
        return preg_match('~^https://on\.soundcloud\.com/(\w+)/?(?:[?#]|$)~D', $url, $m)
            ? "https://on.soundcloud.com/{$m[1]}"
            : null;
    }
}
